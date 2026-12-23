<?php

declare(strict_types=1);

namespace AtlasTorrent\Repositories;

use AtlasTorrent\Core\Database\Repository;

/**
 * Journal des décisions du staff (FEATURES.md — Modération).
 *
 * Trace minimale : qui a agi, sur quoi, quand, et ce que la décision retient.
 * Le contenu complet des objets n'y est jamais copié (Zero Log).
 */
final class ModerationLogRepository extends Repository
{
    protected string $table = 'moderation_log';

    public function record(
        ?int $staffId,
        string $action,
        ?string $targetType,
        ?int $targetId,
        ?string $detail,
    ): int {
        $this->connection->execute(
            'INSERT INTO `moderation_log` (`staff_id`, `action`, `target_type`, `target_id`, `detail`)
             VALUES (:staff_id, :action, :target_type, :target_id, :detail)',
            [
                'staff_id' => $staffId,
                'action' => mb_substr($action, 0, 50),
                'target_type' => $targetType,
                'target_id' => $targetId,
                'detail' => $detail === null ? null : mb_substr($detail, 0, 255),
            ],
        );

        return $this->connection->lastInsertId();
    }

    /**
     * Dernières décisions, du plus récent au plus ancien.
     *
     * @return array<int, array<string, mixed>>
     */
    public function recent(int $limit): array
    {
        return $this->connection->select(
            'SELECT m.`id`, m.`action`, m.`target_type`, m.`target_id`, m.`detail`, m.`created_at`,
                    u.`username` AS `staff_name`
             FROM `moderation_log` m
             LEFT JOIN `users` u ON u.`id` = m.`staff_id`
             ORDER BY m.`created_at` DESC, m.`id` DESC
             LIMIT ' . max(1, $limit)
        );
    }

    /**
     * Historique paginé pour la page dédiée, filtrable.
     *
     * @return array<int, array<string, mixed>>
     */
    public function paginate(
        int $limit,
        int $offset,
        ?int $staffId = null,
        ?string $action = null,
        ?string $targetType = null,
        ?int $targetId = null,
    ): array {
        [$filtres, $bindings] = $this->where($staffId, $action, $targetType, $targetId);

        return $this->connection->select(
            'SELECT m.`id`, m.`action`, m.`target_type`, m.`target_id`, m.`detail`, m.`created_at`,
                    u.`username` AS `staff_name`
             FROM `moderation_log` m
             LEFT JOIN `users` u ON u.`id` = m.`staff_id`'
            . $filtres
            . ' ORDER BY m.`created_at` DESC, m.`id` DESC
             LIMIT ' . max(1, $limit) . ' OFFSET ' . max(0, $offset),
            $bindings,
        );
    }

    public function countAll(
        ?int $staffId = null,
        ?string $action = null,
        ?string $targetType = null,
        ?int $targetId = null,
    ): int {
        [$filtres, $bindings] = $this->where($staffId, $action, $targetType, $targetId);

        return (int) $this->connection->scalar(
            'SELECT COUNT(*) FROM `moderation_log` m' . $filtres,
            $bindings,
        );
    }

    /**
     * Membres du staff ayant au moins une décision au journal.
     *
     * @return array<int, array<string, mixed>>
     */
    public function distinctStaffs(): array
    {
        return $this->connection->select(
            'SELECT DISTINCT u.`id`, u.`username`
             FROM `moderation_log` m
             JOIN `users` u ON u.`id` = m.`staff_id`
             ORDER BY u.`username` ASC'
        );
    }

    /**
     * Actions distinctes enregistrées, pour le filtre.
     *
     * @return array<int, string>
     */
    public function distinctActions(): array
    {
        return array_map(
            static fn (array $row): string => (string) $row['action'],
            $this->connection->select('SELECT DISTINCT `action` FROM `moderation_log` ORDER BY `action` ASC'),
        );
    }

