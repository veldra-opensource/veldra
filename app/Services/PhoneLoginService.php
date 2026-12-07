<?php

declare(strict_types=1);

namespace AtlasTorrent\Services;

use AtlasTorrent\Core\Config;
use AtlasTorrent\Repositories\WebLoginRepository;
use SensitiveParameter;

/**
 * Connexion au site confirmée depuis le téléphone.
 *
 * Le navigateur affiche un QR code ; l'application, où le membre est déjà
 * connecté, le scanne et approuve. Le navigateur, qui seul détient le code
 * (conservé dans sa session), ouvre alors la session du site.
 *
 * Garde-fous : fonction facultative, activée par le membre avec son mot de
 * passe ; code aléatoire de 256 bits, empreinte seule en base ; usage unique ;
 * 2 minutes de validité ; seule la session qui a affiché le code peut le
 * consommer. Un code vu par un tiers ne lui ouvre rien : s'il l'approuve avec
 * son propre téléphone, c'est son propre compte qui s'ouvrirait.
 *
 * Limite connue de tout QR de connexion : un attaquant qui montre SON QR à une
 * victime lui fait ouvrir la session de l'attaquant sur le compte de la victime.
 * Le nombre à confirmer (`number_match`) rend l'attaque plus difficile ; il ne
 * remplace pas la vigilance du membre.
 */
final class PhoneLoginService
{
    /** Préfixe du contenu du QR code, pour que l'application le reconnaisse. */
    public const PREFIX = 'veldra-web:';

    public const TTL_SECONDS = 120;

    public function __construct(
        private readonly WebLoginRepository $requests,
        private readonly ?Config $config = null,
    ) {
    }

    /** Le nombre affiché sur la page doit-il être saisi dans l'application ? */
    public function numberRequired(): bool
    {
        return (bool) $this->config?->get('security.phone_login.number_match', false);
    }

    /**
     * Nombre à deux chiffres dérivé du code : le navigateur l'affiche, le
     * membre le confirme dans l'application. Un QR code montré à quelqu'un
     * d'autre, sans la page qui l'accompagne, ne suffit plus à le faire approuver.
     */
    public function number(#[SensitiveParameter] string $code): string
    {
        return sprintf('%02d', hexdec(substr(hash('sha256', 'veldra-web-number:' . $code), 0, 6)) % 100);
    }

    public function isEnabled(int $userId): bool
    {
        return $this->requests->isEnabled($userId);
    }

    public function enable(int $userId): void
    {
        $this->requests->enable($userId);
    }

    public function disable(int $userId): void
    {
        $this->requests->disable($userId);
    }

    /** Nouvelle demande de connexion : retourne le code à afficher en QR. */
    public function start(): string
    {
        $code = self::PREFIX . rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $this->requests->create($this->fingerprint($code), self::TTL_SECONDS);

        return $code;
    }

    /** Appelé depuis l'application : le membre confirme la demande. */
    public function approve(int $userId, #[SensitiveParameter] string $code, ?string $number = null): bool
    {
        if (!$this->valid($code)) {
            return false;
        }

        if ($this->numberRequired() && !hash_equals($this->number($code), trim((string) $number))) {
            return false;
        }

        return $this->requests->approve($this->fingerprint($code), $userId);
    }

    /** 'pending' | 'approved' | 'gone'. */
    public function status(#[SensitiveParameter] string $code): string
    {
        return $this->valid($code) ? $this->requests->status($this->fingerprint($code)) : 'gone';
    }

    /** Compte à connecter, une seule fois ; null si la demande n'est pas prête. */
    public function consume(#[SensitiveParameter] string $code): ?int
    {
        return $this->valid($code) ? $this->requests->consume($this->fingerprint($code)) : null;
    }

    private function valid(string $code): bool
    {
        return str_starts_with($code, self::PREFIX) && strlen($code) <= 128;
    }

    private function fingerprint(#[SensitiveParameter] string $code): string
    {
        return hash('sha256', $code);
    }
}
