<?php

declare(strict_types=1);

namespace AtlasTorrent\Repositories;

use AtlasTorrent\Core\Database\Repository;

/**
 * Registre des mouvements de points bonus.
 *
 * Même patron que `reputation_events` : la colonne `users.bonus_points` n'est
 * qu'un cache, la somme de ces lignes est la valeur réelle. Un gain ne se
 * reprend jamais (le seed est un fait passé) ; une dépense s'enregistre avec un
 * delta négatif, pour que le solde reste recalculable à tout moment.
 */
final class BonusRepository extends Repository
{
    protected string $table = 'bonus_events';

    /**
     * Enregistre un mouvement.
     *
     * `INSERT IGNORE` rend l'appel idempotent grâce à la clé d'unicité : un
     * gain de seed pour le même temps de base ne peut pas être crédité deux
     * fois, même si la synchronisation est rejouée.
     *
     * @return bool true si le mouvement a été créé, false s'il existait déjà.
     */
    public function record(
        int $userId,
        float $delta,
        string $reason,
        ?string $subjectType = null,
        ?int $subjectId = null,
    ): bool {
        return $this->connection->execute(
            'INSERT IGNORE INTO `bonus_events`
                (`user_id`, `delta`, `reason`, `subject_type`, `subject_id`)
             VALUES (:user_id, :delta, :reason, :subject_type, :subject_id)',
            [
                'user_id' => $userId,
                'delta' => $delta,
                'reason' => $reason,
                'subject_type' => $subjectType,
                'subject_id' => $subjectId,
            ],
        ) > 0;
    }

    /**
     * Dernière base de seed récompensée.
     *
     * Le gain de seed est progressif : seul le temps ajouté depuis la dernière
     * synchronisation doit rapporter. Le temps de seed (en secondes) qui a
     * justifié chaque gain est conservé dans `subject_id`.
     */
    /**
     * Dernières attributions décidées par le staff.
     *
     * Affichées sous le formulaire : une décision de ce type doit se relire,
     * ne serait-ce que pour vérifier qu'on ne l'a pas déjà prise.
     *
     * @return array<int, array<string, mixed>>
     */
    public function recentGrants(int $limit = 20): array
    {
        return $this->connection->select(
            'SELECT b.`delta`, b.`created_at`,
                    u.`username` AS `member`,
                    s.`username` AS `staff`
             FROM `bonus_events` b
             JOIN `users` u ON u.`id` = b.`user_id`
             LEFT JOIN `users` s ON s.`id` = b.`subject_id` AND b.`subject_type` = \'staff\'
             WHERE b.`reason` = \'grant\'
             ORDER BY b.`created_at` DESC, b.`id` DESC
             LIMIT ' . max(1, $limit)
        );
    }

    /**
     * Points de seed gagnés depuis minuit (heure de la base).
     *
     * Base des paliers quotidiens : seuls les gains de seed et de seed rare
     * comptent, pas les jeux, badges ni attributions du staff.
     */
    public function seedEarnedToday(int $userId): float
    {
        return (float) $this->connection->scalar(
            'SELECT COALESCE(SUM(`delta`), 0) FROM `bonus_events`
             WHERE `user_id` = :user_id AND `reason` IN (\'seed\', \'rare_seed\')
               AND `created_at` >= CURDATE()',
            ['user_id' => $userId],
        );
    }

    public function seedBase(int $userId): int
    {
        return (int) $this->connection->scalar(
            'SELECT COALESCE(MAX(`subject_id`), 0) FROM `bonus_events`
             WHERE `user_id` = :user_id AND `reason` = :reason AND `subject_type` = :subject',
            ['user_id' => $userId, 'reason' => 'seed', 'subject' => 'seed'],
        );
    }

    /**
     * Dernière base de seed rare récompensée.
     *
     * Même mécanique que `seedBase`, sur un motif distinct : les deux progressent
     * séparément, et confondre leurs bases ferait payer deux fois ou pas du tout.
     */
    public function rareSeedBase(int $userId): int
    {
        return (int) $this->connection->scalar(
            'SELECT COALESCE(MAX(`subject_id`), 0) FROM `bonus_events`
             WHERE `user_id` = :user_id AND `reason` = :reason AND `subject_type` = :subject',
            ['user_id' => $userId, 'reason' => 'rare_seed', 'subject' => 'seed'],
        );
    }

    /**
     * Historique paginé des mouvements d'un membre, du plus récent au plus ancien.
     *
     * Gains et dépenses dans la même liste : c'est ce qu'un membre veut voir
     * pour comprendre son solde, pas deux pages qu'il faudrait recouper.
     *
     * @return array<int, array<string, mixed>>
     */
    public function historyFor(int $userId, int $perPage, int $offset): array
    {
        return $this->connection->select(
            'SELECT `delta`, `reason`, `subject_type`, `subject_id`, `created_at`
             FROM `bonus_events`
             WHERE `user_id` = :user_id
             ORDER BY `created_at` DESC, `id` DESC
             LIMIT ' . max(1, $perPage) . ' OFFSET ' . max(0, $offset),
            ['user_id' => $userId],
        );
    }

    /** Nombre total de mouvements d'un membre, pour la pagination de l'historique. */
    public function countFor(int $userId): int
    {
        return (int) $this->connection->scalar(
            'SELECT COUNT(*) FROM `bonus_events` WHERE `user_id` = :user_id',
            ['user_id' => $userId],
        );
    }

    /** Solde réel, calculé depuis le registre. */
    public function totalFor(int $userId): float
    {
        return (float) $this->connection->scalar(
            'SELECT COALESCE(SUM(`delta`), 0) FROM `bonus_events` WHERE `user_id` = :user_id',
            ['user_id' => $userId],
        );
    }

    /**
     * Répartition du solde par motif, pour expliquer les points sur une page.
     *
     * @return array<int, array{reason: string, total: float, count: int}>
     */
    public function breakdownFor(int $userId): array
    {
        /** @var array<int, array{reason: string, total: float, count: int}> $rows */
        $rows = $this->connection->select(
            'SELECT `reason`, SUM(`delta`) AS `total`, COUNT(*) AS `count`
             FROM `bonus_events`
             WHERE `user_id` = :user_id
             GROUP BY `reason`
             ORDER BY `total` DESC',
            ['user_id' => $userId],
        );

        return $rows;
    }

    /**
     * Solde affiché du membre, verrouillé jusqu'à la fin de la transaction.
     *
     * À n'appeler qu'à l'intérieur d'une transaction : le verrou de ligne
     * empêche deux dépenses concurrentes de passer sur le même solde.
     */
    public function lockBalance(int $userId): float
    {
        return (float) $this->connection->scalar(
            'SELECT `bonus_points` FROM `users` WHERE `id` = :id FOR UPDATE',
            ['id' => $userId],
        );
    }
}
