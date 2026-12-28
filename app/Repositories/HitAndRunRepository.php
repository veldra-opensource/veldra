<?php

declare(strict_types=1);

namespace AtlasTorrent\Repositories;

use AtlasTorrent\Core\Database\Repository;

/**
 * Obligations Hit & Run (H&R).
 *
 * Une ligne par couple (user, torrent) : le membre doit seed un temps donné
 * avant l'échéance, faute de quoi le H&R expire et devient une dette visible
 * du staff (qui peut la lever). Les listes distinguent la situation du membre
 * (ses dettes) de celle du staff (l'ensemble du site).
 */
final class HitAndRunRepository extends Repository
{
    protected string $table = 'hit_and_runs';

    public const STATUS_PENDING = 'pending';
    public const STATUS_CLEARED = 'cleared';
    public const STATUS_EXPIRED = 'expired';
    public const STATUS_WAIVED = 'waived';
    public const STATUS_CANCELLED = 'cancelled';

    /**
     * Niveaux de sanction posés automatiquement à l'expiration (ANTI_ABUSE.md).
     *
     * Alignés sur WarningRepository::LEVELS pour les trois premiers paliers ;
     * le niveau 4 marque une restriction du compte (users.restriction_level).
     */
    public const SANCTION_NONE = 0;
    public const SANCTION_REMINDER = 1;
    public const SANCTION_WARNING = 2;
    public const SANCTION_SEVERE = 3;
    public const SANCTION_RESTRICTION = 4;

    public const SANCTION_LABELS = [
        self::SANCTION_NONE => 'Aucune',
        self::SANCTION_REMINDER => 'Rappel',
        self::SANCTION_WARNING => 'Avertissement',
        self::SANCTION_SEVERE => 'Avertissement sévère',
        self::SANCTION_RESTRICTION => 'Restriction',
    ];

    private const LIST_COLUMNS = <<<'SQL'
        hr.`id`, hr.`user_id`, hr.`torrent_id`, hr.`seedtime_required_seconds`,
        hr.`deadline_at`, hr.`grace_extended_at`, hr.`status`, hr.`sanction_level`, hr.`sanctioned_at`,
        hr.`created_at`, hr.`cleared_at`,
        t.`title` AS `torrent_title`, t.`size_bytes` AS `torrent_size`,
        c.`name` AS `category_name`, c.`slug` AS `category_slug`
        SQL;

    /**
     * Enregistre une obligation, sauf si elle existe déjà pour ce torrent.
     *
     * Une obligation déjà remplie (cleared) ou toujours en cours (pending)
     * n'est pas dupliquée : le re-téléchargement d'un torrent déjà suivi ne
     * doit pas empiler de dettes. En revanche une obligation expirée ou levée
     * est **réactivée** avec une nouvelle échéance : laisser le membre
     * re-télécharger sans rien lui demander serait la porte de sortie idéale —
     * l'expiration n'est pas une amnistie.
     *
     * @return bool true si l'obligation a été créée ou réactivée, false si une
     *              obligation existante reste en l'état (pending ou cleared).
     */
    public function createOrRenew(int $userId, int $torrentId, int $seedtimeRequired, string $deadlineAt): bool
    {
        if ($this->connection->execute(
            'INSERT IGNORE INTO `hit_and_runs`
                (`user_id`, `torrent_id`, `seedtime_required_seconds`, `deadline_at`)
             VALUES (:user_id, :torrent_id, :seedtime_required, :deadline_at)',
            [
                'user_id' => $userId,
                'torrent_id' => $torrentId,
                'seedtime_required' => $seedtimeRequired,
                'deadline_at' => $deadlineAt,
            ],
        ) > 0) {
            return true;
        }

        // L'obligation existe déjà. Elle n'a pas à renaître si elle est en
        // cours ou remplie ; elle renaît si elle est expirée ou levée.
        return $this->connection->execute(
            'UPDATE `hit_and_runs`
             SET `status` = :pending, `cleared_at` = NULL,
                 `seedtime_required_seconds` = :seedtime_required,
                 `deadline_at` = :deadline_at, `grace_extended_at` = NULL, `reminded_at` = NULL
             WHERE `user_id` = :user_id AND `torrent_id` = :torrent_id
               AND `status` IN (:expired, :waived)',
            [
                'pending' => self::STATUS_PENDING,
                'seedtime_required' => $seedtimeRequired,
                'deadline_at' => $deadlineAt,
                'user_id' => $userId,
                'torrent_id' => $torrentId,
                'expired' => self::STATUS_EXPIRED,
                'waived' => self::STATUS_WAIVED,
            ],
        ) > 0;
    }

