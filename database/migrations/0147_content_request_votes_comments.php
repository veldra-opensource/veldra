<?php

declare(strict_types=1);

use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Database\Migration;

/**
 * Votes (« moi aussi ») et commentaires des demandes de contenu.
 *
 * `vote_count` est un compteur dénormalisé, tenu à jour dans la transaction du
 * vote : il sert à classer la liste sans compter à chaque affichage.
 */
return new class implements Migration {
    public function description(): string
    {
        return 'Votes et commentaires des demandes de contenu';
    }

    public function up(Connection $connection): void
    {
        $connection->execute(
            'ALTER TABLE `content_requests`
             ADD COLUMN `vote_count` INT UNSIGNED NOT NULL DEFAULT 0 AFTER `bounty`',
        );

        $connection->execute(
            'CREATE TABLE `content_request_votes` (
                `request_id` INT UNSIGNED NOT NULL,
                `user_id` INT UNSIGNED NOT NULL,
                `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`request_id`, `user_id`),
                KEY `idx_request_votes_user` (`user_id`),
                CONSTRAINT `fk_request_votes_request`
                    FOREIGN KEY (`request_id`) REFERENCES `content_requests` (`id`) ON DELETE CASCADE,
                CONSTRAINT `fk_request_votes_user`
                    FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        );

        $connection->execute(
            'CREATE TABLE `content_request_comments` (
                `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `request_id` INT UNSIGNED NOT NULL,
                `user_id` INT UNSIGNED NOT NULL,
                `content` TEXT NOT NULL,
                `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                KEY `idx_request_comments_request` (`request_id`, `created_at`),
                KEY `idx_request_comments_user` (`user_id`),
                CONSTRAINT `fk_request_comments_request`
                    FOREIGN KEY (`request_id`) REFERENCES `content_requests` (`id`) ON DELETE CASCADE,
                CONSTRAINT `fk_request_comments_user`
                    FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        );
    }

    public function down(Connection $connection): void
    {
        $connection->execute('DROP TABLE IF EXISTS `content_request_comments`');
        $connection->execute('DROP TABLE IF EXISTS `content_request_votes`');
        $connection->execute('ALTER TABLE `content_requests` DROP COLUMN `vote_count`');
    }
};
