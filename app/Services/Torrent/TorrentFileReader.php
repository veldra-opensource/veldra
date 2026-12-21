<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Torrent;

use AtlasTorrent\Core\Bencode\BencodeDecoder;
use AtlasTorrent\Core\Bencode\BencodeException;
use AtlasTorrent\Core\Exceptions\UploadException;

/**
 * Lecture d'un fichier .torrent déposé par un membre.
 *
 * Extrait ce dont le site a besoin — hash, nom, liste des fichiers, taille,
 * URLs d'annonce — et rien de plus. Un .torrent est dit **public** quand il
 * porte des URLs d'annonce sans drapeau « private » : le site conserve alors
 * ses annonceurs pour interroger les compteurs du swarm public, tout en
 * l'enregistrant aussi auprès de son tracker privé.
 *
 * Tout ce qui vient du fichier est traité comme hostile : chemins, longueurs,
 * noms et URLs sont validés avant d'atteindre la base.
 */
final class TorrentFileReader
{
    /** Un .torrent dépassant cette taille ne décrit pas un contenu raisonnable. */
    private const MAX_BYTES = 2_097_152;

    /** Limite dédiée aux fichiers d'archive lus par le service de migration. */
    public const MAX_LEGACY_BYTES = 3_145_728;

    /** Garde-fou sur le nombre de fichiers décrits. */
    private const MAX_FILES = 20_000;

    /** Nombre maximal d'annonceurs retenus, de quoi couvrir les listes usuelles. */
    private const MAX_ANNOUNCERS = 16;

    /**
     * @return array{
     *     info_hash: string,
     *     info_raw: string,
     *     name: string,
     *     size: int,
     *     files: list<array{path: string, size: int}>,
     *     private: bool,
     *     announce_urls: list<string>,
     *     is_public: bool
     * }
     * @throws UploadException
     */
    public function read(string $contents, bool $legacyImport = false): array
    {
        if ($contents === '') {
            throw new UploadException('Le fichier .torrent est vide.');
        }

        $maxBytes = $legacyImport ? self::MAX_LEGACY_BYTES : self::MAX_BYTES;

        if (strlen($contents) > $maxBytes) {
            throw new UploadException('Le fichier .torrent est trop volumineux.');
        }

        try {
            [$metainfo, $rawInfo] = BencodeDecoder::decodeWithInfo($contents);
        } catch (BencodeException $erreur) {
            throw new UploadException('Ce fichier n’est pas un .torrent valide : ' . $erreur->getMessage());
        }

        if (!is_array($metainfo) || !isset($metainfo['info']) || !is_array($metainfo['info']) || $rawInfo === null) {
            throw new UploadException('Ce fichier .torrent ne contient pas de section « info ».');
        }

        $info = $metainfo['info'];
        $name = $this->readName($info);
        $files = $this->readFiles($info, $name);
        $private = (int) ($info['private'] ?? 0) === 1;
        $announceUrls = $this->readAnnounceUrls($metainfo);

        return [
            // Le hash porte sur les octets reçus : ré-encoder produirait un
            // identifiant que plus aucun client ne reconnaîtrait.
            'info_hash' => sha1($rawInfo),
            // Le dictionnaire tel qu'il est arrivé. C'est lui qui porte les
            // empreintes de pièces, donc le contenu réel : sans lui, le site
            // ne peut que fabriquer un fichier qui ressemble au torrent sans
            // en être un, et rien ne se télécharge.
            'info_raw' => $rawInfo,
            'name' => $name,
            'size' => array_sum(array_column($files, 'size')),
            'files' => $files,
            'private' => $private,
            'announce_urls' => $announceUrls,
            // Public = annonceurs présents et pas de drapeau privé : c'est la
            // signature d'un .torrent de tracker public, qui garde son swarm.
            'is_public' => !$private && $announceUrls !== [],
        ];
    }

