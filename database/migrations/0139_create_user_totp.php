<?php

declare(strict_types=1);

use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Database\Migration;

return new class implements Migration {
    public function description(): string { return 'Double authentification TOTP (secret chiffré, un par compte)'; }

    public function up(Connection $connection): void
    {
        // `secret_enc` : secret TOTP chiffré en AES-256-GCM (EncryptionService),
        // jamais en clair. `last_step` : dernier pas de 30 secondes accepté,
        // pour qu'un même code ne serve pas deux fois (rejeu).
        $connection->execute(
            'CREATE TABLE IF NOT EXISTS user_totp (
                user_id INT UNSIGNED NOT NULL PRIMARY KEY,
                secret_enc VARCHAR(255) NOT NULL,
                confirmed_at DATETIME NULL,
                last_step BIGINT UNSIGNED NOT NULL DEFAULT 0,
                FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB'
        );
    }

    public function down(Connection $connection): void
    {
        $connection->execute('DROP TABLE IF EXISTS user_totp');
    }
};