    /**
     * Annule les obligations en cours d'un torrent.
     *
     * Appelé quand un torrent est retiré du catalogue : sa publication ne peut
     * plus être annoncée par le tracker, le membre ne peut plus tenir son
     * obligation — la laisser expirer ferait un faux positif. Les obligations
     * déjà clôturées (cleared, expired, waived) ne bougent pas : l'historique
     * reste intact.
     *
     * @return int Nombre d'obligations annulées.
     */
    public function cancelForTorrent(int $torrentId): int
    {
        return $this->connection->execute(
            'UPDATE `hit_and_runs`
             SET `status` = :cancelled, `cleared_at` = NOW()
             WHERE `torrent_id` = :torrent_id AND `status` = :pending',
            ['cancelled' => self::STATUS_CANCELLED, 'torrent_id' => $torrentId, 'pending' => self::STATUS_PENDING],
        );
    }

    /**
     * H&R d'un membre, du plus récent au plus ancien.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listForUser(int $userId, int $limit, int $offset): array
    {
        return $this->connection->select(
            'SELECT ' . self::LIST_COLUMNS . '
             FROM `hit_and_runs` hr
             JOIN `torrents` t ON t.`id` = hr.`torrent_id`
             JOIN `torrent_categories` c ON c.`id` = t.`category_id`
             WHERE hr.`user_id` = :user_id
             ORDER BY hr.`created_at` DESC
             LIMIT ' . max(1, $limit) . ' OFFSET ' . max(0, $offset),
            ['user_id' => $userId],
        );
    }

    public function countForUser(int $userId): int
    {
        return (int) $this->connection->scalar(
            'SELECT COUNT(*) FROM `hit_and_runs` WHERE `user_id` = :user_id',
            ['user_id' => $userId],
        );
    }

    /**
     * Nombre d'infractions (H&R expirés non levés) d'un membre.
     *
     * C'est ce nombre qui fixe la sanction automatique à la prochaine
     * expiration : la levée (waive) par le staff fait sortir la ligne du
     * passif — la réhabilitation ne compte plus comme récidive.
     *
     * `$decayDays` borne le décompte aux infractions récentes (0 = pas de
     * limite, tout l'historique compte) : une expiration d'il y a plusieurs
     * années ne doit pas peser aussi lourd qu'une récidive rapprochée dans
     * l'escalade de sanction (ANTI_ABUSE.md).
     */
    /**
     * Échéances des infractions encore comptées, de la plus récente à la plus
     * ancienne : la page en déduit quand chaque palier sera oublié.
     *
     * @return list<string>
     */
    public function recentInfractionDeadlines(int $userId, int $decayDays): array
    {
        $rows = $this->connection->select(
            'SELECT `deadline_at` FROM `hit_and_runs`
             WHERE `user_id` = :user_id AND `status` = :status
               AND `deadline_at` > (NOW() - INTERVAL :days DAY)
             ORDER BY `deadline_at` DESC',
            ['user_id' => $userId, 'status' => self::STATUS_EXPIRED, 'days' => $decayDays],
        );

        return array_map(static fn (array $row): string => (string) $row['deadline_at'], $rows);
    }