    /**
     * Annonceurs du fichier, dédupliqués et validés.
     *
     * Seuls les schémas http(s) sont retenus : ils sont les seuls que le
     * service de scrape peut interroger, et les seuls à réinjecter dans le
     * .torrent reconstruit. Les tiers `announce-list` sont aplatis, l'ordre
     * d'origine est préservé.
     *
     * @param array<string, mixed> $metainfo
     * @return list<string>
     */
    private function readAnnounceUrls(array $metainfo): array
    {
        $raw = [];

        if (is_string($metainfo['announce'] ?? null) && $metainfo['announce'] !== '') {
            $raw[] = $metainfo['announce'];
        }

        if (is_array($metainfo['announce-list'] ?? null)) {
            foreach ($metainfo['announce-list'] as $tier) {
                if (!is_array($tier)) {
                    continue;
                }

                foreach ($tier as $url) {
                    if (is_string($url) && $url !== '') {
                        $raw[] = $url;
                    }
                }
            }
        }

        $urls = [];

        foreach ($raw as $url) {
            if (count($urls) >= self::MAX_ANNOUNCERS) {
                break;
            }

            if (!$this->isHttpUrl($url) || in_array($url, $urls, true)) {
                continue;
            }

            $urls[] = $url;
        }

        return $urls;
    }

    /**
     * @param string $url URL déjà validée, prête pour la base.
     */
    private function isHttpUrl(string $url): bool
    {
        $parts = parse_url($url);

        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            return false;
        }

        $scheme = strtolower((string) $parts['scheme']);

        return in_array($scheme, ['http', 'https'], true);
    }

    /**
     * @param array<string, mixed> $info
     * @throws UploadException
     */
    private function readName(array $info): string
    {
        $name = is_string($info['name'] ?? null) ? trim($info['name']) : '';

        if ($name === '') {
            throw new UploadException('Le fichier .torrent ne nomme pas son contenu.');
        }

        if (!mb_check_encoding($name, 'UTF-8')) {
            throw new UploadException('Le nom du contenu n’est pas lisible.');
        }

        return mb_substr($name, 0, 255);
    }

    /**
     * @param array<string, mixed> $info
     * @return list<array{path: string, size: int}>
     * @throws UploadException
     */
    private function readFiles(array $info, string $name): array
    {
        // Mode « fichier unique » : la taille est portée par `length`.
        if (!isset($info['files'])) {
            $length = $info['length'] ?? null;

            if (!is_int($length) || $length < 0) {
                throw new UploadException('Le fichier .torrent ne déclare pas de taille.');
            }

            return [['path' => $name, 'size' => $length]];
        }

        if (!is_array($info['files']) || $info['files'] === []) {
            throw new UploadException('Le fichier .torrent ne décrit aucun fichier.');
        }

        if (count($info['files']) > self::MAX_FILES) {
            throw new UploadException('Le fichier .torrent décrit trop de fichiers.');
        }

        $files = [];

        foreach ($info['files'] as $entry) {
            if (!is_array($entry) || !is_array($entry['path'] ?? null)) {
                throw new UploadException('Un fichier décrit dans le .torrent est illisible.');
            }

            $length = $entry['length'] ?? null;

            if (!is_int($length) || $length < 0) {
                throw new UploadException('Un fichier décrit dans le .torrent n’a pas de taille.');
            }

            $files[] = ['path' => $this->safePath($entry['path']), 'size' => $length];
        }

        return $files;
    }

    /**
     * Assemble un chemin déclaré en segments.
     *
     * « .. » et « . » sont rejetés : un chemin remontant hors de l'arborescence
     * n'a aucune raison d'être dans un .torrent, et le laisser passer
     * l'afficherait tel quel à tous les visiteurs.
     *
     * @param array<int, mixed> $segments
     * @throws UploadException
     */
    private function safePath(array $segments): string
    {
        $propres = [];

        foreach ($segments as $segment) {
            if (!is_string($segment) || $segment === '' || $segment === '.' || $segment === '..') {
                throw new UploadException('Un chemin de fichier du .torrent est invalide.');
            }

            if (str_contains($segment, "\0") || str_contains($segment, '/') || str_contains($segment, '\\')) {
                throw new UploadException('Un chemin de fichier du .torrent est invalide.');
            }

            $propres[] = $segment;
        }

        if ($propres === []) {
            throw new UploadException('Un chemin de fichier du .torrent est vide.');
        }

        $chemin = implode('/', $propres);

        if (!mb_check_encoding($chemin, 'UTF-8')) {
            throw new UploadException('Un chemin de fichier du .torrent n’est pas lisible.');
        }

        return mb_substr($chemin, 0, 190);
    }
}
