<?php

declare(strict_types=1);

namespace AtlasTorrent\Services;

use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Exceptions\ForbiddenException;
use AtlasTorrent\Core\Media\ImageOptimizer;
use AtlasTorrent\Core\Security\Hash;
use AtlasTorrent\Services\TrackerSyncService;
use AtlasTorrent\Repositories\MobileSessionRepository;
use AtlasTorrent\Repositories\UserCredentialRepository;
use AtlasTorrent\Repositories\UserRepository;
use AtlasTorrent\Validators\CredentialStrength;
use SensitiveParameter;

/**
 * Gestion de son propre compte : profil, secrets, clé d'announce.
 *
 * Toute opération sensible — changement de mot de passe, de code secret,
 * régénération du passkey — exige de prouver son identité. Une session ouverte
 * ne suffit pas : un poste laissé sans surveillance permettrait sinon de
 * prendre le compte définitivement.
 */
final class AccountService
{
    /** Longueur minimale du mot de passe, alignée sur l'inscription. */
    public const PASSWORD_MIN = CredentialStrength::PASSWORD_MIN;

    public function __construct(
        private readonly Connection $connection,
        private readonly UserRepository $users,
        private readonly UserCredentialRepository $credentials,
        private readonly Hash $hash,
        private readonly RecoveryCodeService $recoveryCodes,
        private readonly PasskeyGenerator $passkeys,
        private readonly ImageOptimizer $avatars,
        private readonly ImageOptimizer $banners,
        private readonly string $avatarDir,
        private readonly string $bannerDir,
        private readonly TrackerSyncService $tracker,
        private readonly ?MobileSessionRepository $mobileSessions = null,
    ) {
    }