    public function countInfractionsForUser(int $userId, int $decayDays = 0): int
    {
        if ($decayDays <= 0) {
            return (int) $this->connection->scalar(
                'SELECT COUNT(*) FROM `hit_and_runs`
                 WHERE `user_id` = :user_id AND `status` = :status',
                ['user_id' => $userId, 'status' => self::STATUS_EXPIRED],
            );
        }

        return (int) $this->connection->scalar(
            'SELECT COUNT(*) FROM `hit_and_runs`
             WHERE `user_id` = :user_id AND `status` = :status
               AND `deadline_at` > (NOW() - INTERVAL :days DAY)',
            ['user_id' => $userId, 'status' => self::STATUS_EXPIRED, 'days' => $decayDays],
        );
    }

    /**
     * Infractions d'un membre : ses H&R expirés, du plus ancien au plus récent.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listInfractionsForUser(int $userId, int $limit, int $offset): array
    {
        return $this->connection->select(
            'SELECT ' . self::LIST_COLUMNS . '
             FROM `hit_and_runs` hr
             JOIN `torrents` t ON t.`id` = hr.`torrent_id`
             JOIN `torrent_categories` c ON c.`id` = t.`category_id`
             WHERE hr.`user_id` = :user_id AND hr.`status` = :status
             ORDER BY hr.`deadline_at` ASC
             LIMIT ' . max(1, $limit) . ' OFFSET ' . max(0, $offset),
            ['user_id' => $userId, 'status' => self::STATUS_EXPIRED],
        );
    }

    /**
     * Compteurs par statut pour un membre (pour les statistiques de sa page).
     *
     * @return array<string, int>
     */
    public function statsForUser(int $userId): array
    {
        $rows = $this->connection->select(
            'SELECT `status`, COUNT(*) AS `total`
             FROM `hit_and_runs`
             WHERE `user_id` = :user_id
             GROUP BY `status`',
            ['user_id' => $userId],
        );

        $stats = [
            self::STATUS_PENDING => 0,
            self::STATUS_CLEARED => 0,
            self::STATUS_EXPIRED => 0,
            self::STATUS_WAIVED => 0,
            self::STATUS_CANCELLED => 0,
        ];

        foreach ($rows as $row) {
            $status = (string) $row['status'];
            if (array_key_exists($status, $stats)) {
                $stats[$status] = (int) $row['total'];
            }
        }

        return $stats;
    }

    /**
     * H&R en attente d'un membre, pour l'évaluation du seed par le tracker.
     *
     * Le titre du torrent est joint : l'expiration notifie le membre en
     * nommant le contenu concerné.
     *
     * @return array<int, array<string, mixed>>
     */
    public function pendingByUser(int $userId): array
    {
        return $this->connection->select(
            'SELECT hr.`id`, hr.`torrent_id`, hr.`seedtime_required_seconds`, hr.`deadline_at`,
                    hr.`grace_extended_at`, t.`title` AS `torrent_title`, t.`size_bytes` AS `torrent_size`
             FROM `hit_and_runs` hr
             JOIN `torrents` t ON t.`id` = hr.`torrent_id`
             WHERE hr.`user_id` = :user_id AND hr.`status` = :status
             ORDER BY hr.`deadline_at` ASC',
            ['user_id' => $userId, 'status' => self::STATUS_PENDING],
        );
    }

    /**
     * Accorde un sursis unique : repousse l'échéance et marque le sursis
     * consommé, pour ne pas pouvoir en accorder un second.
     */
    public function extendGrace(int $id, string $newDeadlineAt): bool
    {
        return $this->connection->execute(
            'UPDATE `hit_and_runs`
             SET `deadline_at` = :deadline_at, `grace_extended_at` = NOW(), `reminded_at` = NULL
             WHERE `id` = :id AND `status` = :pending AND `grace_extended_at` IS NULL',
            [
                'deadline_at' => $newDeadlineAt,
                'id' => $id,
                'pending' => self::STATUS_PENDING,
            ],
        ) > 0;
    }

    /**
     * Membres ayant au moins un H&R en attente.
     *
     * @return array<int, int>
     */
    public function userIdsWithPending(): array
    {
        $rows = $this->connection->select(
            'SELECT DISTINCT `user_id` FROM `hit_and_runs` WHERE `status` = :status',
            ['status' => self::STATUS_PENDING],
        );

        return array_map(static fn (array $row): int => (int) $row['user_id'], $rows);
    }

