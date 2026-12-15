<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Community;

use AtlasTorrent\Repositories\ContentRequestRepository;
use AtlasTorrent\Services\NotificationService;
use AtlasTorrent\Services\Torrent\TmdbLookupService;
use AtlasTorrent\Services\Torrent\TmdbReference;

/**
 * Demandes de contenu : création (avec fiche TMDB), liste, détail, remplissage
 * et annulation.
 */
final class ContentRequestService
{
    /** Qualités proposées à la création ; `null` veut dire « peu importe ». */
    public const RESOLUTIONS = ['480p', '576p', '720p', '1080p', '2160p'];

    public const FILLED = 'filled';
    public const NOT_FOUND = 'not_found';
    public const NOT_OPEN = 'not_open';
    public const BAD_TORRENT = 'bad_torrent';

    public function __construct(
        private readonly ContentRequestRepository $requests,
        private readonly TmdbReference $references,
        private readonly TmdbLookupService $tmdb,
        private readonly NotificationService $notifications,
    ) {
    }

    /**
     * Crée une demande après avoir normalisé les champs (la validation des
     * règles est faite en amont par le contrôleur). Si le lien de référence
     * est une fiche TMDB, la fiche est lue et conservée ; un échec de TMDB ne
     * bloque jamais la demande.
     *
     * @param array{title: string, description: ?string, category_id: ?int, year: ?int, reference_url: ?string, resolution: ?string, anonymous: bool} $fields
     */
    public function create(int $userId, array $fields): int
    {
        $titre = trim($fields['title']);
        $description = $this->vide($fields['description']);
        $lien = $this->vide($fields['reference_url']);
        $resolution = in_array($fields['resolution'], self::RESOLUTIONS, true) ? $fields['resolution'] : null;
        $annee = $fields['year'];
        $fiche = null;
        $reference = $lien !== null ? $this->references->parse($lien) : null;

        if ($reference !== null) {
            $lecture = $this->tmdb->lookup($userId, $titre, $reference['type'], $reference['id']);

            if (($lecture['status'] ?? '') === TmdbLookupService::APPLIED) {
                $fiche = $this->instantane($lecture);
                $annee ??= $lecture['year'] ?? null;
            }
        }

        return $this->requests->create([
            'user_id' => $userId,
            'title' => $titre,
            'year' => $annee,
            'reference_url' => $lien,
            'description' => $description,
            'category_id' => $fields['category_id'],
            'tmdb_id' => $fiche !== null ? $reference['id'] : null,
            'tmdb_type' => $fiche !== null ? $reference['type'] : null,
            'resolution' => $resolution,
            'anonymous' => $fields['anonymous'] ? 1 : 0,
            'sheet' => $fiche !== null ? json_encode($fiche, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
        ]);
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        return $this->requests->find($id);
    }

    /**
     * Une demande, sa fiche déjà décodée.
     *
     * @return array<string, mixed>|null
     */
    public function detail(int $id): ?array
    {
        $demande = $this->requests->detail($id);

        return $demande === null ? null : $this->avecFiche($demande);
    }

    /**
     * Page de demandes : items, pagination.
     *
     * @return array{items: array<int, mixed>, page: int, perPage: int, total: int, pages: int}
     */
    public function paginated(int $page, int $perPage): array
    {
        $page = max(1, $page);
        $total = $this->requests->count();
        $pages = max(1, (int) ceil($total / $perPage));

        return [
            'items' => array_map(
                fn (array $ligne): array => $this->avecFiche($ligne),
                $this->requests->paginate($perPage, ($page - 1) * $perPage),
            ),
            'page' => $page,
            'perPage' => $perPage,
            'total' => $total,
            'pages' => $pages,
        ];
    }

    /**
     * Remplit une demande avec un torrent publié et prévient le demandeur.
     *
     * @return string `FILLED`, `NOT_FOUND`, `NOT_OPEN` ou `BAD_TORRENT`.
     */
    public function fill(int $requestId, int $torrentId, int $actorId): string
    {
        $demande = $this->requests->detail($requestId);

        if ($demande === null) {
            return self::NOT_FOUND;
        }

        if ($demande['status'] !== 'open') {
            return self::NOT_OPEN;
        }

        if (!$this->requests->torrentIsActive($torrentId)) {
            return self::BAD_TORRENT;
        }

        if (!$this->requests->markFilled($requestId, $torrentId, $actorId)) {
            return self::NOT_OPEN;
        }

        $this->notifications->notify(
            (int) $demande['user_id'],
            'request.filled',
            'Votre demande « ' . $demande['title'] . ' » est remplie.',
            '/demandes/' . $requestId,
            $actorId,
            'content_request',
            $requestId,
        );

        return self::FILLED;
    }

    public function cancel(int $requestId, int $userId): bool
    {
        return $this->requests->deleteForUser($requestId, $userId);
    }

    /**
     * Ce qu'on garde d'une fiche TMDB : de quoi l'afficher, rien de plus.
     *
     * @param array<string, mixed> $lecture
     * @return array<string, mixed>
     */
    private function instantane(array $lecture): array
    {
        $garde = ['title', 'original_title', 'year', 'overview', 'genres', 'crew_label', 'crew', 'cast', 'imdb_id', 'poster', 'backdrop'];

        return array_intersect_key($lecture, array_flip($garde));
    }

    /**
     * @param array<string, mixed> $ligne
     * @return array<string, mixed>
     */
    private function avecFiche(array $ligne): array
    {
        $fiche = is_string($ligne['sheet'] ?? null) ? json_decode($ligne['sheet'], true) : null;
        $ligne['sheet'] = is_array($fiche) ? $fiche : null;

        return $ligne;
    }

    private function vide(?string $valeur): ?string
    {
        $valeur = $valeur === null ? null : trim($valeur);

        return $valeur === '' ? null : $valeur;
    }
}
