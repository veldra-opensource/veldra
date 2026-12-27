<?php

declare(strict_types=1);

use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Database\Migration;

/**
 * Images du chat global : une image au plus par message, recompressée en WebP.
 *
 * Le fichier vit dans storage/uploads/chat. La suppression du message (ou la
 * purge de rétention) emporte la ligne ; le fichier est retiré du disque par
 * le service avant.
 */
return new class implements Migration {
    public function description(): string
    {
        return 'Images du chat global';
    }

    public function up(Connection $connection): void
    {
        $connection->execute(
            'CREATE TABLE `chat_attachments` (
                `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `message_id` INT UNSIGNED NOT NULL,
                `filename` VARCHAR(64) NOT NULL,
                `width` INT UNSIGNED NOT NULL DEFAULT 0,
                `height` INT UNSIGNED NOT NULL DEFAULT 0,
                `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                UNIQUE KEY `chat_attachments_message_uq` (`message_id`),
                UNIQUE KEY `chat_attachments_filename_uq` (`filename`),
                CONSTRAINT `fk_chat_attachments_message`
                    FOREIGN KEY (`message_id`) REFERENCES `chat_messages` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
    }

    public function down(Connection $connection): void
    {
        $connection->execute('DROP TABLE IF EXISTS `chat_attachments`');
    }
};
