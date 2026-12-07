<?php

declare(strict_types=1);

use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Database\Migration;

return new class implements Migration {
    public function description(): string { return 'Connexion au site par confirmation sur téléphone'; }

    public function up(Connection $connection): void
    {
        // Présence d'une ligne = connexion par téléphone activée par le membre.
        $connection->execute(
            'CREATE TABLE IF NOT EXISTS user_phone_login (
                user_id INT UNSIGNED PRIMARY KEY,
                enabled_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB'
        );

        // Demandes de connexion affichées par un navigateur (empreinte seule).
        $connection->execute(
            'CREATE TABLE IF NOT EXISTS web_login_requests (
                token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
                user_id INT UNSIGNED NULL,
                approved_at DATETIME NULL,
                used_at DATETIME NULL,
                expires_at DATETIME NOT NULL,
                INDEX idx_web_login_expiry (expires_at),
                FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB'
        );
    }

    public function down(Connection $connection): void
    {
        $connection->execute('DROP TABLE IF EXISTS web_login_requests');
        $connection->execute('DROP TABLE IF EXISTS user_phone_login');
    }
};
