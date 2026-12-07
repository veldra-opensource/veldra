<?php

declare(strict_types=1);

namespace AtlasTorrent\Services;

use AtlasTorrent\Core\Cache\CacheInterface;
use AtlasTorrent\Core\Config;
use AtlasTorrent\Core\Http\Request;
use AtlasTorrent\Core\Security\RateLimiter;
use AtlasTorrent\Repositories\UserRepository;

/**
 * Limitation des tentatives de connexion (SECURITY.md).
 *
 * Deux compteurs indépendants, car ils couvrent deux attaques opposées :
 *
 *  - par **pseudo**, contre l'essai massif de secrets sur un compte visé ;
 *  - par **origine réseau**, contre le balayage de nombreux comptes depuis un
 *    même point, et — surtout — pour qu'un tiers ne puisse pas bloquer le
 *    compte d'autrui à volonté en saturant le seul compteur par pseudo.
 *
 * Le compteur par origine est le seul endroit du projet qui touche à l'adresse
 * IP. SECURITY.md l'autorise explicitement — « protection par IP uniquement
 * technique et temporaire si nécessaire » — et la politique Zero Log reste
 * tenue : l'adresse n'est jamais stockée, jamais journalisée, jamais associée à
 * un compte. Elle est immédiatement réduite à une empreinte salée, dans un
 * cache volatil, qui disparaît à l'expiration de la fenêtre.
 */
final class LoginThrottle
{
    public function __construct(
        private readonly RateLimiter $limiter,
        private readonly Config $config,
        private readonly CacheInterface $cache,
        private readonly UserRepository $users,
    ) {
    }

    /**
     * Indique si la tentative doit être refusée avant même d'être évaluée.
     */
    public function tooManyAttempts(string $username, Request $request): bool
    {
        $max = $this->maxAttempts();

        return $this->limiter->tooManyAttempts($this->usernameKey($username), $max)
            || $this->limiter->tooManyAttempts($this->originKey($request), $max * 3);
    }

    public function admitPasswordAttempt(string $username, Request $request): bool
    {
        if ($this->tooManyAttempts($username, $request)) {
            return false;
        }

        return $this->countAccountAttempt($username) <= $this->maxAttempts();
    }

    /** Enregistre un échec après une tentative déjà comptée sur le compte. */
    public function recordPasswordFailure(Request $request): void
    {
        $this->limiter->hit($this->originKey($request), $this->decaySeconds());
    }

    /**
     * Enregistre un échec sur les deux compteurs.
     */
    public function recordFailure(string $username, Request $request): void
    {
        $this->countAccountAttempt($username);
        $this->recordPasswordFailure($request);
    }

    private function countAccountAttempt(string $username): int
    {
        $decay = $this->decaySeconds();
        $tentatives = $this->limiter->hit($this->usernameKey($username), $decay);

        // L'échec qui ferme le compte fixe l'heure de réouverture. Sans elle,
        // le message ne pourrait annoncer que la fenêtre entière, et
        // annoncerait « quinze minutes » à qui n'en a plus que deux à
        // attendre — une attente qu'on croit plus longue qu'elle n'est
        // décourage autant qu'une vraie.
        if ($tentatives === $this->maxAttempts()) {
            $this->cache->put($this->unlockKey($username), time() + $decay, $decay);
        }

        return $tentatives;
    }

    /**
     * Efface le compteur du compte après une connexion réussie.
     *
     * Le compteur d'origine n'est pas effacé : une réussite sur un compte ne
     * doit pas remettre à zéro un balayage en cours sur d'autres comptes.
     */
    public function clear(string $username): void
    {
        $this->limiter->clear($this->usernameKey($username));
        $this->cache->forget($this->unlockKey($username));
    }

    /**
     * Temps restant avant la prochaine tentative, en secondes.
     *
     * Retombe sur la fenêtre entière si l'heure de réouverture a disparu du
     * cache : mieux vaut annoncer une attente trop longue qu'inviter à
     * réessayer trop tôt.
     */
    public function secondsUntilRetry(string $username = ''): int
    {
        if ($username === '') {
            return $this->decaySeconds();
        }

        $reouverture = (int) $this->cache->get($this->unlockKey($username), 0);

        if ($reouverture <= 0) {
            return $this->decaySeconds();
        }

        return max(1, $reouverture - time());
    }

    private function usernameKey(string $username): string
    {
        $user = $this->users->findByUsername($username);

        return $user === null
            ? 'login:user:name:' . UserRepository::canonicalize($username)
            : 'login:user:id:' . $user->id;
    }

    /**
     * Clé de l'heure de réouverture.
     *
     * Hachée comme les compteurs : un pseudo n'a rien à faire en clair dans le
     * cache, fût-ce le temps d'un blocage.
     */
    private function unlockKey(string $username): string
    {
        return 'login:unlock:' . hash('sha256', $this->usernameKey($username));
    }

    /**
     * Empreinte de l'origine réseau.
     *
     * Salée avec la clé applicative : le contenu du cache ne permet pas de
     * retrouver une adresse, même pour qui le lirait.
     */
    /**
     * Origine bloquée, sans pseudo : pour la connexion par QR code, où le
     * seul secret présenté est le code lui-même.
     */
    public function originBlocked(Request $request): bool
    {
        return $this->limiter->tooManyAttempts($this->originKey($request), $this->maxAttempts() * 3);
    }

    public function recordOriginFailure(Request $request): void
    {
        $this->limiter->hit($this->originKey($request), $this->decaySeconds());
    }

    private function originKey(Request $request): string
    {
        $address = $request->clientAddress($this->trustedProxies()) ?? 'inconnue';
        $salt = (string) $this->config->get('app.key', '');

        return 'login:origin:' . hash_hmac('sha256', $address, $salt);
    }

    /**
     * @return list<string>
     */
    private function trustedProxies(): array
    {
        $proxies = $this->config->get('security.trusted_proxies', []);

        return is_array($proxies) ? array_values(array_filter($proxies, 'is_string')) : [];
    }

    /**
     * Seuil de blocage, affiché dans le message : annoncer « trop de
     * tentatives » sans dire combien laisse deviner.
     */
    public function maxAttempts(): int
    {
        return max(1, (int) $this->config->get('security.auth.max_attempts', 5));
    }

    private function decaySeconds(): int
    {
        return max(60, (int) $this->config->get('security.auth.decay_seconds', 900));
    }
}
