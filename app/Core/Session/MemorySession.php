<?php

declare(strict_types=1);

namespace AtlasTorrent\Core\Session;

/**
 * Session en mémoire, le temps d'un processus.
 *
 * En ligne de commande il n'y a pas de visiteur : rien à relire au prochain
 * appel, rien à écrire sur le disque. Les services qui tiennent un quota par
 * session — le téléchargement des affiches, par exemple — réclament pourtant
 * le contrat ; cette implémentation le remplit sans rien conserver, et le
 * quota repart simplement à zéro à chaque exécution.
 *
 * Elle n'a pas sa place derrière une requête web : sans persistance, elle
 * perdrait l'authentification d'une page à l'autre.
 */
final class MemorySession implements SessionStore
{
    /** @var array<string, mixed> */
    private array $data = [];

    /** @var array<string, mixed> */
    private array $flash = [];

    public function start(): void
    {
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->data[$key] ?? $default;
    }

    public function put(string $key, mixed $value): void
    {
        $this->data[$key] = $value;
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->data);
    }

    public function forget(string $key): void
    {
        unset($this->data[$key]);
    }

    public function pull(string $key, mixed $default = null): mixed
    {
        $value = $this->get($key, $default);
        $this->forget($key);

        return $value;
    }

    public function flash(string $key, mixed $value): void
    {
        $this->flash[$key] = $value;
    }

    public function getFlash(string $key, mixed $default = null): mixed
    {
        return $this->flash[$key] ?? $default;
    }

    public function hasFlash(string $key): bool
    {
        return array_key_exists($key, $this->flash);
    }

    public function regenerate(): void
    {
    }

    public function destroy(): void
    {
        $this->flush();
    }

    public function flush(): void
    {
        $this->data = [];
        $this->flash = [];
    }

    public function id(): string
    {
        return 'cli';
    }
}
