<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Migration;

use AtlasTorrent\Core\Exceptions\ForbiddenException;
use AtlasTorrent\Repositories\Migration\DeferredMigrationBatchRepository;
use AtlasTorrent\Repositories\Legacy\LegacyTorrentRepository;
use AtlasTorrent\Repositories\Migration\MigrationRegistryRepository;
use AtlasTorrent\Repositories\TorrentFavoriteRepository;

/**
 * Reprise des fiches « à compléter » d'un membre.
 *
 * Les fiches viennent du registre partagé, où le serveur de migration a
 * inscrit celles dont un champ obligatoire n'a pas pu être deviné. Le membre
 * les complète, puis `step()` les publie par petits lots, appelé en boucle par
 * la page.
 *
 * Une reprise interrompue puis relancée ne crée aucun doublon : une fiche
 * n'est retirée du registre qu'une fois publiée ou reconnue comme déjà
 * présente (même empreinte), et jamais deux fois comptée.
 */
final class DeferredMigrationService
{
    public function __construct(
        private readonly MigrationRegistryRepository $registry,
        private readonly LegacyTorrentImporter $importer,
        private readonly LegacyTorrentRepository $legacy,
        private readonly TorrentFavoriteRepository $favorites,
        private readonly DeferredMigrationBatchRepository $batches,
        private readonly int $batchSize = 3,
    ) {
    }

    /** @return array{user_id: int, total: int, queue: array<int, array<string, mixed>>, failed?: array<int, array<string, mixed>>}|null */
    public function batch(int $userId): ?array
    {
        return $this->batches->find($userId);
    }

    /**
     * @param array<int, array<string, mixed>> $items Fiches cochées et complètes (MigrationSheetPreview).
     */
    public function queue(int $userId, array $items, int $teamId): void
    {
        $this->batches->exclusively($userId, function () use ($userId, $items, $teamId) {
            if (($this->batch($userId)['queue'] ?? []) !== []) {
                return;
            }

            $queue = [];

            foreach ($items as $item) {
                $answers = $item['proposal'];
                $answers['team_id'] = $teamId > 0 ? $teamId : null;
                $queue[] = ['id' => (int) $item['id'], 'answers' => $answers];
            }

            $this->batches->save($userId, ['user_id' => $userId, 'total' => count($queue), 'queue' => $queue, 'failed' => []]);
        });
    }

    /**
     * Remet en file les fiches restées en erreur (non reprises ou incomplètes).
     * Sans effet tant qu'un lot tourne ou s'il n'y a rien à réessayer. Une fiche
     * déjà publiée est simplement rattachée par `complete()`, jamais dupliquée.
     */
    public function retryFailed(int $userId): bool
    {
        return $this->batches->exclusively($userId, function () use ($userId) {
            $batch = $this->batch($userId);

            if ($batch === null || $batch['queue'] !== [] || empty($batch['failed'])) {
                return false;
            }

            $batch['queue'] = $batch['failed'];
            $batch['total'] = count($batch['queue']);
            $batch['failed'] = [];
            $this->batches->save($userId, $batch);

            return true;
        });
    }

    /**
     * Traite le prochain lot.
     *
     * @return array{done: bool, processed: int, total: int, failed: int, items: array<int, array<string, mixed>>}|null
     */
    public function step(int $userId): ?array
    {
        return $this->batches->exclusively($userId, function () use ($userId) {
            $batch = $this->batch($userId);

            if ($batch === null) {
                return null;
            }

            $items = [];

            foreach (array_slice($batch['queue'], 0, max(1, $this->batchSize)) as $entry) {
                try {
                    $result = $this->complete($userId, (int) $entry['id'], $entry['answers']);
                } catch (ForbiddenException $error) {
                    $result = ['status' => LegacyTorrentImporter::SKIPPED, 'pending' => false, 'detail' => $error->getMessage()];
                }

                $items[] = [
                    'name' => (string) $entry['answers']['title'],
                    'status' => $result['status'],
                    'pending' => $result['pending'],
                    'detail' => $result['detail'],
                ];
                if (in_array($result['status'], [LegacyTorrentImporter::SKIPPED, LegacyTorrentImporter::INCOMPLETE], true)) {
                    $batch['failed'][] = $entry;
                }
                array_shift($batch['queue']);
                $this->batches->save($userId, $batch);
            }

            return [
                'done' => $batch['queue'] === [],
                'processed' => $batch['total'] - count($batch['queue']),
                'total' => $batch['total'],
                'failed' => count($batch['failed'] ?? []),
                'items' => $items,
            ];
        });
    }

    /**
     * Publie une fiche complétée par le membre.
     *
     * @param array<string, mixed> $answers
     * @return array{status: string, torrent_id: int|null, pending: bool, detail: string|null}
     */
    public function complete(int $userId, int $pendingId, array $answers): array
    {
        $entry = $this->registry->findPending($userId, $pendingId);
        $row = $entry === null ? null : $this->legacy->findTorrent((int) $entry['legacy_torrent_id']);

        if ($entry === null || $row === null) {
            return ['status' => LegacyTorrentImporter::SKIPPED, 'torrent_id' => null, 'pending' => false, 'detail' => 'Cette fiche n’est plus à compléter.'];
        }

        $kind = (string) $entry['kind'];
        $result = $this->importer->import($row, $userId, $kind === 'uploads', $answers, deferred: true);

        if (in_array($result['status'], [LegacyTorrentImporter::CREATED, LegacyTorrentImporter::LINKED], true)) {
            $this->registry->resolvePending($userId, $pendingId);

            if ($result['status'] === LegacyTorrentImporter::CREATED) {
                $this->registry->addMigrated($userId, (int) $entry['legacy_user_id']);
            }

            if ($kind === 'favorites' && $result['torrent_id'] !== null
                && !$this->favorites->isFavorite($userId, $result['torrent_id'])) {
                $this->favorites->toggle($userId, $result['torrent_id']);
            }
        }

        return $result;
    }
}
