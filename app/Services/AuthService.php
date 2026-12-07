<?php

declare(strict_types=1);

namespace AtlasTorrent\Services;

use AtlasTorrent\Repositories\UploadCreditRepository;
use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Security\Csrf;
use AtlasTorrent\Core\Security\Hash;
use AtlasTorrent\Core\Session\SessionStore;
use AtlasTorrent\Models\User;
use AtlasTorrent\Repositories\RoleRepository;
use AtlasTorrent\Repositories\SettingRepository;
use AtlasTorrent\Repositories\UserCredentialRepository;
use AtlasTorrent\Repositories\UserRepository;
use SensitiveParameter;

/**
 * Authentification : inscription, connexion, déconnexion.
 *
 * Trois facteurs, sans adresse email (FEATURES.md) : pseudo, mot de passe et
 * code secret numérique. Les deux secrets sont hachés en Argon2id.
 *
 * Aucune méthode de cette classe ne journalise quoi que ce soit sur
 * l'utilisateur : ni tentative, ni pseudo, ni horodatage de connexion
 * (politique Zero Log, SECURITY.md).
 */
final class AuthService
{
    /** Clé de session portant l'identifiant du compte connecté. */
    private const SESSION_USER = '__user_id';
    private const SESSION_PROOF = '__credential_proof';

    /** Borne haute du code secret, imposée par FEATURES.md. */
    public const SECRET_CODE_MAX = 100000000;

    public function __construct(
        private readonly UserRepository $users,
        private readonly UserCredentialRepository $credentials,
        private readonly RoleRepository $roles,
        private readonly RecoveryCodeService $recoveryCodes,
        private readonly PasskeyGenerator $passkeys,
        private readonly Hash $hash,
        private readonly SessionStore $session,
        private readonly Csrf $csrf,
        private readonly Connection $connection,
        private readonly SettingRepository $settings,
        private readonly ?TrackerSyncService $trackerSync = null,
        private readonly ?UploadCreditRepository $credits = null,
        private readonly ?RememberLoginService $remember = null,
    ) {
    }

    /**
     * Crée un compte et retourne ses codes de récupération.
     *
     * Les codes ne sont lisibles qu'ici, une seule fois : ils ne sont stockés
     * que sous forme hachée. Sans email, ils constituent l'unique voie de
     * récupération d'un compte.
     *
     * @param (callable(int): void)|null $completeRegistration
     * @return array<int, string>
     */
    public function register(
        string $username,
        #[SensitiveParameter] string $password,
        #[SensitiveParameter] string $secretCode,
        ?int $primaryRoleId = null,
        ?string $createdAt = null,
        ?callable $completeRegistration = null,
    ): array {
        $userId = null;

        $buffer = $this->settings->integer('user.initial_buffer', 0);

        $codes = $this->connection->transaction(function () use ($username, $password, $secretCode, $buffer, $primaryRoleId, $createdAt, $completeRegistration, &$userId): array {
            $userId = $this->users->create(
                username: trim($username),
                passwordHash: $this->hash->make($password),
                secretCodeHash: $this->hash->make($this->secretCode($secretCode)),
                passkey: $this->passkeys->generate(),
                primaryRoleId: $primaryRoleId ?? $this->roles->defaultRoleId(),
                creditedUpload: $buffer,
                createdAt: $createdAt,
            );

            if ($buffer > 0) {
                $this->credits?->add($userId, $buffer, UploadCreditRepository::SOURCE_SIGNUP);
            }

            $codes = $this->recoveryCodes->generateFor($userId);
            if ($completeRegistration !== null) {
                $completeRegistration($userId);
            }

            return $codes;
        });

        // Le compte existe ; on le propage au tracker sans jamais faire échouer
        // l'inscription (TrackerSyncService est best effort).
        if ($userId !== null) {
            $this->trackerSync?->syncUser($userId);
        }

        return $codes;
    }

