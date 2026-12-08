<?php

declare(strict_types=1);

namespace AtlasTorrent\Support;

/**
 * Archive ZIP construite en mémoire, sans extension PHP.
 *
 * `ext-zip` ne fait pas partie des dépendances du projet et ne peut pas être
 * exigée d'un hébergement existant. Les fichiers sont stockés tels quels
 * (méthode 0, sans compression) : un .torrent est déjà dense, la compression
 * n'y gagnerait presque rien et coûterait une dépendance.
 *
 * Seul le format ZIP 2.0 est produit : il convient tant que l'archive et
 * chacun de ses fichiers restent sous 4 Gio, ce qui est le cas d'un lot de
 * fichiers .torrent.
 */
final class ZipWriter
{
    /** @var list<array{name: string, contents: string, crc: int, offset: int}> */
    private array $entries = [];

    private string $body = '';

    /**
     * Ajoute un fichier. Un nom déjà pris reçoit un suffixe numéroté : deux
     * torrents peuvent porter le même titre, et une archive à doublons
     * s'extrait mal.
     */
    public function add(string $name, string $contents): void
    {
        $name = $this->uniqueName($this->safeName($name));
        $crc = crc32($contents);

        $this->entries[] = ['name' => $name, 'contents' => $contents, 'crc' => $crc, 'offset' => strlen($this->body)];
        $this->body .= $this->localHeader($name, $crc, strlen($contents)) . $contents;
    }

    public function isEmpty(): bool
    {
        return $this->entries === [];
    }

    /** Octets de l'archive complète. */
    public function build(): string
    {
        $directory = '';

        foreach ($this->entries as $entry) {
            $directory .= pack('VvvvvvvVVVvvvvvVV',
                0x02014b50,            // signature d'entrée du catalogue
                0x0314,                // version ayant produit l'archive
                20,                    // version minimale pour l'extraire (2.0)
                0x0800,                // drapeau : noms encodés en UTF-8
                0,                     // méthode : stockage sans compression
                0, 0,                  // date et heure MS-DOS, laissées nulles
                $entry['crc'],
                strlen($entry['contents']),
                strlen($entry['contents']),
                strlen($entry['name']),
                0, 0, 0, 0, 0,         // extra, commentaire, disque, attributs
                $entry['offset'],
            ) . $entry['name'];
        }

        return $this->body . $directory . pack('VvvvvVVv',
            0x06054b50,                // fin du catalogue
            0, 0,
            count($this->entries),
            count($this->entries),
            strlen($directory),
            strlen($this->body),
            0,
        );
    }

    private function localHeader(string $name, int $crc, int $size): string
    {
        return pack('VvvvvvVVVvv', 0x04034b50, 20, 0x0800, 0, 0, 0, $crc, $size, $size, strlen($name), 0) . $name;
    }

    /**
     * Un nom de fichier dans une archive ne doit désigner que lui-même : ni
     * chemin, ni remontée de dossier, sans quoi l'extraction écrirait
     * n'importe où sur la machine de celui qui l'ouvre.
     */
    private function safeName(string $name): string
    {
        $name = str_replace(['\\', '/', "\0"], '-', $name);
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? $name);
        $name = ltrim($name, '.');

        return $name === '' ? 'fichier' : mb_substr($name, 0, 150);
    }

    private function uniqueName(string $name): string
    {
        $taken = array_column($this->entries, 'name');

        if (!in_array($name, $taken, true)) {
            return $name;
        }

        $extension = ($dot = strrpos($name, '.')) !== false ? substr($name, $dot) : '';
        $stem = $extension === '' ? $name : substr($name, 0, $dot);

        for ($index = 2; ; $index++) {
            $candidate = $stem . ' (' . $index . ')' . $extension;

            if (!in_array($candidate, $taken, true)) {
                return $candidate;
            }
        }
    }
}
