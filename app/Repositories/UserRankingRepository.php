<?php

declare(strict_types=1);

namespace AtlasTorrent\Repositories;

use AtlasTorrent\Core\Database\Repository;

/**
 * Classements publics des membres (FEATURES.md) : seed, upload, réputation,
 * ancienneté, contributions. Les comptes restreints en sont exclus.
 */
final class UserRankingRepository extends Repository
{
    protected string $table = 'users';

    /** Même liste, qualifiée pour les requêtes qui joignent `users`. */
    private const RANKING_COLUMNS = 'u.`id`, u.`username`, u.`primary_role_id`, u.`uploaded`,
        u.`credited_upload`, u.`downloaded`, u.`seedtime_seconds`, u.`bonus_points`, u.`invites`, u.`experience`,
        u.`level`, u.`reputation`, u.`restriction_level`, u.`is_preview`, u.`avatar_path`,
        u.`banner_path`, u.`signature`, u.`theme`, u.`created_at`';

    /**
     * Classement par métrique (FEATURES.md).
     *
     * La colonne de tri provient d'un ensemble fermé de codes : aucune entrée
     * utilisateur n'atteint l'ORDER BY. Les comptes restreints sont exclus.
     * « upload » compte l'envoyé réel et le crédit de migration (`credited_upload`),
     * comme le ratio du membre (`User::effectiveUpload`).
     *
     * @return array<int, array<string, mixed>>
     */
    public function ranking(string $metric, int $limit): array
    {
        $orderBy = match ($metric) {
            'seed' => '`seedtime_seconds` DESC',
            'upload' => '(`uploaded` + `credited_upload`) DESC',
            'reputation' => '`reputation` DESC',
            'oldest' => '`created_at` ASC',
            default => throw new \InvalidArgumentException("Classement inconnu : {$metric}"),
        };

        return $this->connection->select(
            'SELECT ' . UserRepository::PUBLIC_COLUMNS . ' FROM `users`
             WHERE `restriction_level` = 0
             ORDER BY ' . $orderBy . '
             LIMIT ' . max(1, $limit),
        );
    }

    /**
     * Meilleures contributions : nombre de torrents actifs publiés.
     *
     * @return array<int, array<string, mixed>>
     */
    public function topContributors(int $limit): array
    {
        return $this->connection->select(
            'SELECT ' . self::RANKING_COLUMNS . ', COUNT(t.`id`) AS `uploads`
             FROM `users` u
             JOIN `torrents` t ON t.`uploader_id` = u.`id` AND t.`status` = \'active\'
             WHERE u.`restriction_level` = 0
             GROUP BY u.`id`
             ORDER BY `uploads` DESC, u.`created_at` ASC
             LIMIT ' . max(1, $limit),
        );
    }
}
