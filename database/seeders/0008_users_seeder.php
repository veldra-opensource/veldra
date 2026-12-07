<?php

declare(strict_types=1);

use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Env;

/**
 * Creates a demo user for development.
 *
 * Idempotent : si le compte existe déjà (username_canonical unique), il est
 * laissé tel quel — le mot de passe n'est pas réécrit pour ne pas invalider
 * un mot de passe personnalisé posé ensuite en base.
 *
 * Jamais créé en production : son mot de passe est public dans le dépôt et
 * le compte peut uploader, contrairement au compte de prévisualisation.
 */
return static function (Connection $db): int {
    if (Env::get('APP_ENV', 'production') === 'production') {
        return 0;
    }

    // Demo user credentials:
    // Username: Demo
    // Password: veldra2025
    // (code secret retiré : colonne inutilisée)
    // All passwords use Argon2id

    $exists = $db->scalar('SELECT `id` FROM `users` WHERE `username_canonical` = ?', ['demo']);

    if ($exists !== null) {
        return 0;
    }

    $passwordHash = password_hash('veldra2025', PASSWORD_ARGON2ID);
    $secretCodeHash = password_hash((string) 12345678, PASSWORD_ARGON2ID);
    $passkey = bin2hex(random_bytes(32));

    $db->execute(
        'INSERT INTO users (username, username_canonical, password_hash, secret_code_hash, passkey, primary_role_id, created_at) VALUES (?, ?, ?, ?, ?, ?, NOW())',
        ['Demo', 'demo', $passwordHash, $secretCodeHash, $passkey, 1],
    );

    $userId = (int) $db->lastInsertId();

    // Add torrent.upload permission (id=3) directly to ensure demo user can upload
    $db->execute(
        'INSERT INTO user_permissions (user_id, permission_id) VALUES (?, ?)',
        [$userId, 3],
    );

    return 1;
};
