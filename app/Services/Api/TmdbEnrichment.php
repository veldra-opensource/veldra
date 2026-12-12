<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Api;

use AtlasTorrent\Core\Http\Request;
use AtlasTorrent\Repositories\TorrentAttributeRepository;
use AtlasTorrent\Repositories\TorrentCategoryRepository;
use AtlasTorrent\Services\Torrent\Suggestion\ReleaseNameParser;
use AtlasTorrent\Services\Torrent\Suggestion\SuggestionImageFetcher;
use AtlasTorrent\Services\Torrent\TmdbLookupService;
use AtlasTorrent\Services\Torrent\TorrentFileReader;
use AtlasTorrent\Services\Torrent\TorrentScreenshotService;
use Throwable;

/**
 * Complète une publication API avec la fiche TMDB, à la demande du client.
 *
 * C'est l'équivalent serveur du bouton « Utiliser cette correspondance » du
 * formulaire web : description, identifiants externes, genres et affiches.
 * Rien de ce que le client a fourni n'est remplacé ; seuls les champs vides
 * sont complétés.
 *
 * Une fiche introuvable n'est pas une erreur : la publication suit son cours
 * avec ce que le client a envoyé, et la réponse dit pourquoi rien n'a été
 * ajouté.
 */
final class TmdbEnrichment
{
    /** Même plafond que la validation de la publication : au-delà, l'envoi est refusé. */
    private const DESCRIPTION_MAX = 20000;

    public function __construct(
        private readonly TmdbLookupService $tmdb,
        private readonly TorrentFileReader $reader,
        private readonly TorrentCategoryRepository $categories,
        private readonly TorrentAttributeRepository $attributes,
        private readonly ReleaseNameParser $parser,
        private readonly SuggestionImageFetcher $images,
        private readonly TorrentScreenshotService $screenshots,
    ) {
    }

    public function requested(Request $request): bool
    {
        return $request->string('tmdb_lookup') === '1';
    }

