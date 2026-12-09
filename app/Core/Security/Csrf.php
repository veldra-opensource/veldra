<?php

declare(strict_types=1);

namespace AtlasTorrent\Core\Security;

use AtlasTorrent\Core\Session\SessionStore;

/**
 * Jetons anti-CSRF.
 *
 * Un jeton unique par session, comparé à temps constant. Tout formulaire mutant
 * doit l'inclure (SECURITY.md) ; la vérification est faite par le middleware
 * VerifyCsrfToken, jamais laissée à l'appréciation du contrôleur.
 */
final class Csrf
{
    private const SESSION_KEY = '__csrf_token';

    public const FIELD = '_token';

    public const HEADER = 'X-CSRF-Token';

    public function __construct(private readonly SessionStore $session)
    {
    }

    public function token(): string
    {
        $token = $this->session->get(self::SESSION_KEY);

        if (!is_string($token) || $token === '') {
            $token = bin2hex(random_bytes(32));
            $this->session->put(self::SESSION_KEY, $token);
        }

        return $token;
    }

    /**
     * La session porte-t-elle un jeton ?
     *
     * Non veut dire que le navigateur n'a pas renvoyé son cookie de session :
     * ce n'est pas un jeton périmé, c'est une session qui n'arrive pas
     * jusqu'au serveur. Les deux pannes n'appellent pas le même conseil.
     */
    public function missing(): bool
    {
        $token = $this->session->get(self::SESSION_KEY);

        return !is_string($token) || $token === '';
    }

    public function isValid(?string $token): bool
    {
        if ($token === null || $token === '') {
            return false;
        }

        $expected = $this->session->get(self::SESSION_KEY);

        return is_string($expected) && hash_equals($expected, $token);
    }

    /**
     * Renouvelle le jeton — à faire lors d'un changement de contexte
     * d'authentification.
     */
    public function rotate(): void
    {
        $this->session->forget(self::SESSION_KEY);
    }
}
