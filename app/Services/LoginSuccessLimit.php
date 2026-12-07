<?php

declare(strict_types=1);

namespace AtlasTorrent\Services;

use AtlasTorrent\Core\Config;
use AtlasTorrent\Core\Security\RateLimiter;

/**
 * Plafonne la fréquence des connexions réussies (anti-scraper).
 *
 * Un bot qui aspire le catalogue passe nécessairement par le formulaire de
 * connexion à chaque tour s’il ne conserve pas ses cookies, et
 * s'authentifie donc bien plus souvent qu'un humain (l'exemple type :
 * toutes les 15 minutes, 24 h/24).
 *
 * Le compteur est volatil et haché : aucune donnée persistée, aucune IP,
 * aucune association durable (politique Zero Log, SECURITY.md). La fenêtre
 * n'est pas repoussée par les tentatives suivantes (RateLimiter) : un flot
 * continu ne prolonge pas le blocage au-delà de la fenêtre d'origine.
 */
final class LoginSuccessLimit
{
    public function __construct(
        private readonly RateLimiter $limiter,
        private readonly Config $config,
    ) {
    }

    /**
     * Compte une connexion réussie et retourne le total de la fenêtre.
     */
    public function record(string $username): int
    {
        return $this->limiter->hit($this->key($username), $this->windowSeconds());
    }

    /**
     * Vrai dès que le plafond de la fenêtre est atteint.
     */
    public function exceeded(string $username): bool
    {
        return $this->limiter->tooManyAttempts($this->key($username), $this->maxPerWindow());
    }

    /** Reserve a connection slot within the shared login quota. */
    public function admit(string $username): bool
    {
        return $this->record($username) <= $this->maxPerWindow();
    }

    public function maxPerWindow(): int
    {
        return max(1, (int) $this->config->get('security.success_limit.max_per_window', 24));
    }

    public function windowSeconds(): int
    {
        return max(60, (int) $this->config->get('security.success_limit.window_seconds', 3600));
    }

    /**
     * Empreinte hachée du pseudo, salée avec la clé applicative.
     *
     * Le cache ne contient jamais un pseudo en clair, ni rien qui permette de
     * le retrouver — même pour qui lirait le contenu du cache.
     */
    private function key(string $username): string
    {
        $salt = (string) $this->config->get('app.key', '');

        return 'login:success:' . hash_hmac('sha256', mb_strtolower(trim($username), 'UTF-8'), $salt);
    }
}