    /**
     * Interroge TMDB et prépare les champs à compléter.
     *
     * @return array{overrides: array<string, mixed>, images: array<int, string>, report: array<string, mixed>}
     */
    public function prepare(Request $request, int $userId): array
    {
        $input = $request->all();
        $torrent = $this->torrent($request);
        $release = trim((string) ($input['title'] ?? '')) ?: ($torrent['name'] ?? '');
        $categoryId = (int) ($input['category_id'] ?? 0);
        $category = $categoryId > 0 ? $this->categories->findActiveById($categoryId) : null;
        $tmdbId = is_numeric($input['tmdb_id'] ?? null) && (int) $input['tmdb_id'] > 0 ? (int) $input['tmdb_id'] : null;

        $kind = in_array($input['tmdb_type'] ?? null, ['movie', 'tv'], true)
            ? (string) $input['tmdb_type']
            : $this->parser->detectKind(
                $release,
                $category !== null ? (string) $category['slug'] : null,
                $torrent !== null ? $this->parser->detectKindFromFiles($torrent['files'], $torrent['name']) : null,
            );

        // Un identifiant sans type désigne un film : c'est le cas courant, et
        // essayer aussi les séries rattacherait une fiche sans rapport.
        if ($tmdbId !== null && $kind === null) {
            $kind = 'movie';
        }

        if ($release === '' && $tmdbId === null) {
            return $this->none(['status' => TmdbLookupService::NOT_FOUND]);
        }

        $fiche = $this->tmdb->lookup($userId, $release, $kind, $tmdbId);

        if ($fiche['status'] !== TmdbLookupService::APPLIED) {
            return $this->none(['status' => $fiche['status']]);
        }

        $overrides = [];
        $description = trim((string) ($input['description'] ?? ''));
        $fiche_texte = $this->tmdb->description($fiche);

        if ($description === '') {
            $overrides['description'] = $fiche_texte;
        } elseif (($input['tmdb_description'] ?? '') === 'prepend') {
            // Le client demande explicitement de compléter sa description au
            // lieu de la laisser telle quelle : sans cette demande, un texte
            // envoyé reste intact, car le site n'a pas à réécrire ce que
            // quelqu'un a rédigé.
            $complete = $this->prepend($fiche_texte, $description);

            if ($complete !== null) {
                $overrides['description'] = $complete;
            }
        }

        foreach ([
            'tmdb_id' => $fiche['id'],
            // La nature accompagne toujours l'identifiant : seule, une fiche
            // TMDB n'a pas d'adresse, `/movie/<id>` et `/tv/<id>` désignant
            // deux œuvres différentes.
            'tmdb_type' => $fiche['type'] ?? null,
            'imdb_id' => $fiche['imdb_id'],
            'tvdb_id' => $fiche['tvdb_id'],
        ] as $champ => $valeur) {
            if (trim((string) ($input[$champ] ?? '')) === '' && $valeur !== null) {
                $overrides[$champ] = (string) $valeur;
            }
        }

        $genres = $category !== null ? $this->genreValues((int) $category['id'], $fiche['genres'], $input['attributes'] ?? []) : [];

        if ($genres !== []) {
            $attributs = is_array($input['attributes'] ?? null) ? $input['attributes'] : [];
            $attributs['genre'] = $genres;
            $overrides['attributes'] = $attributs;
        }

        if ($kind === 'tv' && $category !== null && ($category['slug'] ?? '') === 'series' && $torrent !== null) {
            $pack = self::verifiedPack($torrent['files'], $fiche['season_counts'] ?? [], $fiche['series_ended'] ?? false);
            if ($pack !== null) {
                $values = [];
                // array_walk_recursive() prend son tableau par référence : une
                // expression `??` n'est pas une variable et lève une Error.
                $choisis = $overrides['attributes'] ?? $input['attributes'] ?? [];
                array_walk_recursive($choisis, static function ($value) use (&$values): void {
                    $values[] = (int) $value;
                });
                foreach ($this->attributes->groupsForCategory((int) $category['id']) as $group) {
                    $slug = $group['slug'];
                    if ($slug !== 'decoupage' && !($slug === 'statut' && ($fiche['series_ended'] ?? false))) {
                        continue;
                    }
                    $options = array_column($group['values'], 'id', 'slug');
                    $chosen = array_intersect($values, array_values($options));
                    if ($slug === 'decoupage' && $chosen !== [] && !in_array($options['pack-en-cours'] ?? -1, $chosen, true)) {
                        continue;
                    }
                    if ($slug === 'statut' && $chosen !== []) {
                        continue;
                    }
                    $target = $options[$slug === 'decoupage' ? $pack : 'terminee'] ?? null;
                    if ($target !== null) {
                        $values = array_values(array_diff($values, array_values($options)));
                        $values[] = $target;
                    }
                }
                $overrides['attributes'] = array_values(array_unique($values));
            }
        }

        return [
            'overrides' => $overrides,
            'images' => array_values(array_filter([$fiche['poster'], $fiche['backdrop']])),
            'report' => [
                'status' => TmdbLookupService::APPLIED,
                'id' => $fiche['id'],
                'type' => $fiche['type'],
                'title' => $fiche['title'],
                'year' => $fiche['year'],
                'imdb_id' => $fiche['imdb_id'],
                'filled' => array_values(array_diff(array_keys($overrides), ['attributes'])),
                'genres' => count($genres),
                'images' => 0,
            ],
        ];
    }

    /**
     * Compare uniquement les fichiers vidéo et leurs numéros d'épisodes.
     * Une absence de preuve ne transforme jamais un pack en intégrale.
     */
    public static function verifiedPack(array $files, array $counts, bool $ended): ?string
    {
        if ($counts === []) {
            return null;
        }
        $bySeason = [];
        $absolute = [];
        $videos = 0;
        foreach ($files as $file) {
            $path = (string) ($file['path'] ?? '');
            if (!preg_match('/\.(mkv|mp4|avi|m4v|ts|mov|webm)$/i', $path)
                || preg_match('/(?:^|[\/ ._-])(?:sample|trailer)s?(?:[\/ ._-]|$)/i', $path)) {
                continue;
            }
            ++$videos;
            $name = basename($path);
            if (preg_match('/\bS(\d{1,2})E(\d{1,4})\b/i', $name, $m)) {
                $bySeason[(int) $m[1]][(int) $m[2]] = true;
            } elseif (preg_match('/(?:^|[ ._-])E(?:P)?[ ._-]*(\d{1,4})(?=$|[ ._-])/i', $name, $m)) {
                $absolute[(int) $m[1]] = true;
                if (preg_match('/(?:season|saison)[ ._-]*(\d{1,2})(?:\/|$)/i', $path, $s)) {
                    $bySeason[(int) $s[1]][(int) $m[1]] = true;
                }
            }
        }
        $exact = static function (array $set, int $n): bool {
            return $n > 0 && count($set) === $n && array_diff(range(1, $n), array_keys($set)) === [];
        };
        $total = array_sum($counts);
        if ($ended && $videos === $total && $exact($absolute, $total)) {
            return 'serie-complete';
        }
        $complete = [];
        foreach ($counts as $season => $count) {
            if ($exact($bySeason[$season] ?? [], $count)) {
                $complete[] = $season;
            }
        }
        if ($ended && $videos === $total && count($complete) === count($counts)) {
            return 'serie-complete';
        }
        if (count($complete) === 1 && count($bySeason) === 1 && $videos === $counts[$complete[0]]) {
            return 'saison-complete';
        }
        return null;
    }