    /**
     * Activité agrégée par membre du staff sur une période donnée.
     *
     * @return array<int, array<string, mixed>>
     */
    public function staffActivity(int $days = 30): array
    {
        return $this->connection->select(
            'SELECT u.`id`, u.`username`,
                    COUNT(*) AS total,
                    SUM(CASE WHEN m.`action` LIKE \'torrent.%\' THEN 1 ELSE 0 END) AS torrents,
                    SUM(CASE WHEN m.`action` LIKE \'report.%\' THEN 1 ELSE 0 END) AS reports,
                    SUM(CASE WHEN m.`action` LIKE \'warning%\' OR m.`action` = \'restriction.set\' THEN 1 ELSE 0 END) AS sanctions,
                    SUM(CASE WHEN m.`action` LIKE \'role.%\' THEN 1 ELSE 0 END) AS roles,
                    SUM(CASE WHEN m.`action` LIKE \'ban.%\' THEN 1 ELSE 0 END) AS module_bans,
                    SUM(CASE WHEN m.`action` LIKE \'hr.%\' OR m.`action` = \'hit_and_run.waive\' THEN 1 ELSE 0 END) AS hr_actions,
                    MAX(m.`created_at`) AS last_action
             FROM `moderation_log` m
             JOIN `users` u ON u.`id` = m.`staff_id`
             WHERE m.`created_at` >= DATE_SUB(NOW(), INTERVAL :days DAY)
             GROUP BY u.`id`, u.`username`
             ORDER BY total DESC',
            ['days' => max(1, $days)],
        );
    }

    /**
     * Conditions de filtrage partagées par la pagination et le comptage.
     *
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function where(
        ?int $staffId,
        ?string $action,
        ?string $targetType,
        ?int $targetId,
    ): array {
        $conditions = [];
        $bindings = [];

        if ($staffId !== null) {
            $conditions[] = 'm.`staff_id` = :staff_id';
            $bindings['staff_id'] = $staffId;
        }

        if ($action !== null && $action !== '') {
            $conditions[] = 'm.`action` = :action';
            $bindings['action'] = $action;
        }

        if ($targetType !== null && $targetType !== '') {
            $conditions[] = 'm.`target_type` = :target_type';
            $bindings['target_type'] = $targetType;
        }

        if ($targetId !== null) {
            $conditions[] = 'm.`target_id` = :target_id';
            $bindings['target_id'] = $targetId;
        }

        return [
            $conditions === [] ? '' : ' WHERE ' . implode(' AND ', $conditions),
            $bindings,
        ];
    }

    /**
     * Corrections de titre déjà journalisées pour ces torrents, de la plus ancienne
     * à la plus récente. `detail` garde le titre d'avant la correction.
     *
     * @param list<int> $torrentIds
     * @param list<string> $actions
     * @return array<int, list<array{action: string, detail: string, created_at: string}>>
     */
    public function changesFor(array $torrentIds, array $actions): array
    {
        if ($torrentIds === [] || $actions === []) {
            return [];
        }

        $params = [];
        $targets = [];
        $names = [];

        foreach (array_values($torrentIds) as $index => $id) {
            $params['t' . $index] = $id;
            $targets[] = ':t' . $index;
        }

        foreach (array_values($actions) as $index => $action) {
            $params['a' . $index] = $action;
            $names[] = ':a' . $index;
        }

        $changes = [];

        foreach ($this->connection->select(
            'SELECT `target_id`, `action`, `detail`, `created_at` FROM `moderation_log`
             WHERE `target_type` = \'torrent\' AND `target_id` IN (' . implode(',', $targets) . ')
               AND `action` IN (' . implode(',', $names) . ')
             ORDER BY `id`',
            $params,
        ) as $row) {
            $changes[(int) $row['target_id']][] = [
                'action' => (string) $row['action'],
                'detail' => (string) ($row['detail'] ?? ''),
                'created_at' => (string) $row['created_at'],
            ];
        }

        return $changes;
    }
}
