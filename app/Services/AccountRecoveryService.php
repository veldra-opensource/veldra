<?php

declare(strict_types=1);

namespace AtlasTorrent\Services;

use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Exceptions\ForbiddenException;
use AtlasTorrent\Core\Security\Hash;
use AtlasTorrent\Core\Session\SessionFiles;
use AtlasTorrent\Repositories\MobileSessionRepository;
use AtlasTorrent\Repositories\UserCredentialRepository;
use AtlasTorrent\Repositories\UserRepository;
use AtlasTorrent\Validators\CredentialStrength;
use SensitiveParameter;

/**
 * Récupération d'un compte sans adresse email.
 *
 * Le site ne connaît aucune adresse (FEATURES.md) : il n'existe donc aucun
 * canal pour envoyer un lien de réinitialisation. La récupération repose sur ce
 * que le membre sait encore.
 *
 * **Un seul chemin :** code de récupération + pseudo → réinitialise le mot de
 * passe. C'est le chemin prévu à l'inscription : le code fait 40 caractères et
 * ne sert qu'une fois. Les anciennes voies par code secret ont disparu avec
 * lui.
 *
 * Toute réinitialisation invalide les sessions ouvertes : si quelqu'un d'autre
 * était entré, il en sort.
 */
final class AccountRecoveryService
{
    public function __construct(
        private readonly Connection $connection,
        private readonly UserRepository $users,
        private readonly UserCredentialRepository $credentials,
        private readonly RecoveryCodeService $recoveryCodes,
        private readonly Hash $hash,
        private readonly SessionFiles $sessions,
        private readonly ?MobileSessionRepository $mobileSessions = null,
    ) {
    }

    /**
     * Réinitialise le mot de passe avec un code de récupération.
     *
     * @throws ForbiddenException
     */
    public function resetPasswordWithRecoveryCode(
        string $username,
        #[SensitiveParameter] string $recoveryCode,
        #[SensitiveParameter] string $newPassword,
    ): void {
        $user = $this->users->findByUsername($username);

        // Une vérification est faite même sans compte : sans elle, le temps de
        // réponse dirait si le pseudo existe.
        if ($user === null) {
            $this->hash->verifyDummy($recoveryCode);

            throw new ForbiddenException('Pseudo ou code de récupération incorrect.');
        }

        if (!$this->recoveryCodes->consume($user->id, $recoveryCode)) {
            throw new ForbiddenException('Pseudo ou code de récupération incorrect.');
        }

        $this->assertNotPreview($user->id);

        $this->writePassword($user->id, $newPassword, $username);
    }

    /**
     * @throws ForbiddenException
     */
    private function writePassword(int $userId, #[SensitiveParameter] string $newPassword, string $username): void
    {
        $this->assertPasswordStrength($newPassword, $username);

        $this->connection->transaction(function () use ($userId, $newPassword): void {
            $this->credentials->updatePasswordHash($userId, $this->hash->make($newPassword));
        });

        $this->invalidateSessions($userId);
    }

    /**
     * Mêmes exigences que partout ailleurs.
     *
     * Les règles étaient recopiées ici, et divergeaient donc en silence de
     * celles de l'inscription. Elles vivent maintenant dans CredentialStrength.
     *
     * @throws ForbiddenException
     */
    private function assertPasswordStrength(#[SensitiveParameter] string $password, string $username): void
    {
        $raisons = CredentialStrength::passwordFailures($password, $username);

        if ($raisons !== []) {
            throw new ForbiddenException($raisons[0]);
        }
    }

    /**
     * Ferme toutes les sessions du compte.
     *
     * Une réinitialisation sert souvent à reprendre un compte dont on a perdu
     * le contrôle : laisser vivre les sessions ouvertes reviendrait à rendre
     * la clé sans changer la serrure.
     */
    private function invalidateSessions(int $userId): void
    {
        // Les sessions sont des fichiers, pas des lignes : cette méthode visait
        // une table `sessions` qu'aucune ligne de code n'alimente. Elle ne
        // fermait donc rien, et une reprise de compte laissait l'ancienne
        // session ouverte — exactement ce que le commentaire ci-dessus
        // promettait d'empêcher.
        $this->sessions->forgetUser($userId);
        $this->mobileSessions?->revokeAllFor($userId);
    }

    /**
     * Le compte de démo ne peut jamais être modifié, même via les pages
     * publiques de récupération accessibles sans connexion.
     *
     * @throws ForbiddenException
     */
    private function assertNotPreview(int $userId): void
    {
        $user = $this->users->findById($userId);

        if ($user !== null && $user->isPreview) {
            throw new ForbiddenException('Ce compte est en lecture seule.');
        }
    }
}
