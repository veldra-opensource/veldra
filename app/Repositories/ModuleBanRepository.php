<?php

declare(strict_types=1);

namespace AtlasTorrent\Repositories;

use AtlasTorrent\Core\Database\Repository;

/**
 * Interdictions par module.
 *
 * Suspension ciblée d'une activité (forum, jeux, messagerie, envoi de torrents) décidée par le
 * staff, indépendante du `restriction_level` global. Chaque interdiction porte
 * un motif et un auteur ; réinterdire réécrit la ligne au lieu de l'empiler.
 */
final class ModuleBanRepository extends Repository
{
    protected string $table = 'module_bans';

    /** Module : publication sur le forum (sujets et réponses). */
    public const MODULE_FORUM = 'forum';

    /** Module : mini-jeux en points bonus. */
    public const MODULE_GAMES = 'games';

    /** Module : envoi de messages privés. */
    public const MODULE_MESSAGES = 'messages';

    /** Module : envoi de nouveaux torrents (modifier les siens reste possible). */
    public const MODULE_UPLOADS = 'uploads';

    /** Libellés d'affichage des modules. */
    public const MODULE_LABELS = [
        self::MODULE_FORUM => 'Forum',
        self::MODULE_GAMES => 'Jeux',
        self::MODULE_MESSAGES => 'Messages privés',
        self::MODULE_UPLOADS => 'Envoi de torrents',
    ];

    /** Modules valides, pour la validation côté staff. */
    public const MODULES = [
        self::MODULE_FORUM,
        self::MODULE_GAMES,
        self::MODULE_MESSAGES,
        self::MODULE_UPLOADS,
    ];

    /**
     * Un membre est-il interdit sur ce module ?
     */
    public function banned(int $userId, string $module): bool
    {
        return $this->connection->selectOne(
            'SELECT `id` FROM `module_bans`
             WHERE `user_id` = :user_id AND `module` = :module
             LIMIT 1',
            ['user_id' => $userId, 'module' => $module],
        ) !== null;
    }

    /**
     * Interdictions d'un membre, avec l'auteur pour l'affichage.
     *
     * @return array<int, array<string, mixed>>
     */
    public function forUser(int $userId): array
    {
        return $this->connection->select(
            'SELECT mb.`module`, mb.`reason`, mb.`created_at`,
                    staff.`username` AS `staff_name`
             FROM `module_bans` mb
             LEFT JOIN `users` staff ON staff.`id` = mb.`created_by`
             WHERE mb.`user_id` = :user_id
             ORDER BY mb.`module` ASC',
            ['user_id' => $userId],
        );
    }

    /**
     * Interdit un module ; réinterdire met à jour le motif et l'auteur.
     */
    public function set(int $userId, string $module, ?string $reason, int $createdBy): void
    {
        $this->connection->execute(
            'INSERT INTO `module_bans` (`user_id`, `module`, `reason`, `created_by`)
             VALUES (:user_id, :module, :reason, :created_by)
             ON DUPLICATE KEY UPDATE
                `reason` = VALUES(`reason`),
                `created_by` = VALUES(`created_by`),
                `created_at` = CURRENT_TIMESTAMP',
            [
                'user_id' => $userId,
                'module' => $module,
                'reason' => $reason,
                'created_by' => $createdBy,
            ],
        );
    }

    /**
     * Lève l'interdiction d'un module.
     */
    public function remove(int $userId, string $module): void
    {
        $this->connection->execute(
            'DELETE FROM `module_bans` WHERE `user_id` = :user_id AND `module` = :module',
            ['user_id' => $userId, 'module' => $module],
        );
    }
}
