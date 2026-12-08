<?php

declare(strict_types=1);

namespace AtlasTorrent\Services;

use AtlasTorrent\Core\Exceptions\ForbiddenException;
use SensitiveParameter;

/**
 * Preuves supplémentaires exigées des comptes à droits sensibles (staff).
 *
 * Le mot de passe seul ne doit jamais suffire à poser le second facteur d'un
 * compte staff : quelqu'un qui le connaîtrait lierait alors SON téléphone et
 * exercerait les droits du compte. Tant que le TOTP n'est pas actif, il faut
 * donc en plus un code de récupération (remis à l'inscription, ou émis par un
 * administrateur, ou par le propriétaire en ligne de commande). Pour la même
 * raison, régénérer les codes d'un compte staff exige le code TOTP s'il est
 * actif, sinon un code de récupération encore valide : sans cela, le mot de
 * passe permettrait de s'en fabriquer un lot neuf, puis de lier un téléphone.
 *
 * Les membres sans droit sensible ne sont pas concernés.
 */
final class StaffSecondFactorGuard
{
    public const MESSAGE_RECOVERY_REQUIRED = 'Votre compte a des droits sensibles : saisissez aussi l’un de vos codes de récupération. '
        . 'Si vous n’en avez plus, demandez à un administrateur de vous en émettre un.';

    public function __construct(
        private readonly PermissionService $permissions,
        private readonly TotpService $totp,
        private readonly RecoveryCodeService $recoveryCodes,
    ) {
    }

    /** Le compte doit-il prouver un code de récupération pour activer le TOTP ? */
    public function enrolmentNeedsRecoveryCode(int $userId): bool
    {
        return $this->permissions->hasSensitive($userId) && !$this->totp->isEnrolled($userId);
    }

    /**
     * Vérifie (et consomme) la preuve exigée avant d'activer le TOTP.
     *
     * @throws ForbiddenException Code absent ou invalide.
     */
    public function assertCanBeginTotp(int $userId, #[SensitiveParameter] string $recoveryCode): void
    {
        if (!$this->enrolmentNeedsRecoveryCode($userId)) {
            return;
        }

        if (trim($recoveryCode) === '' || !$this->recoveryCodes->consume($userId, $recoveryCode)) {
            throw new ForbiddenException(self::MESSAGE_RECOVERY_REQUIRED);
        }
    }

    /**
     * Quelle preuve la régénération des codes exige-t-elle ?
     *
     * @return 'none'|'totp'|'recovery'
     */
    public function regenerationProof(int $userId): string
    {
        if (!$this->permissions->hasSensitive($userId)) {
            return 'none';
        }

        return $this->totp->isEnrolled($userId) ? 'totp' : 'recovery';
    }

    /**
     * Vérifie la preuve exigée avant de régénérer les codes de récupération.
     *
     * @throws ForbiddenException Preuve absente ou invalide.
     */
    public function assertCanRegenerateCodes(int $userId, #[SensitiveParameter] string $proof): void
    {
        $proof = trim($proof);

        switch ($this->regenerationProof($userId)) {
            case 'totp':
                if ($proof === '' || !$this->totp->verify($userId, $proof)) {
                    throw new ForbiddenException('Code de double authentification incorrect.');
                }

                return;
            case 'recovery':
                if ($proof === '' || !$this->recoveryCodes->consume($userId, $proof)) {
                    throw new ForbiddenException(
                        'Votre compte a des droits sensibles : saisissez l’un de vos codes de récupération actuels. '
                        . 'Si vous n’en avez plus, demandez à un administrateur de vous en émettre un.'
                    );
                }

                return;
            default:
                return;
        }
    }
}
