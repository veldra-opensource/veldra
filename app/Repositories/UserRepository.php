<?php

declare(strict_types=1);

namespace AtlasTorrent\Repositories;

use AtlasTorrent\Core\Database\Repository;
use AtlasTorrent\Models\User;
use SensitiveParameter;

/**
 * Accès aux comptes utilisateurs.
 *
 * Les colonnes de secrets (`password_hash`, `secret_code_hash`, `passkey`) ne
 * sont jamais exposées via le modèle User : elles ne sortent d'ici que par les
 * méthodes explicitement destinées à l'authentification.
 */
final class UserRepository extends Repository
{
    protected string $table = 'users';

    /**
     * Colonnes sûres à charger pour l'affichage.
     *
     * Énumérées plutôt qu'un `SELECT *` : ajouter une colonne sensible à la
     * table ne doit pas la faire fuiter automatiquement dans les vues.
     */
    public const PUBLIC_COLUMNS = '`id`, `username`, `primary_role_id`, `uploaded`, `credited_upload`,
        `downloaded`, `seedtime_seconds`, `bonus_points`, `invites`, `experience`, `level`, `reputation`,
        `restriction_level`, `is_preview`, `avatar_path`, `banner_path`, `signature`, `theme`, `created_at`';

    public function findById(int $id): ?User
    {
        $row = $this->connection->selectOne(
            'SELECT ' . self::PUBLIC_COLUMNS . ' FROM `users` WHERE `id` = :id LIMIT 1',
            ['id' => $id],
        );

        return $row === null ? null : User::fromRow($row);
    }

    public function lockActiveAccount(int $id): ?User
    {
        $row = $this->connection->selectOne(
            'SELECT ' . self::PUBLIC_COLUMNS . ' FROM `users`
             WHERE `id` = :id AND `deleted_at` IS NULL FOR UPDATE',
            ['id' => $id],
        );

        return $row === null ? null : User::fromRow($row);
    }

    public function applyPromotion(int $userId, int $currentRoleId, int $newRoleId): bool
    {
        return $this->connection->execute(
            'UPDATE `users` SET `primary_role_id` = :new_role
             WHERE `id` = :id AND `primary_role_id` = :current_role
               AND `restriction_level` = 0 AND `deleted_at` IS NULL AND `is_preview` = 0',
            ['id' => $userId, 'current_role' => $currentRoleId, 'new_role' => $newRoleId],
        ) === 1;
    }

    public function findByUsername(string $username): ?User
    {
        $row = $this->connection->selectOne(
            'SELECT ' . self::PUBLIC_COLUMNS . '
             FROM `users` WHERE `username_canonical` = :u AND `deleted_at` IS NULL LIMIT 1',
            ['u' => self::canonicalize($username)],
        );

        return $row === null ? null : User::fromRow($row);
    }

    /**
     * Recherche de membres par pseudo.
     *
     * Seules les colonnes publiques sont remontées : une recherche ne doit
     * jamais exposer de secret, même par mégarde.
     *
     * @return array<int, array<string, mixed>>
     */
    public function search(string $pattern, int $limit): array
    {
        $like = '%' . addcslashes($pattern, '\\%_') . '%';

        return $this->connection->select(
            'SELECT `id`, `username`, `avatar_path`, `level`, `reputation`, `created_at`
             FROM `users`
             WHERE `username` LIKE :q AND `deleted_at` IS NULL
             ORDER BY `reputation` DESC, `username` ASC
             LIMIT ' . max(1, $limit),
            ['q' => $like],
        );
    }

    /**
     * Recherche paginée, pour la gestion des membres.
     *
     * @return array<int, array<string, mixed>>
     */
    public function searchPaged(string $pattern, int $limit, int $offset): array
    {
        $like = '%' . addcslashes($pattern, '\\%_') . '%';

        return $this->connection->select(
            'SELECT u.`id`, u.`username`, u.`primary_role_id`, u.`restriction_level`,
                    u.`level`, u.`reputation`, u.`created_at`, r.`display_name` AS `role_name`
             FROM `users` u
             LEFT JOIN `roles` r ON r.`id` = u.`primary_role_id`
             WHERE u.`username` LIKE :q AND u.`deleted_at` IS NULL
             ORDER BY u.`reputation` DESC, u.`username` ASC
             LIMIT ' . max(1, $limit) . ' OFFSET ' . max(0, $offset),
            ['q' => $like],
        );
    }