    /**
     * Vérifie les trois facteurs et ouvre la session.
     *
     * Retourne null en cas d'échec, sans distinguer la cause : révéler qu'un
     * pseudo existe, ou que seul le code secret est faux, guiderait une attaque
     * (SECURITY.md).
     */
    public function attempt(
        string $username,
        #[SensitiveParameter] string $password,
        #[SensitiveParameter] string $secretCode,
    ): ?User {
        $userId = $this->verifyCredentials($username, $password, $secretCode);

        if ($userId === null) {
            return null;
        }

        $this->login($userId);

        return $this->users->findById($userId);
    }

    /**
     * Vérifie les trois facteurs sans ouvrir de session.
     *
     * Sert à l'application mobile, qui reçoit un jeton de session et non un
     * cookie : la preuve exigée est exactement la même que sur le site, mêmes
     * hachages, même temps de réponse quel que soit le facteur faux.
     */
    public function verifyCredentials(
        string $username,
        #[SensitiveParameter] string $password,
        #[SensitiveParameter] string $secretCode,
    ): ?int {
        $credentials = $this->credentials->findCredentials($username);

        if ($credentials === null) {
            // Compte inexistant : on effectue quand même le travail de hachage,
            // et exactement autant de fois que sur un compte réel — deux
            // vérifications, une par facteur. Une seule suffirait à rendre la
            // réponse mesurablement plus rapide, ce qui révélerait qu'aucun
            // compte ne porte ce pseudo.
            $this->hash->verifyDummy($password);
            $this->hash->verifyDummy($this->secretCode($secretCode));

            return null;
        }

        $passwordValid = $this->hash->verify($password, $credentials['password_hash']);

        // Le code est vérifié tel qu'il est saisi. En cas d'échec, on retente
        // la forme historique — celle où les zéros initiaux étaient rabotés —
        // pour ne pas enfermer dehors les comptes créés avant la correction.
        $codeValid = $this->hash->verify($this->secretCode($secretCode), $credentials['secret_code_hash']);
        $codeHerite = false;

        if (!$codeValid) {
            $codeHerite = $this->hash->verify(
                $this->legacySecretCode($secretCode),
                $credentials['secret_code_hash'],
            );
            $codeValid = $codeHerite;
        }

        // Les deux vérifications sont menées systématiquement : s'arrêter à la
        // première erreur rendrait mesurable lequel des deux facteurs a échoué.
        if (!$passwordValid || !$codeValid) {
            return null;
        }

        $this->rehashIfNeeded($credentials['id'], $password, $secretCode, $credentials, $codeHerite);

        return $credentials['id'];
    }

