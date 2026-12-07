<?php

declare(strict_types=1);

namespace AtlasTorrent\Core\Cache;

/**
 * Cache sur disque.
 *
 * Pilote par défaut du site web. Le tracker utilisera Redis
 * (TRACKER_ENGINE.md) : ce pilote n'est pas dimensionné pour la concurrence
 * d'un flux d'announces.
 *
 * Les clés sont hachées avant de devenir des noms de fichiers, ce qui évite
 * toute traversée de répertoire depuis une clé construite dynamiquement.
 */
final class FileCache implements CacheInterface
{
    public function __construct(
        private readonly string $directory,
        private readonly string $prefix = 'atlas',
    ) {
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $entry = $this->read($this->path($key));

        return $entry === null ? $default : $entry['value'];
    }

    public function put(string $key, mixed $value, int $ttl = 0): bool
    {
        if (!$this->ensureDirectory()) {
            return false;
        }

        $payload = serialize([
            'expires' => $this->expiryFor($ttl),
            'value' => $value,
        ]);

        $path = $this->path($key);
        $temporary = $path . '.' . bin2hex(random_bytes(6)) . '.tmp';

        // Écriture atomique : un lecteur concurrent ne voit jamais un fichier
        // partiellement écrit.
        if (file_put_contents($temporary, $payload, LOCK_EX) === false) {
            return false;
        }

        chmod($temporary, 0o600);

        if (!rename($temporary, $path)) {
            unlink($temporary);

            return false;
        }

        return true;
    }

    public function has(string $key): bool
    {
        return $this->read($this->path($key)) !== null;
    }

    public function forget(string $key): bool
    {
        $path = $this->path($key);

        return !file_exists($path) || unlink($path);
    }

    public function flush(): bool
    {
        foreach ($this->files() as $path) {
            unlink($path);
        }

        return true;
    }

    public function remember(string $key, int $ttl, callable $callback): mixed
    {
        $entry = $this->read($this->path($key));

        if ($entry !== null) {
            return $entry['value'];
        }

        $value = $callback();
        $this->put($key, $value, $ttl);

        return $value;
    }

    public function increment(string $key, int $amount = 1, int $ttl = 0): int
    {
        if (!$this->ensureDirectory()) {
            throw new \RuntimeException('Cache indisponible.');
        }

        // Les fichiers de compteurs sont remplacés par renommage. Le verrou
        // doit rester sur un fichier stable, partagé par tous les processus.
        $stripe = substr(hash('sha256', $key), 0, 2);
        $lock = fopen($this->directory . '/.counter-' . $stripe . '.lock', 'c');
        if ($lock === false) {
            throw new \RuntimeException('Verrou du cache indisponible.');
        }

        try {
            if (!flock($lock, LOCK_EX)) {
                throw new \RuntimeException('Impossible de verrouiller le cache.');
            }

            return $this->incrementLocked($key, $amount, $ttl);
        } finally {
            fclose($lock);
        }
    }

    private function incrementLocked(string $key, int $amount, int $ttl): int
    {
        $entry = $this->read($this->path($key));
        $value = (int) ($entry['value'] ?? 0) + $amount;

        // Sur un compteur existant, la fenêtre d'expiration ne doit pas être
        // repoussée : sinon un flot continu de tentatives repousserait
        // indéfiniment le déblocage d'un rate limit.
        $remaining = $entry !== null && $entry['expires'] > 0
            ? max(1, $entry['expires'] - time())
            : $ttl;

        if (!$this->put($key, $value, $remaining)) {
            throw new \RuntimeException('Impossible d’enregistrer le compteur.');
        }

        return $value;
    }

    /**
     * Supprime les entrées expirées. À appeler par une tâche planifiée.
     */
    public function purge(): int
    {
        $removed = 0;

        foreach ($this->files() as $path) {
            if ($this->read($path) === null && file_exists($path) && unlink($path)) {
                ++$removed;
            }
        }

        return $removed;
    }

    /**
     * Traduit une durée de vie en horodatage d'expiration.
     *
     * Seul 0 signifie « sans expiration ». Une durée négative — produite par un
     * calcul de temps restant déjà écoulé — expire immédiatement au lieu d'être
     * conservée indéfiniment.
     */
    private function expiryFor(int $ttl): int
    {
        return match (true) {
            $ttl > 0 => time() + $ttl,
            $ttl < 0 => time() - 1,
            default => 0,
        };
    }

    /**
     * @return array{expires: int, value: mixed}|null
     */
    private function read(string $path): ?array
    {
        if (!is_readable($path)) {
            return null;
        }

        $raw = file_get_contents($path);

        if ($raw === false) {
            return null;
        }

        $entry = @unserialize($raw, ['allowed_classes' => false]);

        if (!is_array($entry) || !array_key_exists('value', $entry)) {
            return null;
        }

        $expires = (int) ($entry['expires'] ?? 0);

        if ($expires !== 0 && $expires < time()) {
            @unlink($path);

            return null;
        }

        return ['expires' => $expires, 'value' => $entry['value']];
    }

    /**
     * @return array<int, string>
     */
    private function files(): array
    {
        return glob($this->directory . '/' . $this->prefix . '-*.cache') ?: [];
    }

    private function path(string $key): string
    {
        return sprintf('%s/%s-%s.cache', $this->directory, $this->prefix, hash('xxh128', $key));
    }

    private function ensureDirectory(): bool
    {
        return is_dir($this->directory)
            || mkdir($this->directory, 0o750, true)
            || is_dir($this->directory);
    }
}