    public function countSearch(string $pattern): int
    {
        $like = '%' . addcslashes($pattern, '\\%_') . '%';

        return (int) $this->connection->scalar(
            'SELECT COUNT(*) FROM `users` WHERE `username` LIKE :q AND `deleted_at` IS NULL',
            ['q' => $like],
        );
    }

    /**
     * Comptes jamais actifs, paginés.
     *
     * Le site ne journalise ni dernière visite ni historique (Zero Log) : la
     * seule trace fiable d'une activité réelle est le partage. Un compte avec
     * zéro octet dans les deux sens et zéro seconde de seed n'a jamais fait
     * tourner un client : c'est cette définition que l'administration utilise
     * pour repérer les comptes dormants.
     *
     * @return array<int, array<string, mixed>>
     */
    public function neverActivePaged(int $limit, int $offset): array
    {
        return $this->connection->select(
            'SELECT u.`id`, u.`username`, u.`primary_role_id`, u.`restriction_level`,
                    u.`level`, u.`reputation`, u.`created_at`, r.`display_name` AS `role_name`
             FROM `users` u
             LEFT JOIN `roles` r ON r.`id` = u.`primary_role_id`
             WHERE u.`deleted_at` IS NULL
               AND u.`uploaded` = 0 AND u.`downloaded` = 0 AND u.`seedtime_seconds` = 0
             ORDER BY u.`created_at` ASC
             LIMIT ' . max(1, $limit) . ' OFFSET ' . max(0, $offset),
        );
    }

    public function countNeverActive(): int
    {
        return (int) $this->connection->scalar(
            'SELECT COUNT(*)
             FROM `users`
             WHERE `deleted_at` IS NULL
               AND `uploaded` = 0 AND `downloaded` = 0 AND `seedtime_seconds` = 0'
        );
    }

    public function changeUsername(int $userId, string $oldUsername, string $username): bool
    {
        $canonical = self::canonicalize($username);
        $changed = $this->connection->execute(
            'UPDATE IGNORE `users` SET `username` = :username, `username_canonical` = :canonical WHERE `id` = :id',
            ['username' => $username, 'canonical' => $canonical, 'id' => $userId],
        );
        if ($changed !== 1) {
            return false;
        }

        // Une correction de casse ne libère aucun identifiant de connexion.
        if ($this->findByUsername($oldUsername) !== null) {
            return true;
        }

        if (!$this->usernameCanBeClaimed($canonical)) {
            return false;
        }
        $this->reserveUsername(self::canonicalize($oldUsername));

        return true;
    }

    public function usernameExists(string $username): bool
    {
        $canonical = self::canonicalize($username);

        return (int) $this->connection->scalar(
            'SELECT COUNT(*) FROM `users` WHERE `username_canonical` = :u',
            ['u' => $canonical],
        ) > 0 || $this->connection->selectOne(
            'SELECT 1 FROM `reserved_former_usernames` WHERE `username_canonical` = :canonical',
            ['canonical' => $canonical],
        ) !== null;
    }

    private function reserveUsername(string $canonical): bool
    {
        return $this->connection->execute(
            'INSERT IGNORE INTO `reserved_former_usernames` (`username_canonical`) VALUES (:canonical)',
            ['canonical' => $canonical],
        ) === 1;
    }

    private function usernameCanBeClaimed(string $canonical): bool
    {
        if (!$this->reserveUsername($canonical)) {
            return false;
        }

        $this->connection->execute(
            'DELETE FROM `reserved_former_usernames` WHERE `username_canonical` = :canonical',
            ['canonical' => $canonical],
        );

        return true;
    }