    /**
     * Vérifie le mot de passe courant.
     *
     * Garde-fou commun à toutes les opérations sensibles.
     */
    public function assertPassword(int $userId, #[SensitiveParameter] string $password): void
    {
        $credentials = $this->credentials->findCredentialsById($userId);

        if ($credentials === null || !$this->hash->verify($password, $credentials['password_hash'])) {
            throw new ForbiddenException('Mot de passe actuel incorrect.');
        }
    }

    public function changeUsername(
        int $userId,
        string $username,
        #[SensitiveParameter] string $password,
        #[SensitiveParameter] string $secretCode,
        AuthService $auth,
    ): void {
        $this->connection->transaction(function () use ($userId, $username, $password, $secretCode, $auth): void {
            $user = $this->users->lockActiveAccount($userId);
            if ($user === null || UserRepository::isReserved($user->username)
                || $auth->verifyCredentials($user->username, $password, $secretCode) !== $userId) {
                throw new ForbiddenException('Impossible de confirmer votre identité.');
            }

            if ($user->username === $username) {
                throw new ForbiddenException('Saisissez un pseudo différent de votre pseudo actuel.');
            }

            if (UserRepository::isReserved($username) || !$this->users->changeUsername($userId, $user->username, $username)) {
                throw new ForbiddenException('Ce pseudo est indisponible.');
            }
        });
    }

    /**
     * Change le mot de passe.
     *
     * Les exigences de force sont celles de l'inscription : un compte créé
     * avec un mot de passe solide pouvait, jusqu'ici, le remplacer depuis les
     * paramètres par « aaaaaaaaaaaa ». La porte à côté du mur est refermée.
     */
    public function changePassword(
        int $userId,
        #[SensitiveParameter] string $current,
        #[SensitiveParameter] string $new,
    ): void {
        $this->assertPassword($userId, $current);

        if ($current === $new) {
            throw new ForbiddenException('Le nouveau mot de passe doit être différent de l’ancien.');
        }

        $this->assertPasswordStrength($userId, $new);

        $this->credentials->updatePasswordHash($userId, $this->hash->make($new));

        // Un secret changé déconnecte les téléphones : celui qui l'aurait volé
        // ne doit pas garder l'accès par un jeton obtenu avec l'ancien.
        $this->mobileSessions?->revokeAllFor($userId);
    }

    /**
     * Change le code secret numérique.
     *
     * Le mot de passe actuel est exigé : sans cela, le second facteur serait
     * remplaçable avec le seul premier.
     */
    public function changeSecretCode(
        int $userId,
        #[SensitiveParameter] string $password,
        #[SensitiveParameter] string $newCode,
    ): void {
        $this->assertPassword($userId, $password);

        // Le code est une suite de chiffres, pas un nombre : la normalisation
        // par `(int)` rabotait les zéros initiaux, si bien qu'un code changé
        // en « 06651213 » était enregistré comme « 6651213 » — et ne rouvrait
        // plus la session qu'à la faveur du repli hérité d'AuthService.
        $normalized = preg_replace('/\s+/u', '', $newCode) ?? '';

        $raisons = CredentialStrength::secretCodeFailures($normalized);

        if ($raisons !== []) {
            throw new ForbiddenException($raisons[0]);
        }

        $this->credentials->updateSecretCodeHash($userId, $this->hash->make($normalized));
        $this->mobileSessions?->revokeAllFor($userId);
    }

    /**
     * @throws ForbiddenException
     */
    private function assertPasswordStrength(int $userId, #[SensitiveParameter] string $password): void
    {
        // Le pseudo entre dans le jugement : un mot de passe qui le contient
        // est deviné d'abord. Son absence en base ne doit pas bloquer le
        // changement, seulement retirer ce critère.
        $username = $this->users->findById($userId)?->username ?? '';

        $raisons = CredentialStrength::passwordFailures($password, $username);

        if ($raisons !== []) {
            throw new ForbiddenException($raisons[0]);
        }
    }

    /**
     * Régénère le lot de codes de récupération.
     *
     * @return array<int, string> Codes en clair, à afficher une seule fois.
     */
    public function regenerateRecoveryCodes(int $userId, #[SensitiveParameter] string $password): array
    {
        $this->assertPassword($userId, $password);

        return $this->recoveryCodes->generateFor($userId);
    }

    /**
     * Régénère la clé d'announce.
     *
     * Coupe immédiatement les clients qui utilisaient l'ancienne : c'est le
     * but, puisqu'on ne régénère un passkey que lorsqu'il a fuité.
     */
    /**
     * Remplace la clé d'annonce d'un membre.
     *
     * La clé vit dans deux bases : celle du site, qui la distribue dans les
     * `.torrent`, et celle du tracker, qui l'accepte à l'annonce. Ne changer
     * que la première produisait l'exact contraire d'une révocation — la clé
     * fuitée continuait de fonctionner, et la nouvelle était refusée.
     *
     * Si le tracker ne confirme pas, l'ancienne clé est remise : mieux vaut une
     * révocation qui échoue franchement qu'une révocation à moitié faite, dont
     * personne ne saurait dire quelle clé est active.
     *
     * @throws ForbiddenException Mot de passe invalide, ou tracker injoignable.
     */
    public function regeneratePasskey(int $userId, #[SensitiveParameter] string $password): string
    {
        $this->assertPassword($userId, $password);

        $ancienne = $this->credentials->passkey($userId);
        $passkey = $this->passkeys->generate();
        $this->credentials->updatePasskey($userId, $passkey);

        if (!$this->tracker->pushUser($userId)) {
            if ($ancienne !== null) {
                $this->credentials->updatePasskey($userId, $ancienne);
            }

            throw new ForbiddenException(
                'Le tracker n\'a pas confirmé la nouvelle clé : rien n\'a été changé. Réessayez plus tard.',
            );
        }

        return $passkey;
    }

    /**
     * Met à jour la présentation du profil.
     *
     * @return int Nombre de champs modifiés.
     */
    public function updateProfile(int $userId, ?string $signature): int
    {
        return $this->users->update($userId, [
            'signature' => $signature === null || trim($signature) === '' ? null : trim($signature),
        ]);
    }

    /**
     * Remplace l'avatar.
     *
     * L'image est réencodée en WebP et redimensionnée : on ne sert jamais le
     * fichier tel qu'il a été envoyé (SECURITY.md).
     *
     * @param array<string, mixed> $file Entrée de $_FILES.
     * @return string Chemin public du nouvel avatar.
     */
    public function updateAvatar(int $userId, array $file): string
    {
        return $this->replaceImage($userId, $file, 'avatar_path', $this->avatars, $this->avatarDir, '/uploads/avatar/');
    }

    /**
     * Remplace la bannière du profil.
     *
     * @param array<string, mixed> $file
     */
    public function updateBanner(int $userId, array $file): string
    {
        return $this->replaceImage($userId, $file, 'banner_path', $this->banners, $this->bannerDir, '/uploads/banner/');
    }

    public function removeAvatar(int $userId): void
    {
        $this->removeImage($userId, 'avatar_path', $this->avatarDir);
    }

    public function removeBanner(int $userId): void
    {
        $this->removeImage($userId, 'banner_path', $this->bannerDir);
    }

    /**
     * Traitement commun aux images de profil.
     *
     * @param array<string, mixed> $file
     */
    private function replaceImage(
        int $userId,
        array $file,
        string $column,
        ImageOptimizer $optimizer,
        string $directory,
        string $publicPrefix,
    ): string {
        $tmp = $file['tmp_name'] ?? null;

        if (!is_string($tmp) || !is_uploaded_file($tmp)) {
            throw new ForbiddenException('Aucun fichier reçu.');
        }

        $optimized = $optimizer->optimize($tmp);
        $chemin = $publicPrefix . $optimized['filename'];

        $this->connection->transaction(function () use ($userId, $column, $chemin, $directory): void {
            // L'ancienne image est retirée après enregistrement de la nouvelle :
            // un échec en cours de route laisse un fichier orphelin, jamais un
            // profil pointant vers un fichier absent.
            $ancien = $this->currentImage($userId, $column);

            $this->users->update($userId, [$column => $chemin]);

            if ($ancien !== null) {
                $this->deleteFile($directory, $ancien);
            }
        });

        return $chemin;
    }

    private function removeImage(int $userId, string $column, string $directory): void
    {
        $ancien = $this->currentImage($userId, $column);

        $this->users->update($userId, [$column => null]);

        if ($ancien !== null) {
            $this->deleteFile($directory, $ancien);
        }
    }

    private function currentImage(int $userId, string $column): ?string
    {
        $user = $this->users->findById($userId);

        if ($user === null) {
            return null;
        }

        return $column === 'avatar_path' ? $user->avatarPath : $user->bannerPath;
    }

    /**
     * Supprime le fichier associé à un chemin public.
     *
     * Seul le nom de base est utilisé : un chemin venant de la base ne doit pas
     * pouvoir désigner un fichier hors du répertoire prévu.
     */
    private function deleteFile(string $directory, string $publicPath): void
    {
        $nom = basename($publicPath);

        if ($nom === '' || !preg_match('/^[a-f0-9]+\.webp$/', $nom)) {
            return;
        }

        @unlink($directory . '/' . $nom);
    }
}
