<?php

declare(strict_types=1);

namespace AtlasTorrent\Services;

use AtlasTorrent\Core\Exceptions\ForbiddenException;
use AtlasTorrent\Repositories\UserTotpRepository;
use SensitiveParameter;

/**
 * Double authentification par code à usage limité dans le temps (TOTP,
 * RFC 6238 : HMAC-SHA1, 6 chiffres, pas de 30 secondes).
 *
 * Compatible avec les applications d'authentification courantes. Le secret est
 * stocké chiffré (EncryptionService) ; un code déjà accepté ne l'est jamais
 * une seconde fois. Aucune tentative ni aucun horodatage n'est journalisé
 * (politique Zero Log).
 */
final class TotpService
{
    public const DIGITS = 6;
    public const PERIOD = 30;
    /** Tolérance de dérive d'horloge, en pas de chaque côté. */
    public const WINDOW = 1;
    public const ISSUER = 'Veldra';

    private const SECRET_BYTES = 20;
    private const BASE32 = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    public function __construct(
        private readonly UserTotpRepository $totp,
        private readonly EncryptionService $encryption,
    ) {
    }

    // --- Opérations sur un compte -------------------------------------------

    public function isEnrolled(int $userId): bool
    {
        return ($this->totp->state($userId)['confirmed'] ?? false) === true;
    }

    /**
     * Commence l'inscription : génère un secret en attente et le retourne,
     * en base 32, pour l'afficher une seule fois (QR code et saisie manuelle).
     *
     * @throws ForbiddenException Si la double authentification est déjà active.
     */
    public function begin(int $userId): string
    {
        if ($this->isEnrolled($userId)) {
            throw new ForbiddenException('La double authentification est déjà activée.');
        }

        $secret = self::base32Encode(random_bytes(self::SECRET_BYTES));
        $this->totp->savePending($userId, $this->encryption->encrypt($secret));

        return $secret;
    }

    /**
     * Secret en attente de confirmation, pour réafficher le QR code.
     */
    public function pendingSecret(int $userId): ?string
    {
        $state = $this->totp->state($userId);

        if ($state === null || $state['confirmed']) {
            return null;
        }

        return $this->encryption->decrypt($state['secret_enc']);
    }

    /**
     * Confirme l'inscription avec un premier code valide.
     */
    public function confirm(int $userId, #[SensitiveParameter] string $code, ?int $now = null): bool
    {
        $state = $this->totp->state($userId);

        if ($state === null || $state['confirmed']) {
            return false;
        }

        $step = self::matchStep($this->encryption->decrypt($state['secret_enc']), $code, $now ?? time(), 0);

        return $step !== null && $this->totp->markConfirmed($userId, $step);
    }

    /**
     * Vérifie un code pour un compte dont la double authentification est active.
     */
    public function verify(int $userId, #[SensitiveParameter] string $code, ?int $now = null): bool
    {
        $state = $this->totp->state($userId);

        if ($state === null || !$state['confirmed']) {
            return false;
        }

        $step = self::matchStep(
            $this->encryption->decrypt($state['secret_enc']),
            $code,
            $now ?? time(),
            $state['last_step'],
        );

        return $step !== null && $this->totp->advanceStep($userId, $step);
    }

    public function disable(int $userId): void
    {
        $this->totp->remove($userId);
    }

    /**
     * Adresse à encoder dans le QR code (format « otpauth » des applications).
     */
    public static function uri(string $username, #[SensitiveParameter] string $secret): string
    {
        // SHA1, six chiffres et 30 secondes sont les valeurs standard TOTP.
        // Les omettre garde le QR dans la capacité du générateur local (106 octets).
        $issuer = rawurlencode(self::ISSUER);
        $label = $issuer . ':' . rawurlencode($username);
        $query = '?secret=' . $secret . '&issuer=' . $issuer;
        $uri = 'otpauth://totp/' . $label . $query;

        // Un pseudo long ou Unicode peut dépasser cette capacité après encodage.
        // Seul le libellé affiché devient générique ; le secret reste identique.
        return strlen($uri) <= 106 ? $uri : 'otpauth://totp/' . $issuer . $query;
    }

    // --- Cœur de l'algorithme (sans état, testable) -------------------------

    /**
     * Code attendu pour un pas donné.
     */
    public static function codeAt(#[SensitiveParameter] string $secretBase32, int $step): string
    {
        $key = self::base32Decode($secretBase32);
        $counter = pack('J', $step);
        $hmac = hash_hmac('sha1', $counter, $key, true);
        $offset = ord($hmac[19]) & 0x0F;
        $value = ((ord($hmac[$offset]) & 0x7F) << 24)
            | (ord($hmac[$offset + 1]) << 16)
            | (ord($hmac[$offset + 2]) << 8)
            | ord($hmac[$offset + 3]);

        return str_pad((string) ($value % (10 ** self::DIGITS)), self::DIGITS, '0', STR_PAD_LEFT);
    }

    /**
     * Pas dont le code correspond, dans la fenêtre de tolérance, et strictement
     * plus récent que `$afterStep` (refus du rejeu). Null si aucun ne convient.
     */
    public static function matchStep(
        #[SensitiveParameter] string $secretBase32,
        #[SensitiveParameter] string $code,
        int $now,
        int $afterStep,
    ): ?int {
        $code = preg_replace('/\s+/u', '', $code) ?? '';

        if (preg_match('/^\d{' . self::DIGITS . '}$/', $code) !== 1) {
            return null;
        }

        $current = intdiv($now, self::PERIOD);
        $found = null;

        // Tous les pas sont comparés, sans sortie anticipée : le temps de
        // réponse ne dit pas lequel était proche.
        for ($step = $current - self::WINDOW; $step <= $current + self::WINDOW; ++$step) {
            if ($step > $afterStep && hash_equals(self::codeAt($secretBase32, $step), $code)) {
                $found = $step;
            }
        }

        return $found;
    }

    public static function base32Encode(string $binary): string
    {
        $bits = '';
        foreach (str_split($binary) as $char) {
            $bits .= str_pad(decbin(ord($char)), 8, '0', STR_PAD_LEFT);
        }

        $out = '';
        foreach (str_split($bits, 5) as $chunk) {
            $out .= self::BASE32[bindec(str_pad($chunk, 5, '0', STR_PAD_RIGHT))];
        }

        return $out;
    }

    public static function base32Decode(string $encoded): string
    {
        $encoded = strtoupper(rtrim(preg_replace('/\s+/', '', $encoded) ?? '', '='));
        $bits = '';
        foreach (str_split($encoded) as $char) {
            $position = strpos(self::BASE32, $char);
            if ($position === false) {
                throw new \InvalidArgumentException('Secret TOTP invalide.');
            }
            $bits .= str_pad(decbin($position), 5, '0', STR_PAD_LEFT);
        }

        $out = '';
        foreach (str_split($bits, 8) as $byte) {
            if (strlen($byte) === 8) {
                $out .= chr((int) bindec($byte));
            }
        }

        return $out;
    }
}