    /**
     * Pseudos réservés au site lui-même.
     *
     * Le compte qui publie les imports porte le nom du site : laisser un
     * membre s'en approcher permettrait de faire passer ses propres
     * publications pour officielles. La comparaison se fait sur la forme
     * canonique, et les variantes accolées d'un suffixe court sont écartées
     * elles aussi — « Veldras » ou « Veldra_ » trompent tout autant.
     */
    public static function isReserved(string $username): bool
    {
        $canonique = self::canonicalize($username);

        if ($canonique === '') {
            return false;
        }

        foreach (['compte-supprime', 'veldra', 'atlastorrent', 'admin', 'administrateur', 'staff', 'moderateur', 'systeme', 'test'] as $reserve) {
            if ($canonique === $reserve) {
                return true;
            }

            // Un suffixe de trois caractères au plus reste lisible comme le
            // nom réservé ; au-delà, le pseudo devient un mot différent.
            if (str_starts_with($canonique, $reserve) && mb_strlen($canonique) - mb_strlen($reserve) <= 3) {
                return true;
            }
        }

        return false;
    }

    /**
     * Crée un compte. Les secrets arrivent déjà hachés.
     */
    public function create(
        string $username,
        #[SensitiveParameter] string $passwordHash,
        #[SensitiveParameter] string $secretCodeHash,
        #[SensitiveParameter] string $passkey,
        int $primaryRoleId,
        int $creditedUpload = 0,
        ?string $createdAt = null,
    ): int {
        $attributes = [
            'username' => $username,
            'username_canonical' => self::canonicalize($username),
            'password_hash' => $passwordHash,
            'secret_code_hash' => $secretCodeHash,
            'passkey' => $passkey,
            'primary_role_id' => $primaryRoleId,
            'credited_upload' => $creditedUpload,
        ];

        if ($createdAt !== null) {
            $attributes['created_at'] = $createdAt;
        }

        return $this->connection->transaction(function () use ($attributes): int {
            $id = $this->insert($attributes);

            // L'index des comptes sérialise la prise du pseudo avec un renommage
            // concurrent. L'index des réservations empêche ensuite sa reprise.
            if (!$this->usernameCanBeClaimed($attributes['username_canonical'])) {
                throw new \AtlasTorrent\Core\Exceptions\ForbiddenException('Ce pseudo est indisponible.');
            }

            return $id;
        });
    }

    /**
     * Réputation d'un compte, ajustée par les réactions du forum.
     */
    /**
     * Réaligne le score affiché sur le registre des mouvements.
     *
     * Remplace l'ancien incrément : un compteur qu'on ne fait que déplacer finit
     * par diverger de ce qui le justifie, sans moyen de le vérifier.
     */
    public function setReputation(int $userId, int $total): void
    {
        $this->connection->execute(
            'UPDATE `users` SET `reputation` = :total WHERE `id` = :id',
            ['total' => $total, 'id' => $userId],
        );
    }

    /**
     * Solde de points bonus, réaligné sur le registre des mouvements.
     */
    public function setBonusPoints(int $userId, float $total): void
    {
        $this->connection->execute(
            'UPDATE `users` SET `bonus_points` = :total WHERE `id` = :id',
            ['total' => $total, 'id' => $userId],
        );
    }

    /**
     * Progression : l'expérience cumulée et le niveau qui en découle.
     */
    public function setProgress(int $userId, int $experience, int $level): void
    {
        $this->connection->execute(
            'UPDATE `users` SET `experience` = :experience, `level` = :level WHERE `id` = :id',
            ['experience' => $experience, 'level' => $level, 'id' => $userId],
        );
    }

    /**
     * Ajoute un upload crédité (acheté avec les points bonus) au compteur
     * séparé : il survit aux synchronisations qui écrasent l'upload réel.
     */
    public function creditUpload(int $userId, int $bytes): void
    {
        $this->connection->execute(
            'UPDATE `users` SET `credited_upload` = `credited_upload` + :bytes WHERE `id` = :id',
            ['bytes' => $bytes, 'id' => $userId],
        );
    }

