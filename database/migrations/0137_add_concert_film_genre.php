<?php

declare(strict_types=1);

use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Database\Migration;

return new class implements Migration {
    public function description(): string
    {
        return 'Genre Concert dans la catégorie Films';
    }

    public function up(Connection $connection): void
    {
        $connection->execute(
            "INSERT INTO torrent_attribute_values (group_id, slug, name, position)
             SELECT g.id, 'concert', 'Concert', COALESCE(MAX(v.position), 0) + 10
             FROM torrent_attribute_groups g
             JOIN torrent_categories c ON c.id = g.category_id
             LEFT JOIN torrent_attribute_values v ON v.group_id = g.id
             WHERE c.slug = 'films' AND g.slug = 'genre'
             GROUP BY g.id
             HAVING SUM(CASE WHEN v.slug = 'concert' OR LOWER(v.name) = 'concert' THEN 1 ELSE 0 END) = 0",
        );
    }

    public function down(Connection $connection): void
    {
        // Conserver les éventuels torrents déjà classés dans ce genre.
    }
};
