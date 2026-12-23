<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Migration;

use AtlasTorrent\Repositories\Migration\DeferredMigrationBatchRepository;
use AtlasTorrent\Repositories\UserRepository;

/**
 * Délégation du suivi de la reprise des fiches d'un membre.
 *
 * Un membre dont la reprise différée bloque peut être aidé par un autre
 * compte, désigné par l'administration. L'aidant voit l'avancement du lot et
 * peut remettre les échecs en file ; il ne publie rien à la place du membre.
 */
final class MigrationHelperService
{
    public const GRANTED = 'granted';

    public const REVOKED = 'revoked';

    public const INVALID = 'invalid';

    /** Fiches détaillées sur la page de suivi : au-delà, seul le total est donné. */
    public const SHEET_LIMIT = 50;

    public const SHEET_READY = 'ready';

    public const SHEET_TODO = 'todo';

    public const SHEET_FILE = 'file';

    public const SHEET_EXISTS = 'exists';

    public function __construct(
        private readonly DeferredMigrationBatchRepository $batches,
        private readonly UserRepository $users,
        private readonly MigrationSheetPreview $sheets,
    ) {
    }

    /**
     * Accorde ou retire l'accès d'un aidant au suivi d'un membre.
     *
     * @param string $action `grant` ou `revoke`
     */
    public function change(int $memberId, string $helperName, string $action): string
    {
        $helper = $this->users->findByUsername(trim($helperName));

        if ($helper === null || (int) $helper->id === $memberId || $this->users->findById($memberId) === null) {
            return self::INVALID;
        }

        if ($action === 'revoke') {
            $this->batches->revokeHelp($memberId, (int) $helper->id);

            return self::REVOKED;
        }

        if ($action === 'grant') {
            $this->batches->grantHelp($memberId, (int) $helper->id);

            return self::GRANTED;
        }

        return self::INVALID;
    }

    /** L'aidant a-t-il été désigné pour ce membre ? */
    public function canHelp(int $memberId, int $viewerId): bool
    {
        return $this->batches->canHelp($memberId, $viewerId);
    }

    /**
     * Avancement du lot d'un membre.
     *
     * @return array{total: int, remaining: int, failed: int}
     */
    public function progress(int $memberId): array
    {
        $batch = $this->batches->find($memberId);

        return [
            'total' => (int) ($batch['total'] ?? 0),
            'remaining' => count($batch['queue'] ?? []),
            'failed' => count($batch['failed'] ?? []),
        ];
    }

    /**
     * Fiches du membre encore dans le registre, avant le lancement d'un lot.
     *
     * Elles sont détaillées par pages de SHEET_LIMIT (chacune ouvre son fichier
     * .torrent). Avec $onlyTodo, seules les fiches qui demandent une saisie ou
     * une vérification sont gardées : il faut alors relire tout le registre,
     * par tranches, sans garder en mémoire autre chose que titre et état.
     *
     * @return array{items: array<int, array{title: string, state: string, missing: array<int, string>, details: array<int, array{group: string, values: string}>, notes: array<int, string>}>, total: int, matching: int, page: int, pages: int}
     */
    public function pendingSheets(int $memberId, int $page = 1, bool $onlyTodo = false): array
    {
        $total = $this->sheets->countPending($memberId);

        if (!$onlyTodo) {
            $pages = max(1, (int) ceil($total / self::SHEET_LIMIT));
            $page = max(1, min($pages, $page));
            $items = $this->describe($this->sheets->forUser($memberId, [], self::SHEET_LIMIT, ($page - 1) * self::SHEET_LIMIT));

            return ['items' => $items, 'total' => $total, 'matching' => $total, 'page' => $page, 'pages' => $pages];
        }

        $todo = [];
        for ($offset = 0; $offset < $total; $offset += self::SHEET_LIMIT) {
            foreach ($this->describe($this->sheets->forUser($memberId, [], self::SHEET_LIMIT, $offset)) as $item) {
                if ($item['state'] !== self::SHEET_READY) {
                    $todo[] = $item;
                }
            }
        }

        $matching = count($todo);
        $pages = max(1, (int) ceil($matching / self::SHEET_LIMIT));
        $page = max(1, min($pages, $page));

        return [
            'items' => array_slice($todo, ($page - 1) * self::SHEET_LIMIT, self::SHEET_LIMIT),
            'total' => $total,
            'matching' => $matching,
            'page' => $page,
            'pages' => $pages,
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $sheets
     * @return array<int, array{title: string, state: string, missing: array<int, string>, details: array<int, array{group: string, values: string}>, notes: array<int, string>}>
     */
    private function describe(array $sheets): array
    {
        $items = [];

        foreach ($sheets as $sheet) {
            $proposal = $sheet['proposal'];
            $missing = array_map('strval', $sheet['missing']);

            $state = match (true) {
                !empty($proposal['file_issue']) => self::SHEET_FILE,
                !empty($proposal['already_exists']) => self::SHEET_EXISTS,
                $missing === [] => self::SHEET_READY,
                default => self::SHEET_TODO,
            };

            $items[] = [
                'title' => trim((string) $proposal['title']),
                'state' => $state,
                'missing' => $missing,
                'details' => array_map(
                    static fn (array $group): array => [
                        'group' => $group['group'],
                        'values' => implode(', ', array_column($group['values'], 'name')),
                    ],
                    $this->sheets->describeAttributes($proposal),
                ),
                'notes' => array_map('strval', (array) ($proposal['notes'] ?? [])),
            ];
        }

        return $items;
    }
}
