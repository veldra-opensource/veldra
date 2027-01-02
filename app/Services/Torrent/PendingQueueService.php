<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Torrent;

use AtlasTorrent\Repositories\TorrentPublishRepository;
use AtlasTorrent\Repositories\TorrentReleaseTagsRepository;
use AtlasTorrent\Repositories\TorrentSeedReminderRepository;
use AtlasTorrent\Repositories\UserRepository;

/**
 * File de validation, triée par preuve de seed.
 *
 * Seule une publication dont l'auteur seede peut être mise en ligne : le staff
 * voit donc d'abord celles-là, puis celles dont l'état est inconnu (tracker
 * muet), puis celles sans seed. Dans chaque groupe, la plus ancienne passe en
 * premier. Le tri porte sur toute la file, pas seulement
 * sur la page affichée : sinon une publication prête resterait cachée en
 * page 3 derrière des pages d'attente.
 */
final class PendingQueueService
{
    /** Taille d'un lot de vérification, jamais une limite du catalogue. */
    private const BATCH_SIZE = 500;

    private const RANG = [
        SeedVerificationService::SEEDE => 0,
        SeedVerificationService::INCONNU => 1,
        SeedVerificationService::NON_SEEDE => 2,
    ];

    public function __construct(
        private readonly TorrentPublishRepository $publications,
        private readonly SeedVerificationService $seedCheck,
        private readonly TorrentSeedReminderRepository $reminders,
        private readonly TorrentReleaseTagsRepository $sheets,
    ) {
    }

    /**
     * `reminders` donne, par publication, la date de la dernière relance
     * automatique envoyée à son auteur (voir SeedReminderService).
     *
     * @return array{items: array<int, array<string, mixed>>, seeds: array<int, string>, reminders: array<int, string>, total: int, pages: int, page: int, seedCounts: array<string, int>, filter: string, author: string, authors: list<array{username: string, total: int}>}
     */
    public function page(int $page, int $perPage, string $filter = '', string $author = ''): array
    {
        // Un seul auteur à l'écran : les onglets et leurs compteurs ne parlent
        // plus que de lui, pour ne pas valider la publication d'un autre.
        $author = UserRepository::canonicalize($author);
        $refs = $this->publications->pendingRefs($author);

        $seeds = [];
        foreach (array_chunk($refs, self::BATCH_SIZE) as $batch) {
            $seeds += $this->seedCheck->statuses(array_column($batch, 'uploader_id', 'id'));
        }

        // Une publication dont l'auteur doit corriger quelque chose attend
        // l'auteur, pas le staff : elle a son propre compteur et ne grossit
        // plus « Prêts à valider ».
        $counts = ['seed' => 0, 'no_seed' => 0, 'unknown' => 0, 'correction' => 0];
        foreach ($refs as $ref) {
            $status = $seeds[$ref['id']] ?? SeedVerificationService::INCONNU;
            if (!isset($counts[$status])) {
                $status = SeedVerificationService::INCONNU;
            }
            $seeds[$ref['id']] = $status;
            ++$counts[$ref['correction'] ? 'correction' : $status];
        }

        // La liste principale ne montre que ce qui attend le staff : ce qui
        // attend l'auteur est dans son propre onglet, pour ne pas s'y perdre.
        $filter = isset($counts[$filter]) ? $filter : '';
        $refs = array_values(array_filter(
            $refs,
            static fn (array $ref): bool => $filter === ''
                ? !$ref['correction']
                : ($ref['correction'] ? 'correction' : $seeds[$ref['id']]) === $filter,
        ));
        $total = count($refs);
        $pages = max(1, (int) ceil($total / $perPage));
        $page = max(1, min($page, $pages));

        // usort est stable : l'ancienneté reste l'ordre dans chaque groupe.
        usort($refs, fn (array $a, array $b): int => $this->rang($seeds, $a['id']) <=> $this->rang($seeds, $b['id']));

        $offset = ($page - 1) * $perPage;
        $ids = array_column(array_slice($refs, $offset, $perPage), 'id');

        $items = $this->publications->pendingByIds($ids);
        $fiches = $this->sheets->sheetsFor(array_map('intval', $ids));

        foreach ($items as &$item) {
            // Ce que l'auteur a coché à l'envoi, à comparer au titre.
            $item['sheet'] = $fiches[(int) $item['id']] ?? [];
            $item['sheet_mismatch'] = TitleSheetChecker::mismatches((string) $item['title'], $item['sheet']);
            $item['sheet_source_fix'] = TitleSheetChecker::sourceFix((string) $item['title'], $item['sheet']);
            $item['naming_missing'] = TitleConventionChecker::missing((string) $item['title']);
            $item['naming_site'] = TitleConventionChecker::siteAsGroup((string) $item['title']);
            $item['naming_suggestion'] = TitleConventionChecker::moderatorSuggestion((string) $item['title']);
        }
        unset($item);

        foreach ($items as $item) {
            $seeds[(int) $item['id']] ??= $this->seedCheck->status((int) $item['id'], (int) $item['uploader_id']);
        }

        $itemIds = array_map(static fn (array $i): int => (int) $i['id'], $items);

        return [
            'items' => $items,
            'seeds' => array_intersect_key($seeds, array_flip($itemIds)),
            'reminders' => $this->reminders->lastSent($itemIds),
            'total' => $total,
            'seedCounts' => $counts,
            'filter' => $filter,
            'author' => $author,
            'authors' => $this->publications->pendingAuthors(),
            'pages' => $pages,
            'page' => $page,
        ];
    }

    /**
     * @param array<int, string> $seeds
     */
    private function rang(array $seeds, int $id): int
    {
        return self::RANG[$seeds[$id] ?? SeedVerificationService::INCONNU] ?? 1;
    }
}
