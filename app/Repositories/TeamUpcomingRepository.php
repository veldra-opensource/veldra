<?php

declare(strict_types=1);

namespace AtlasTorrent\Repositories;

use AtlasTorrent\Core\Database\Repository;

/**
 * Sorties annoncées par une team.
 *
 * Une annonce est une promesse datée : elle n'a de valeur qu'avant sa sortie.
 * La lecture écarte donc d'elle-même celles qui ont dépassé leur délai, sans
 * rien effacer — la team garde la main sur ce qu'elle retire.
 */
final class TeamUpcomingRepository extends Repository
{
    protected string $table = 'team_upcoming';

    /** Au-delà, une annonce sans date n'est plus montrée. */
    private const SHELF_LIFE_DAYS = 60;

    /** Jours de grâce après la date annoncée : une sortie peut glisser un peu. */
    private const GRACE_DAYS = 14;

    /**
     * Annonces encore valables, la plus proche en premier.
     *
     * @return array<int, array<string, mixed>>
     */
    public function forTeam(int $teamId): array
    {
        return $this->connection->select(
            'SELECT a.`id`, a.`title`, a.`note`, a.`planned_for`, a.`created_at`,
                    u.`username` AS `author_name`
             FROM `team_upcoming` a
             LEFT JOIN `users` u ON u.`id` = a.`created_by`
             WHERE a.`team_id` = :team_id
               AND (
                    (a.`planned_for` IS NOT NULL AND a.`planned_for` >= DATE_SUB(CURDATE(), INTERVAL :grace DAY))
                 OR (a.`planned_for` IS NULL AND a.`created_at` >= DATE_SUB(NOW(), INTERVAL :shelf DAY))
               )
             ORDER BY a.`planned_for` IS NULL, a.`planned_for` ASC, a.`created_at` ASC',
            ['team_id' => $teamId, 'grace' => self::GRACE_DAYS, 'shelf' => self::SHELF_LIFE_DAYS],
        );
    }

    public function add(int $teamId, string $title, ?string $note, ?string $plannedFor, int $authorId): void
    {
        $this->connection->execute(
            'INSERT INTO `team_upcoming` (`team_id`, `title`, `note`, `planned_for`, `created_by`)
             VALUES (:team_id, :title, :note, :planned_for, :created_by)',
            [
                'team_id' => $teamId,
                'title' => $title,
                'note' => $note,
                'planned_for' => $plannedFor,
                'created_by' => $authorId,
            ],
        );
    }

    /** Retire une annonce de sa team ; une annonce d'une autre team n'est pas touchée. */
    public function remove(int $teamId, int $id): bool
    {
        return $this->connection->execute(
            'DELETE FROM `team_upcoming` WHERE `id` = :id AND `team_id` = :team_id',
            ['id' => $id, 'team_id' => $teamId],
        ) > 0;
    }

    public function countForTeam(int $teamId): int
    {
        return (int) $this->connection->scalar(
            'SELECT COUNT(*) FROM `team_upcoming` WHERE `team_id` = :team_id',
            ['team_id' => $teamId],
        );
    }
}