    /**
     * Marque un H&R comme rempli. Ne change rien s'il n'était plus en attente.
     */
    public function markCleared(int $id, string $clearedAt): bool
    {
        return $this->connection->execute(
            'UPDATE `hit_and_runs`
             SET `status` = :status, `cleared_at` = :cleared_at
             WHERE `id` = :id AND `status` = :pending',
            [
                'status' => self::STATUS_CLEARED,
                'cleared_at' => $clearedAt,
                'id' => $id,
                'pending' => self::STATUS_PENDING,
            ],
        ) > 0;
    }

    /**
     * Marque un H&R comme expiré. Ne change rien s'il n'était plus en attente.
     */
    public function markExpired(int $id): bool
    {
        return $this->connection->execute(
            'UPDATE `hit_and_runs`
             SET `status` = :status
             WHERE `id` = :id AND `status` = :pending',
            ['status' => self::STATUS_EXPIRED, 'id' => $id, 'pending' => self::STATUS_PENDING],
        ) > 0;
    }

    /**
     * Pose la sanction automatique d'une infraction (ANTI_ABUSE.md).
     *
     * Un seul passage possible : une ligne déjà sanctionnée n'est pas
     * re-sanctionnée, même si le membre récidive plus tard (la sanction suit
     * la ligne, l'échelle des niveaux se lit dans le nombre d'infractions).
     */
    public function sanction(int $id, int $level): bool
    {
        return $this->connection->execute(
            'UPDATE `hit_and_runs`
             SET `sanction_level` = :level, `sanctioned_at` = NOW()
             WHERE `id` = :id AND `status` = :expired AND `sanction_level` = :none',
            [
                'level' => $level,
                'id' => $id,
                'expired' => self::STATUS_EXPIRED,
                'none' => self::SANCTION_NONE,
            ],
        ) > 0;
    }

    /**
     * Lève un H&R (expiré ou en attente) : décision du staff, ANTI_ABUSE.md.
     */
    public function waive(int $id): bool
    {
        return $this->connection->execute(
            'UPDATE `hit_and_runs`
             SET `status` = :status, `cleared_at` = NOW()
             WHERE `id` = :id AND `status` IN (:pending, :expired)',
            [
                'status' => self::STATUS_WAIVED,
                'id' => $id,
                'pending' => self::STATUS_PENDING,
                'expired' => self::STATUS_EXPIRED,
            ],
        ) > 0;
    }

    /**
     * Vérifie qu'un H&R expiré appartient au membre, en verrouillant sa ligne.
     *
     * À n'appeler qu'à l'intérieur d'une transaction : le verrou garantit que
     * le H&R est toujours expiré au moment de le lever, et qu'un double clic
     * ne le fait pas payer deux fois.
     */
    public function lockExpiredOf(int $id, int $userId): bool
    {
        return $this->connection->scalar(
            'SELECT `id` FROM `hit_and_runs`
             WHERE `id` = :id AND `user_id` = :user_id AND `status` = :expired
             FOR UPDATE',
            ['id' => $id, 'user_id' => $userId, 'expired' => self::STATUS_EXPIRED],
        ) !== null;
    }

    /**
     * Tous les H&R, filtrés par statut — vue staff.
     *
     * @return array<int, array<string, mixed>>
     */
    public function staffList(?string $status, int $limit, int $offset, ?string $username = null): array
    {
        [$where, $params] = $this->staffFilter($status, $username);

        return $this->connection->select(
            'SELECT ' . self::LIST_COLUMNS . ', u.`username` AS `user_name`
             FROM `hit_and_runs` hr
             JOIN `torrents` t ON t.`id` = hr.`torrent_id`
             JOIN `torrent_categories` c ON c.`id` = t.`category_id`
             JOIN `users` u ON u.`id` = hr.`user_id`
             ' . $where . '
             ORDER BY hr.`deadline_at` DESC
             LIMIT ' . max(1, $limit) . ' OFFSET ' . max(0, $offset),
            $params,
        );
    }