    /**
     * Pseudos (forme canonique) qui correspondent à des comptes existants.
     *
     * @param array<int, string> $names
     * @return array<int, string>
     */
    public function existingUsernames(array $names): array
    {
        $names = array_values(array_filter(array_map(
            static fn (string $name): string => self::canonicalize($name),
            $names,
        )));

        if ($names === []) {
            return [];
        }

        $placeholders = [];
        $bindings = [];

        foreach ($names as $index => $name) {
            $placeholders[] = ':n' . $index;
            $bindings['n' . $index] = $name;
        }

        $rows = $this->connection->select(
            'SELECT `username_canonical` FROM `users`
             WHERE `username_canonical` IN (' . implode(', ', $placeholders) . ')',
            $bindings,
        );

        return array_map(
            static fn (array $row): string => (string) $row['username_canonical'],
            $rows,
        );
    }

    /**
     * Forme canonique du pseudo, porteuse de l'unicité.
     *
     * « Atlas » et « atlas » désignent le même compte : sans cela, deux comptes
     * visuellement identiques pourraient coexister et servir l'usurpation.
     */
    public static function canonicalize(string $username): string
    {
        return mb_strtolower(trim($username), 'UTF-8');
    }

    /**
     * Tous les identifiants de comptes, pour la synchronisation périodique
     * des compteurs tracker (upload, download, temps de seed).
     *
     * @return list<int>
     */
    public function allIds(): array
    {
        $rows = $this->connection->select('SELECT `id` FROM `users` ORDER BY `id`');

        return array_map(static fn (array $row): int => (int) $row['id'], $rows);
    }

    /**
     * Fixe le crédit d'invitations d'un membre.
     */
    /**
     * Prolonge le freeleech personnel d'un membre.
     *
     * Prolonge plutôt qu'écrase : acheter 24 h alors qu'il en reste 10 doit
     * donner 34 h, pas 24. Le calcul se fait en base pour rester atomique face
     * à deux achats simultanés.
     *
     * @return string La nouvelle date de fin.
     */
    public function extendFreeleech(int $userId, int $seconds): string
    {
        $this->connection->execute(
            'UPDATE `users`
             SET `freeleech_until` = DATE_ADD(
                 GREATEST(COALESCE(`freeleech_until`, NOW()), NOW()),
                 INTERVAL :seconds SECOND
             )
             WHERE `id` = :id',
            ['seconds' => max(0, $seconds), 'id' => $userId],
        );

        return (string) $this->connection->scalar(
            'SELECT `freeleech_until` FROM `users` WHERE `id` = :id',
            ['id' => $userId],
        );
    }

    /**
     * Fin du freeleech personnel, ou null s'il n'y en a pas en cours.
     */
    public function freeleechUntil(int $userId): ?string
    {
        $valeur = $this->connection->scalar(
            'SELECT `freeleech_until` FROM `users`
             WHERE `id` = :id AND `freeleech_until` > NOW()',
            ['id' => $userId],
        );

        return $valeur === null ? null : (string) $valeur;
    }

    /**
     * Extended HR immunity by the given number of seconds.
     * If already immune, extends from the current expiration.
     *
     * @return string The new expiration date.
     */
    public function extendHrImmunity(int $userId, int $seconds): string
    {
        $this->connection->execute(
            'UPDATE `users`
             SET `hr_immunity_until` = DATE_ADD(
                 GREATEST(COALESCE(`hr_immunity_until`, NOW()), NOW()),
                 INTERVAL :seconds SECOND
             )
             WHERE `id` = :id',
            ['seconds' => max(0, $seconds), 'id' => $userId],
        );

        return (string) $this->connection->scalar(
            'SELECT `hr_immunity_until` FROM `users` WHERE `id` = :id',
            ['id' => $userId],
        );
    }

    /**
     * End of H&R immunity, or null if none active.
     */
    public function hrImmunityUntil(int $userId): ?string
    {
        $valeur = $this->connection->scalar(
            'SELECT `hr_immunity_until` FROM `users`
             WHERE `id` = :id AND `hr_immunity_until` > NOW()',
            ['id' => $userId],
        );

        return $valeur === null ? null : (string) $valeur;
    }

    public function setInvites(int $userId, int $invites): void
    {
        $this->connection->execute(
            'UPDATE `users` SET `invites` = :invites WHERE `id` = :id',
            ['invites' => max(0, $invites), 'id' => $userId],
        );
    }

