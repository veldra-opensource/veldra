<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Torrent;

use AtlasTorrent\Repositories\TorrentVersionRepository;

/**
 * Versions déjà présentes pour une œuvre, et repérage des doublons possibles.
 *
 * Deux versions sont jugées équivalentes quand elles partagent la même
 * résolution, source, codec vidéo, dynamique et langue audio ; pour une
 * série, le même découpage (saison ou épisode) s'y ajoute, sinon S01 et S02
 * passeraient pour un doublon. Ce verdict-là n'empêche rien : il renseigne
 * l'uploader et prévient la modération, qui tranche.
 *
 * La « place » est plus large : résolution, source et langue (et le découpage
 * pour une série). Le codec et la dynamique n'en font pas partie. Une place
 * prise refuse le dépôt, voir {@see occupant()}.
 */
final class ExistingVersionsService
{
    /** Groupes d'attributs qui font l'identité d'une version vidéo. */
    private const SIGNATURE = ['resolution', 'source', 'codec-video', 'dynamique', 'langue-audio'];

    /** Groupes d'attributs qui font la place d'une version. */
    public const SLOT = ['resolution', 'source', 'langue-audio'];

    public function __construct(private readonly TorrentVersionRepository $versions)
    {
    }

    /**
     * Versions connues d'une œuvre, avec leurs attributs.
     *
     * @return array<int, array<string, mixed>>
     */
    public function forWork(int $tmdbId, ?string $type, ?int $excludeId = null): array
    {
        $rows = $this->versions->forWork($tmdbId, $type, $excludeId);
        $ids = array_map(static fn (array $r): int => (int) $r['id'], $rows);
        $attributs = $this->versions->attributesFor($ids);
        $libelles = $this->versions->labelsFor($ids);

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'title' => (string) $row['title'],
            'status' => (string) $row['status'],
            'size_bytes' => (int) $row['size_bytes'],
            'seeders' => (int) $row['seeders'],
            'created_at' => (string) $row['created_at'],
            'attributes' => $attributs[(int) $row['id']] ?? [],
            'labels' => $libelles[(int) $row['id']] ?? [],
        ], $rows);
    }

    /**
     * Versions existantes qui ressemblent au torrent donné.
     *
     * @param array<string, array<int, string>> $attributes Attributs du torrent déposé.
     * @return array<int, array<string, mixed>>
     */
    public function similar(int $tmdbId, ?string $type, string $title, array $attributes, ?int $excludeId = null): array
    {
        // Sans résolution, la comparaison ne dit rien : mieux vaut se taire
        // que d'alerter le staff sur chaque dépôt mal renseigné.
        if (($attributes['resolution'] ?? []) === []) {
            return [];
        }

        $decoupage = $type === 'tv' ? $this->decoupage($title) : null;
        $found = [];

        foreach ($this->forWork($tmdbId, $type, $excludeId) as $version) {
            if ($type === 'tv' && $decoupage !== $this->decoupage($version['title'])) {
                continue;
            }

            if ($this->signature($attributes) === $this->signature($version['attributes'])) {
                $found[] = $version;
            }
        }

        return $found;
    }

    /**
     * La version qui occupe déjà la place d'un dépôt, ou null si elle est libre.
     *
     * Une place n'est comparée que si résolution, source et langue sont toutes
     * renseignées, de part et d'autre : une fiche migrée aux attributs vides
     * ne bloque personne, et un dépôt incomplet n'est pas refusé sur une
     * supposition. Les langues se recoupent : un MULTi prend la place d'un
     * VFF s'il en contient un.
     *
     * @param array<int, int> $valueIds Valeurs d'attributs cochées au dépôt.
     * @return array<string, mixed>|null
     */
    public function occupant(int $tmdbId, ?string $type, string $title, array $valueIds): ?array
    {
        $attributs = $this->versions->slugsForValues($valueIds);

        if (!$this->slotComplete($attributs)) {
            return null;
        }

        $decoupage = $type === 'tv' ? $this->decoupage($title) : null;

        foreach ($this->forWork($tmdbId, $type) as $version) {
            if ($type === 'tv' && $decoupage !== $this->decoupage($version['title'])) {
                continue;
            }

            if ($this->sameSlot($attributs, $version['attributes'])) {
                return $version;
            }
        }

        return null;
    }

    /** @param array<string, array<int, string>> $attributes */
    private function slotComplete(array $attributes): bool
    {
        foreach (self::SLOT as $groupe) {
            if (($attributes[$groupe] ?? []) === []) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, array<int, string>> $a
     * @param array<string, array<int, string>> $b
     */
    private function sameSlot(array $a, array $b): bool
    {
        if (!$this->slotComplete($b)) {
            return false;
        }

        foreach (self::SLOT as $groupe) {
            if (array_intersect($a[$groupe], $b[$groupe]) === []) {
                return false;
            }
        }

        return true;
    }

    /**
     * Versions existantes qui ressemblent à un torrent déjà enregistré.
     *
     * @return array<int, array<string, mixed>>
     */
    public function similarToTorrent(int $torrentId): array
    {
        $identite = $this->versions->identity($torrentId);

        if ($identite === null) {
            return [];
        }

        $attributs = $this->versions->attributesFor([$torrentId])[$torrentId] ?? [];

        return $this->similar($identite['tmdb_id'], $identite['tmdb_type'], $identite['title'], $attributs, $torrentId);
    }

    /** @param array<string, array<int, string>> $attributes */
    private function signature(array $attributes): string
    {
        $parts = [];

        foreach (self::SIGNATURE as $groupe) {
            $valeurs = $attributes[$groupe] ?? [];
            sort($valeurs);
            $parts[] = $groupe . '=' . implode(',', $valeurs);
        }

        return implode('|', $parts);
    }

    /** « S02E06 » ou « S02 » lu dans le titre ; null quand rien ne s'y trouve. */
    private function decoupage(string $title): ?string
    {
        if (preg_match('/\bS(\d{1,2})(?:E(\d{1,3}))?\b/i', $title, $m) !== 1) {
            return null;
        }

        return sprintf('S%02d', (int) $m[1]) . (isset($m[2]) && $m[2] !== '' ? sprintf('E%02d', (int) $m[2]) : '');
    }
}