    /**
     * Ajoute les affiches à la publication créée.
     *
     * @param array<int, string> $urls
     * @return int Nombre d'images ajoutées.
     */
    /**
     * Place la fiche au-dessus de la description reçue.
     *
     * Renvoie `null` quand il n'y a rien à ajouter : fiche vide, fiche déjà
     * présente dans le texte, ou résultat trop long pour être accepté à la
     * publication — mieux vaut la description d'origine qu'un envoi refusé.
     */
    private function prepend(string $fiche, string $description): ?string
    {
        $fiche = trim($fiche);

        if ($fiche === '' || str_contains($description, $fiche)) {
            return null;
        }

        $complete = $fiche . "\n\n" . $description;

        return mb_strlen($complete) <= self::DESCRIPTION_MAX ? $complete : null;
    }

    public function attachImages(int $torrentId, array $urls): int
    {
        $octets = [];

        foreach ($urls as $url) {
            $image = $this->images->download($url);

            if ($image !== null) {
                $octets[] = $image['bytes'];
            }
        }

        return $octets === [] ? 0 : $this->screenshots->appendImages($torrentId, $octets);
    }

    /**
     * Options du groupe « genre » de la catégorie qui correspondent aux genres
     * TMDB, sauf si le client a déjà choisi un genre.
     *
     * @param array<int, string> $genres Libellés du classement du site.
     * @return array<int, int>
     */
    private function genreValues(int $categoryId, array $genres, mixed $submitted): array
    {
        $groupe = null;

        foreach ($this->attributes->groupsForCategory($categoryId) as $candidat) {
            if ($candidat['slug'] === 'genre') {
                $groupe = $candidat;
                break;
            }
        }

        if ($groupe === null || $genres === []) {
            return [];
        }

        $proposes = [];
        array_walk_recursive($submitted, static function (mixed $valeur) use (&$proposes): void {
            $proposes[] = (int) $valeur;
        });

        $options = array_column($groupe['values'], 'id');

        if (array_intersect($options, $proposes) !== []) {
            return [];
        }

        $voulus = array_map(static fn (string $g): string => mb_strtolower($g), $genres);
        $retenus = array_values(array_map(
            static fn (array $v): int => (int) $v['id'],
            array_filter($groupe['values'], static fn (array $v): bool => in_array(mb_strtolower($v['name']), $voulus, true)),
        ));

        return $groupe['multiple'] ? $retenus : array_slice($retenus, 0, 1);
    }

    /**
     * Nom et fichiers du .torrent envoyé, ou null s'il est absent ou illisible :
     * la publication elle-même rapportera alors l'erreur.
     *
     * @return array{name: string, files: array<int, array{path: string, size: int}>}|null
     */
    private function torrent(Request $request): ?array
    {
        $file = $request->file('torrent');
        $chemin = (string) ($file['tmp_name'] ?? '');

        if ($chemin === '' || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($chemin)) {
            return null;
        }

        try {
            $meta = $this->reader->read((string) file_get_contents($chemin));
        } catch (Throwable) {
            return null;
        }

        return ['name' => (string) $meta['name'], 'files' => $meta['files']];
    }

    /**
     * @param array<string, mixed> $report
     * @return array{overrides: array<string, mixed>, images: array<int, string>, report: array<string, mixed>}
     */
    private function none(array $report): array
    {
        return ['overrides' => [], 'images' => [], 'report' => $report];
    }
}
