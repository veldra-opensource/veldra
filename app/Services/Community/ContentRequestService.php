<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Community;

use AtlasTorrent\Core\Database\Connection;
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

    public const BOUNTY_SET = 'set';
    public const BOUNTY_INVALID = 'invalid';
    public const BOUNTY_FUNDS = 'funds';
    public const BOUNTY_REFUSED = 'refused';

    public function __construct(
        private readonly ContentRequestRepository $requests,
        private readonly TmdbReference $references,
        private readonly TmdbLookupService $tmdb,
        private readonly NotificationService $notifications,
        private readonly RequestBountyService $bounties,
        private readonly Connection $connection,
    ) {
    }

    /**
     * Crée une demande après avoir normalisé les champs (la validation des
     * règles est faite en amont par le contrôleur). Si le lien de référence
     * est une fiche TMDB, la fiche est lue et conservée ; un échec de TMDB ne
     * bloque jamais la demande. Une prime est mise de côté dans la même
     * transaction : si le solde ne suffit pas, rien n'est créé.
     *
     * @param array{bounty?: int, title: string, description: ?string, category_id: ?int, year: ?int, reference_url: ?string, resolution: ?string, anonymous: bool} $fields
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

        $prime = (int) ($fields['bounty'] ?? 0);

        if ($prime > 0 && !$this->bounties->validAmount($prime)) {
            throw new \DomainException(self::BOUNTY_INVALID);
        }

        $champs = [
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
        ];

        return $this->connection->transaction(function () use ($champs, $prime, $userId): int {
            $id = $this->requests->create($champs);

            if ($prime > 0) {
                $this->poserPrime($id, $userId, $prime);
            }

            return $id;
        });
    }

    /**
     * Ajoute une prime à une demande ouverte qui n'en a pas (auteur seulement).
     *
     * @return string `BOUNTY_SET`, `BOUNTY_INVALID`, `BOUNTY_FUNDS` ou `BOUNTY_REFUSED`.
     */
    public function addBounty(int $requestId, int $userId, int $amount): string
    {
        if (!$this->bounties->validAmount($amount)) {
            return self::BOUNTY_INVALID;
        }

        try {
            $this->connection->transaction(function () use ($requestId, $userId, $amount): void {
                $this->poserPrime($requestId, $userId, $amount);
            });
        } catch (\DomainException $refus) {
            return $refus->getMessage();
        }

        return self::BOUNTY_SET;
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

        $uploader = $this->requests->activeTorrentUploader($torrentId);

        if ($uploader === null) {
            return self::BAD_TORRENT;
        }

        $verse = $this->connection->transaction(function () use ($requestId, $torrentId, $actorId, $uploader): ?array {
            // État relu sous verrou : une prime posée ou une demande retirée
            // entre-temps ne doit ni être versée sur un montant périmé ni
            // l'être deux fois.
            $verrou = $this->requests->lockForUpdate($requestId);

            if ($verrou === null || $verrou['status'] !== 'open'
                || !$this->requests->markFilled($requestId, $torrentId, $actorId)
            ) {
                return null;
            }

            $this->verserPrime($verrou, $uploader);

            return $verrou;
        });

        if ($verse === null) {
            return self::NOT_OPEN;
        }

        $demande['bounty'] = $verse['bounty'];

        if ((int) $demande['bounty'] > 0 && $uploader !== (int) $demande['user_id']) {
            $this->notifications->notify(
                $uploader,
                'request.reward',
                'Vous recevez ' . (int) $demande['bounty'] . ' pts pour la demande « ' . $demande['title'] . ' ».',
                '/demandes/' . $requestId,
                $actorId,
                'content_request',
                $requestId,
            );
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

    /**
     * Demandes ouvertes à proposer dans le formulaire d'envoi.
     *
     * @return array<int, array<string, mixed>>
     */
    public function openChoices(): array
    {
        return $this->requests->openForPicker(100);
    }

    public function isOpen(int $requestId): bool
    {
        return $this->requests->isOpen($requestId);
    }

    /**
     * Appelé quand un torrent passe en ligne : si son auteur l'avait déposé
     * pour répondre à une demande encore ouverte, et que sa fiche TMDB est
     * celle de la demande, elle est remplie (prime versée, demandeur prévenu).
     *
     * Sans correspondance prouvée (fiche différente ou absente d'un côté), la
     * demande reste ouverte : le staff tranche depuis la fiche de la demande.
     * La mise en ligne du torrent n'en dépend jamais.
     */
    public function fulfillFromTorrent(int $torrentId, int $actorId): void
    {
        $requestId = $this->requests->requestOfTorrent($torrentId);

        if ($requestId !== null && $this->requests->torrentMatches($requestId, $torrentId) === true) {
            $this->fill($requestId, $torrentId, $actorId);
        }
    }

    /** Fiche TMDB du torrent identique à celle de la demande ? null si on ne peut pas comparer. */
    public function matches(int $requestId, int $torrentId): ?bool
    {
        return $this->requests->torrentMatches($requestId, $torrentId);
    }

    /**
     * Torrents déposés pour répondre à cette demande (staff).
     *
     * @return array<int, array<string, mixed>>
     */
    public function proposals(int $requestId): array
    {
        return $this->requests->proposals($requestId);
    }

    /**
     * Supprime une demande : réservé au staff (`$asStaff`), pour qu'un auteur ne
     * puisse pas reprendre sa prime pendant qu'un uploader y répond. La prime
     * d'une demande encore ouverte est rendue à l'auteur ; une demande remplie
     * l'a déjà versée.
     */
    public function cancel(int $requestId, bool $asStaff): bool
    {
        if (!$asStaff) {
            return false;
        }

        return $this->connection->transaction(function () use ($requestId): bool {
            // Sous verrou : un remplissage en cours est attendu, sinon la prime
            // serait versée à l'uploader puis rendue à l'auteur.
            $demande = $this->requests->lockForUpdate($requestId);

            if ($demande === null) {
                return false;
            }

            if ($this->requests->delete($requestId) === 0) {
                return false;
            }

            if ($demande['status'] === 'open') {
                $this->bounties->refund($demande['user_id'], $requestId, $demande['bounty']);
            }

            return true;
        });
    }

    /**
     * À appeler dans une transaction : l'exception l'annule.
     *
     * @throws \DomainException `BOUNTY_REFUSED` (pas votre demande, fermée ou déjà primée)
     *                          ou `BOUNTY_FUNDS` (solde insuffisant).
     */
    private function poserPrime(int $requestId, int $userId, int $amount): void
    {
        if (!$this->requests->setBounty($requestId, $userId, $amount)) {
            throw new \DomainException(self::BOUNTY_REFUSED);
        }

        if (!$this->bounties->hold($userId, $requestId, $amount)) {
            throw new \DomainException(self::BOUNTY_FUNDS);
        }
    }

    /**
     * L'uploader touche la prime ; s'il est lui-même le demandeur, elle lui
     * revient simplement.
     *
     * @param array{id: int, user_id: int, bounty: int} $demande
     */
    private function verserPrime(array $demande, int $uploader): void
    {
        $prime = (int) $demande['bounty'];
        $demandeur = (int) $demande['user_id'];
        $id = (int) $demande['id'];

        if ($uploader === $demandeur) {
            $this->bounties->refund($demandeur, $id, $prime);
        } else {
            $this->bounties->reward($uploader, $id, $prime);
        }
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