    public function countStaff(?string $status, ?string $username = null): int
    {
        [$where, $params] = $this->staffFilter($status, $username);

        return (int) $this->connection->scalar(
            'SELECT COUNT(*) FROM `hit_and_runs` hr
             JOIN `users` u ON u.`id` = hr.`user_id`
             ' . $where,
            $params,
        );
    }

    /**
     * Clause WHERE commune à la liste et au total du staff.
     *
     * Le pseudo est cherché dans sa forme canonique (minuscules), en
     * « contient » : le staff retrouve un membre sans connaître la casse.
     *
     * @return array{0: string, 1: array<string, string>}
     */
    private function staffFilter(?string $status, ?string $username): array
    {
        $conditions = [];
        $params = [];

        if ($status !== null && $status !== '') {
            $conditions[] = 'hr.`status` = :status';
            $params['status'] = $status;
        }

        $username = $username === null ? '' : mb_strtolower(trim($username));

        if ($username !== '') {
            $conditions[] = 'u.`username_canonical` LIKE :username';
            $params['username'] = '%' . addcslashes($username, '\\%_') . '%';
        }

        return [$conditions === [] ? '' : 'WHERE ' . implode(' AND ', $conditions), $params];
    }

    /**
     * Historique complet d'un membre, du plus récent au plus ancien — vue
     * staff du profil (tous statuts, sanction comprise).
     *
     * @return array<int, array<string, mixed>>
     */
    public function historyForUser(int $userId, int $limit): array
    {
        return $this->connection->select(
            'SELECT ' . self::LIST_COLUMNS . '
             FROM `hit_and_runs` hr
             JOIN `torrents` t ON t.`id` = hr.`torrent_id`
             JOIN `torrent_categories` c ON c.`id` = t.`category_id`
             WHERE hr.`user_id` = :user_id
             ORDER BY hr.`created_at` DESC, hr.`id` DESC
             LIMIT ' . max(1, $limit),
            ['user_id' => $userId],
        );
    }

    /**
     * Obligations en cours dont l'échéance tombe dans la fenêtre et qui n'ont
     * pas encore reçu de rappel.
     *
     * @return array<int, array<string, mixed>>
     */
    public function dueForReminder(int $hoursBefore): array
    {
        return $this->connection->select(
            'SELECT hr.`id`, hr.`user_id`, hr.`torrent_id`, hr.`seedtime_required_seconds`, hr.`deadline_at`,
                    t.`title` AS `torrent_title`, t.`size_bytes` AS `torrent_size`
             FROM `hit_and_runs` hr
             JOIN `torrents` t ON t.`id` = hr.`torrent_id`
             WHERE hr.`status` = :status
               AND hr.`reminded_at` IS NULL
               AND hr.`deadline_at` > NOW()
               AND hr.`deadline_at` <= DATE_ADD(NOW(), INTERVAL ' . max(1, $hoursBefore) . ' HOUR)
             ORDER BY hr.`deadline_at` ASC',
            ['status' => self::STATUS_PENDING],
        );
    }

    /**
     * Note le rappel comme envoyé : une seule fois par échéance. Un sursis
     * remet le compteur à zéro, la nouvelle échéance mérite son propre rappel.
     */
    public function markReminded(int $id): bool
    {
        return $this->connection->execute(
            'UPDATE `hit_and_runs` SET `reminded_at` = NOW()
             WHERE `id` = :id AND `status` = :status AND `reminded_at` IS NULL',
            ['id' => $id, 'status' => self::STATUS_PENDING],
        ) > 0;
    }

    public function find(int $id): ?array
    {
        $row = $this->connection->selectOne(
            'SELECT ' . self::LIST_COLUMNS . ', u.`username` AS `user_name`
             FROM `hit_and_runs` hr
             JOIN `torrents` t ON t.`id` = hr.`torrent_id`
             JOIN `torrent_categories` c ON c.`id` = t.`category_id`
             JOIN `users` u ON u.`id` = hr.`user_id`
             WHERE hr.`id` = :id LIMIT 1',
            ['id' => $id],
        );

        return $row === null ? null : $row;
    }
}