    /**
     * Vérifie le code secret d'un compte déjà authentifié.
     *
     * Sert à la re-vérification des sessions à privilèges : le code secret ne
     * protège pas seulement la connexion, il protège aussi l'usage des droits
     * élevés quand la session dure. Comme `attempt()`, aucun indice n'est
     * donné sur la cause d'un échec.
     */
    public function verifySecretCode(int $userId, #[SensitiveParameter] string $code): bool
    {
        $credentials = $this->credentials->findCredentialsById($userId);

        if ($credentials === null) {
            $this->hash->verifyDummy($this->secretCode($code));

            return false;
        }

        if ($this->hash->verify($this->secretCode($code), $credentials['secret_code_hash'])) {
            return true;
        }

        // Forme historique — zéros initiaux rabotés — pour ne pas enfermer
        // dehors les comptes créés avant la correction (voir `attempt`).
        return $this->hash->verify($this->legacySecretCode($code), $credentials['secret_code_hash']);
    }

    /**
     * Ouvre la session pour un compte donné.
     */
    public function login(int $userId): void
    {
        // Régénération de l'identifiant de session à l'élévation de privilège,
        // sans quoi un identifiant obtenu avant connexion resterait valide
        // (fixation de session).
        $this->session->regenerate();
        $this->session->forget('__remember_proof');
        $this->session->put(self::SESSION_USER, $userId);
        $this->session->put(self::SESSION_PROOF, $this->credentialProof($userId));

        // Le jeton CSRF suit la session : le conserver après changement de
        // contexte d'authentification affaiblirait la protection.
        $this->csrf->rotate();
    }

    public function clearRememberedLogin(): void
    {
        $this->remember?->clear();
    }

    public function logout(): void
    {
        $this->remember?->clear();
        $this->session->destroy();
    }

    /**
     * Annule l'authentification sans jeter la session.
     *
     * `logout()` détruit la session et son cookie : tout ce qu'on y écrirait
     * ensuite — un message expliquant le refus, par exemple — serait perdu, et
     * la personne se retrouverait devant le formulaire sans savoir pourquoi.
     *
     * Sert quand la connexion est refusée après coup : le compte est bien
     * authentifié, mais on ne veut pas lui ouvrir le site.
     */
    public function forget(bool $clearRemembered = true): void
    {
        if ($clearRemembered) {
            $this->remember?->clear();
        }
        $this->session->forget(self::SESSION_USER);
        $this->session->forget(self::SESSION_PROOF);
        $this->session->forget('__remember_proof');
        $this->session->regenerate();
        $this->csrf->rotate();
    }

    public function check(): bool
    {
        return $this->id() !== null;
    }

    public function id(): ?int
    {
        $id = $this->session->get(self::SESSION_USER);

        if (!is_int($id)) {
            return null;
        }

        $stored = $this->session->get(self::SESSION_PROOF);
        $current = $this->credentialProof($id);
        if (!is_string($stored) || $current === null || !hash_equals($current, $stored)) {
            // Une session antérieure au correctif peut avoir un jeton persistant
            // valide ; sa preuve sera vérifiée indépendamment lors de la restauration.
            $this->forget(clearRemembered: is_string($stored) || $current === null);

            return null;
        }

        return $id;
    }

    private function credentialProof(int $userId): ?string
    {
        $credentials = $this->credentials->findCredentialsById($userId);
        if ($credentials === null) {
            return null;
        }

        return hash('sha256', $userId . "\0" . $credentials['password_hash'] . "\0" . $credentials['secret_code_hash']);
    }

    /**
     * Utilisateur connecté, rechargé depuis la base.
     *
     * Une lecture par requête : les restrictions et changements de rôle
     * prennent effet immédiatement, sans attendre une reconnexion.
     */
    public function user(): ?User
    {
        $id = $this->id();

        if ($id === null) {
            return null;
        }

        $user = $this->users->findById($id);

        // Le compte a disparu alors que la session vivait encore : on ferme.
        if ($user === null) {
            $this->logout();
        }

        return $user;
    }

    /**
     * Code secret tel qu'il est saisi, débarrassé des espaces.
     *
     * Le code n'est pas un nombre mais une suite de chiffres : « 06651213 » et
     * « 6651213 » sont deux codes différents. L'ancienne normalisation les
     * confondait — elle passait par `(int)` — ce qui rabotait les zéros
     * initiaux et réduisait d'autant l'espace de recherche : tout code
     * commençant par zéro devenait équivalent à un code plus court.
     */
    private function secretCode(#[SensitiveParameter] string $code): string
    {
        return trim($code);
    }

    /**
     * Forme historique du code, avec les zéros initiaux rabotés.
     *
     * Les comptes créés avant la correction portent le haché de cette
     * forme-là. On la garde le temps qu'ils se reconnectent : les enfermer
     * dehors pour corriger un défaut qui n'est pas le leur serait pire que le
     * défaut.
     */
    private function legacySecretCode(#[SensitiveParameter] string $code): string
    {
        return (string) (int) trim($code);
    }

    /**
     * Remet les secrets au coût courant si la configuration a été durcie.
     *
     * @param array{id: int, password_hash: string, secret_code_hash: string} $credentials
     */
    private function rehashIfNeeded(
        int $userId,
        #[SensitiveParameter] string $password,
        #[SensitiveParameter] string $secretCode,
        array $credentials,
        bool $codeHerite = false,
    ): void {
        if ($this->hash->needsRehash($credentials['password_hash'])) {
            $this->credentials->updatePasswordHash($userId, $this->hash->make($password));
        }

        // Le compte vient d'ouvrir avec la forme historique : on le fait passer
        // à la forme exacte, sans qu'il ait rien à faire. La migration se fait
        // ainsi compte par compte, à la première connexion.
        if ($codeHerite || $this->hash->needsRehash($credentials['secret_code_hash'])) {
            $this->credentials->updateSecretCodeHash(
                $userId,
                $this->hash->make($this->secretCode($secretCode)),
            );
        }
    }
}