    public function debitInvite(int $userId): bool
    {
        return $this->connection->execute(
            'UPDATE `users` SET `invites` = `invites` - 1 WHERE `id` = :id AND `invites` > 0 AND `deleted_at` IS NULL',
            ['id' => $userId],
        ) > 0;
    }

    public function creditInvites(int $userId, int $count): void
    {
        $this->connection->execute(
            'UPDATE `users` SET `invites` = `invites` + :count WHERE `id` = :id AND `deleted_at` IS NULL',
            ['id' => $userId, 'count' => $count],
        );
    }

    /**
     * Identifiants des membres portant ce rôle principal.
     *
     * Les comptes supprimés en sont exclus : le compte anonyme qui recueille
     * les torrents n'a pas à recevoir de points.
     *
     * @return list<int>
     */
    public function idsByRole(int $roleId): array
    {
        $rows = $this->connection->select(
            'SELECT `id` FROM `users`
             WHERE `primary_role_id` = :role AND `deleted_at` IS NULL
             ORDER BY `id`',
            ['role' => $roleId],
        );

        return array_map(static fn (array $row): int => (int) $row['id'], $rows);
    }

    /**
     * Membres dont le ratio est inférieur au seuil et qui ont téléchargé.
     *
     * @return array<int, array{id: int, username: string, ratio: float}>
     */
    public function belowRatio(float $threshold): array
    {
        $rows = $this->connection->select(
            'SELECT `id`, `username`,
                    (CAST(`uploaded` + `credited_upload` AS SIGNED) - CAST(`downloaded` AS SIGNED)) / :unit AS `ratio`
             FROM `users`
             WHERE `deleted_at` IS NULL
               AND `restriction_level` = 0
               AND `downloaded` > 0
               AND (CAST(`uploaded` + `credited_upload` AS SIGNED) - CAST(`downloaded` AS SIGNED)) / :unit2 < :threshold'
            ,
            ['threshold' => $threshold, 'unit' => User::RATIO_UNIT_BYTES, 'unit2' => User::RATIO_UNIT_BYTES],
        );

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'username' => (string) $row['username'],
            'ratio' => (float) $row['ratio'],
        ], $rows);
    }

    /**
     * Persiste les compteurs cumulés remontés du tracker. Une copie locale,
     * jamais la source de vérité (TRACKER_ENGINE.md) — le tracker reste
     * l'unique origine de ces valeurs.
     */
    public function updateTrackerStats(int $userId, int $uploaded, int $downloaded, int $seedtimeSeconds): void
    {
        $this->connection->execute(
            'UPDATE `users`
             SET `uploaded` = :uploaded, `downloaded` = :downloaded, `seedtime_seconds` = :seedtime
             WHERE `id` = :id',
            [
                'uploaded' => $uploaded,
                'downloaded' => $downloaded,
                'seedtime' => $seedtimeSeconds,
                'id' => $userId,
            ],
        );
    }

    /**
     * Comptes restreints et leur niveau.
     *
     * @return array<int, int> id → restriction_level
     */
    public function restrictedLevels(): array
    {
        $niveaux = [];

        foreach ($this->connection->select(
            'SELECT `id`, `restriction_level` FROM `users`
             WHERE `restriction_level` > 0 AND `deleted_at` IS NULL'
        ) as $row) {
            $niveaux[(int) $row['id']] = (int) $row['restriction_level'];
        }

        return $niveaux;
    }

    public function setRestrictionLevel(int $userId, int $level): void
    {
        $this->connection->execute(
            'UPDATE `users` SET `restriction_level` = :level WHERE `id` = :id',
            ['level' => max(0, $level), 'id' => $userId],
        );
    }

    /**
     * Pose une restriction sans jamais la baisser.
     *
     * Sanction automatique (Hit & Run, ANTI_ABUSE.md) : une restriction déjà
     * posée par la modération ne doit pas être écrasée par une sanction
     * moindre. GREATEST garde le niveau le plus fort.
     */
    public function raiseRestriction(int $userId, int $level): void
    {
        $this->connection->execute(
            'UPDATE `users`
             SET `restriction_level` = GREATEST(`restriction_level`, :level)
             WHERE `id` = :id',
            ['level' => max(0, $level), 'id' => $userId],
        );
    }
}
