<?php

declare(strict_types=1);

use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Database\Migration;

/**
 * Prime en points sur une demande de contenu.
 *
 * Les points sont retirés du demandeur dès la pose de la prime (séquestre,
 * tracé dans `bonus_events`) puis versés à l'uploader du torrent qui remplit
 * la demande, ou rendus si la demande est retirée.
 */
return new class implements Migration {
    public function description(): string
    {
        return 'Prime en points des demandes de contenu';
    }

    public function up(Connection $connection): void
    {
        $connection->execute(
            'ALTER TABLE `content_requests`
             ADD COLUMN `bounty` INT UNSIGNED NOT NULL DEFAULT 0 AFTER `anonymous`',
        );
    }

    public function down(Connection $connection): void
    {
        $connection->execute('ALTER TABLE `content_requests` DROP COLUMN `bounty`');
    }
};
