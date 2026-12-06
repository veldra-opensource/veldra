<?php

declare(strict_types=1);

namespace AtlasTorrent\Core\Session;

/**
 * Gestion de la session utilisateur.
 *
 * Conformément à SECURITY.md : cookie HttpOnly + Secure + SameSite=Strict,
 * identifiant aléatoire, régénération après connexion, destruction complète à
 * la déconnexion, expiration automatique après inactivité.
 */
final class Session implements SessionStore
{
    private const LAST_ACTIVITY = '__last_activity';
    private const FLASH_KEY = '__flash';

    private bool $started = false;

    /**
     * @param array{name: string, lifetime: int, secure: bool, samesite: string, path: string, domain: string, save_path: string} $config
     */
    public function __construct(private readonly array $config)
    {
    }

    public static function secureCookie(string $environment, string $publicUrl, bool $configured): bool
    {
        return $configured || strtolower($environment) === 'production'
            || strtolower((string) parse_url($publicUrl, PHP_URL_SCHEME)) === 'https';
    }

    public function start(): void
    {
        if ($this->started || session_status() === PHP_SESSION_ACTIVE) {
            $this->started = true;

            return;
        }

        session_name($this->config['name']);

        // La persistance facultative repose sur un jeton distinct, jamais sur le cookie de session.
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => $this->config['path'],
            'domain' => $this->config['domain'],
            'secure' => $this->config['secure'],
            'httponly' => true,
            'samesite' => $this->config['samesite'],
        ]);

        // Empêche PHP d'accepter un identifiant de session fourni par le client
        // (fixation de session).
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');

        // `session_set_cookie_params` ne règle que la durée du **cookie**. Sans
        // cette ligne, PHP garde son `gc_maxlifetime` par défaut — 1440 s sur
        // la plupart des distributions — et son ramasse-miettes supprime le
        // fichier de session au bout de 24 minutes, alors que le cookie, lui,
        // reste valable des jours. Le navigateur présente alors une session
        // que le serveur a jetée : déconnexion apparemment aléatoire, d'autant
        // plus déroutante que le ramasse-miettes est probabiliste.
        if ($this->config['lifetime'] > 0) {
            ini_set('session.gc_maxlifetime', (string) $this->config['lifetime']);
        }

        // Stockage propre à l'application plutôt que le répertoire système
        // partagé : sur un hébergement mutualisé, celui-ci est lisible par les
        // autres sites de la machine.
        $this->useDedicatedStorage();

        session_start();
        $this->started = true;

        $this->enforceIdleTimeout();
        $this->ageFlash();
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $_SESSION[$key] ?? $default;
    }

    public function put(string $key, mixed $value): void
    {
        $_SESSION[$key] = $value;
    }

    public function has(string $key): bool
    {
        return isset($_SESSION[$key]);
    }

    public function forget(string $key): void
    {
        unset($_SESSION[$key]);
    }

    /**
     * Lit et retire une valeur.
     */
    public function pull(string $key, mixed $default = null): mixed
    {
        $value = $this->get($key, $default);
        $this->forget($key);

        return $value;
    }

    /**
     * Stocke une valeur disponible uniquement à la requête suivante.
     */
    public function flash(string $key, mixed $value): void
    {
        $_SESSION[self::FLASH_KEY]['new'][$key] = $value;
    }

    public function getFlash(string $key, mixed $default = null): mixed
    {
        return $_SESSION[self::FLASH_KEY]['old'][$key] ?? $default;
    }

    public function hasFlash(string $key): bool
    {
        return isset($_SESSION[self::FLASH_KEY]['old'][$key]);
    }

    /**
     * Régénère l'identifiant de session en conservant les données.
     *
     * À appeler après toute élévation de privilège — connexion en premier lieu.
     */
    public function regenerate(): void
    {
        if ($this->started) {
            session_regenerate_id(true);
        }
    }

    /**
     * Destruction complète : données, cookie et fichier de session.
     */
    public function destroy(): void
    {
        if (!$this->started) {
            return;
        }

        $_SESSION = [];

        $params = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires' => time() - 42000,
            'path' => $params['path'],
            'domain' => $params['domain'],
            'secure' => $params['secure'],
            'httponly' => true,
            'samesite' => $this->config['samesite'],
        ]);

        session_destroy();
        $this->started = false;
    }

    public function flush(): void
    {
        $_SESSION = [];
    }

    public function id(): string
    {
        return session_id() ?: '';
    }

    /**
     * Bascule le stockage des sessions vers le répertoire de l'application.
     *
     * Sans chemin configuré, on laisse le réglage système en place plutôt que
     * d'échouer : mieux vaut une session fonctionnelle qu'une page blanche.
     */
    private function useDedicatedStorage(): void
    {
        $path = $this->config['save_path'];

        if ($path === '') {
            return;
        }

        if (!is_dir($path) && !mkdir($path, 0o700, true) && !is_dir($path)) {
            return;
        }

        if (is_writable($path)) {
            session_save_path($path);
        }
    }

    /**
     * Expiration après inactivité : une session oubliée sur un poste partagé ne
     * doit pas rester ouverte indéfiniment.
     */
    private function enforceIdleTimeout(): void
    {
        $lifetime = $this->config['lifetime'];
        $last = $_SESSION[self::LAST_ACTIVITY] ?? null;

        if (is_int($last) && $lifetime > 0 && (time() - $last) > $lifetime) {
            $_SESSION = [];
            session_regenerate_id(true);
        }

        $_SESSION[self::LAST_ACTIVITY] = time();
    }

    /**
     * Fait vieillir les messages flash d'un cycle de requête.
     */
    private function ageFlash(): void
    {
        $_SESSION[self::FLASH_KEY] = [
            'old' => $_SESSION[self::FLASH_KEY]['new'] ?? [],
            'new' => [],
        ];
    }
}
