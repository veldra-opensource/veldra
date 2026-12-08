<?php

declare(strict_types=1);

namespace AtlasTorrent\Repositories;

use AtlasTorrent\Core\Database\Repository;

/**
 * Notifications utilisateur.
 */
final class NotificationRepository extends Repository
{
    protected string $table = 'notifications';

    /**
     * @return array<string, mixed>|null
     */
    public function findForUser(int $id, int $userId): ?array
    {
        return $this->connection->selectOne(
            'SELECT * FROM `notifications` WHERE `id` = :id AND `user_id` = :user_id LIMIT 1',
            ['id' => $id, 'user_id' => $userId],
        );
    }

    /**
     * Texte de la dernière notification d'un type donné sur un objet.
     *
     * Sert à retrouver le motif d'un refus, que seule la notification porte.
     */
    public function latestTitleAbout(int $userId, string $type, string $subjectType, int $subjectId): ?string
    {
        $titre = $this->connection->scalar(
            'SELECT `title` FROM `notifications`
             WHERE `user_id` = :user_id AND `type` = :type
               AND `subject_type` = :subject_type AND `subject_id` = :subject_id
             ORDER BY `id` DESC LIMIT 1',
            ['user_id' => $userId, 'type' => $type, 'subject_type' => $subjectType, 'subject_id' => $subjectId],
        );

        return $titre === null ? null : (string) $titre;
    }

    /**
     * Dernière notification d'un type donné : lue ou non, et son âge.
     *
     * L'âge est calculé par la base pour ne pas dépendre du fuseau de PHP.
     *
     * @return array{is_read: bool, minutes_ago: int}|null
     */
    public function latestOfType(int $userId, string $type): ?array
    {
        $row = $this->connection->selectOne(
            'SELECT `is_read`, TIMESTAMPDIFF(MINUTE, `created_at`, NOW()) AS `minutes_ago`
             FROM `notifications`
             WHERE `user_id` = :user_id AND `type` = :type
             ORDER BY `id` DESC LIMIT 1',
            ['user_id' => $userId, 'type' => $type],
        );

        return $row === null ? null : ['is_read' => (int) $row['is_read'] === 1, 'minutes_ago' => (int) $row['minutes_ago']];
    }

    /**
     * Crée la notification, ou renforce celle qui existe déjà.
     *
     * Une entrée non lue portant sur le même objet est réutilisée : son
     * compteur augmente et elle remonte en tête, au lieu d'ajouter une ligne de
     * plus. Une conversation active ne produit ainsi qu'une seule entrée tant
     * qu'elle n'a pas été consultée.
     *
     * @return bool true si une nouvelle notification a été créée.
     */
    public function createOrBump(
        int $userId,
        ?int $actorId,
        string $type,
        string $title,
        string $url,
        string $subjectType,
        int $subjectId,
        bool $read = false,
    ): bool {
        $bumped = $this->connection->execute(
            'UPDATE `notifications`
             SET `occurrences` = `occurrences` + 1,
                 `title` = :title,
                 `url` = :url,
                 `actor_id` = :actor_id,
                 `created_at` = NOW()
             WHERE `user_id` = :user_id
               AND `is_read` = 0
               AND `type` = :type
               AND `subject_type` = :subject_type
               AND `subject_id` = :subject_id',
            [
                'title' => $title,
                'url' => $url,
                'actor_id' => $actorId,
                'user_id' => $userId,
                'type' => $type,
                'subject_type' => $subjectType,
                'subject_id' => $subjectId,
            ],
        );

        if ($bumped > 0) {
            return false;
        }

        $this->create($userId, $actorId, $type, $title, $url, $subjectType, $subjectId, $read);

        return true;
    }

    public function create(
        int $userId,
        ?int $actorId,
        string $type,
        string $title,
        string $url,
        ?string $subjectType = null,
        ?int $subjectId = null,
        bool $read = false,
    ): void {
        $this->connection->execute(
            'INSERT INTO `notifications`
                (`user_id`, `actor_id`, `type`, `title`, `url`, `subject_type`, `subject_id`, `is_read`)
             VALUES (:user_id, :actor_id, :type, :title, :url, :subject_type, :subject_id, :is_read)',
            [
                'user_id' => $userId,
                'actor_id' => $actorId,
                'type' => $type,
                'title' => $title,
                'url' => $url,
                'subject_type' => $subjectType,
                'subject_id' => $subjectId,
                // Une notification refusée par les préférences est écrite
                // quand même, déjà lue : l'historique reste complet, la cloche
                // ne sonne pas.
                'is_read' => $read ? 1 : 0,
            ],
        );
    }

    public function unreadCount(int $userId): int
    {
        return (int) $this->connection->scalar(
            'SELECT COUNT(*) FROM `notifications` WHERE `user_id` = :user_id AND `is_read` = 0',
            ['user_id' => $userId],
        );
    }

    /**
     * Dernières notifications, pour la cloche.
     *
     * @return array<int, array<string, mixed>>
     */
    public function recent(int $userId, int $limit): array
    {
        return $this->connection->select(
            'SELECT n.`id`, n.`type`, n.`title`, n.`url`, n.`is_read`, n.`occurrences`, n.`created_at`,
                    u.`username` AS `actor_name`
             FROM `notifications` n
             LEFT JOIN `users` u ON u.`id` = n.`actor_id`
             WHERE n.`user_id` = :user_id
             ORDER BY n.`created_at` DESC
             LIMIT ' . max(1, $limit),
            ['user_id' => $userId],
        );
    }

    /**
     * Liste paginée, pour la page dédiée.
     *
     * @return array<int, array<string, mixed>>
     */
    /**
     * Notifications non lues créées ou ravivées après `$since`, pour les
     * alertes du téléphone.
     *
     * @return array<int, array<string, mixed>>
     */
    /**
     * Heure de la base : c'est elle qui date les notifications, c'est donc
     * elle qui sert de repère au téléphone (l'heure de PHP peut différer).
     */
    public function now(): string
    {
        return (string) $this->connection->scalar('SELECT NOW()');
    }

    public function unreadSince(int $userId, string $since, int $limit): array
    {
        return $this->connection->select(
            'SELECT n.`id`, n.`type`, n.`title`, n.`url`, n.`occurrences`, n.`created_at`,
                    u.`username` AS `actor_name`
             FROM `notifications` n
             LEFT JOIN `users` u ON u.`id` = n.`actor_id`
             WHERE n.`user_id` = :user_id AND n.`is_read` = 0 AND n.`created_at` > :since
             ORDER BY n.`created_at` DESC
             LIMIT ' . max(1, $limit),
            ['user_id' => $userId, 'since' => $since],
        );
    }

    public function paginate(int $userId, int $limit, int $offset, bool $unreadOnly = false): array
    {
        return $this->connection->select(
            'SELECT n.`id`, n.`type`, n.`title`, n.`url`, n.`is_read`, n.`occurrences`, n.`created_at`,
                    u.`username` AS `actor_name`
             FROM `notifications` n
             LEFT JOIN `users` u ON u.`id` = n.`actor_id`
             WHERE n.`user_id` = :user_id'
             . ($unreadOnly ? ' AND n.`is_read` = 0' : '') . '
             ORDER BY n.`created_at` DESC
             LIMIT ' . $limit . ' OFFSET ' . max(0, $offset),
            ['user_id' => $userId],
        );
    }

    /**
     * Nombre total de notifications d'un utilisateur.
     */
    public function countForUser(int $userId): int
    {
        return (int) $this->connection->scalar(
            'SELECT COUNT(*) FROM `notifications` WHERE `user_id` = :user_id',
            ['user_id' => $userId],
        );
    }

    public function markRead(int $id, int $userId): void
    {
        $this->connection->execute(
            'UPDATE `notifications` SET `is_read` = 1 WHERE `id` = :id AND `user_id` = :user_id',
            ['id' => $id, 'user_id' => $userId],
        );
    }

    /**
     * Marque lues les notifications d'un membre au sujet d'un objet consulté
     * (une conversation, un sujet, un torrent).
     *
     * @param list<string> $subjectTypes
     */
    public function markReadAbout(int $userId, array $subjectTypes, int $subjectId): int
    {
        if ($subjectTypes === []) {
            return 0;
        }

        $params = ['user_id' => $userId, 'subject_id' => $subjectId];
        $marques = [];

        foreach (array_values($subjectTypes) as $i => $type) {
            $params['t' . $i] = $type;
            $marques[] = ':t' . $i;
        }

        return $this->connection->execute(
            'UPDATE `notifications` SET `is_read` = 1
             WHERE `user_id` = :user_id AND `is_read` = 0
               AND `subject_id` = :subject_id
               AND `subject_type` IN (' . implode(', ', $marques) . ')',
            $params,
        );
    }

    /**
     * Marque lues toutes les notifications d'un type (la file qu'elles
     * annoncent vient d'être ouverte).
     */
    public function markTypeRead(int $userId, string $type): int
    {
        return $this->connection->execute(
            'UPDATE `notifications` SET `is_read` = 1
             WHERE `user_id` = :user_id AND `is_read` = 0 AND `type` = :type',
            ['user_id' => $userId, 'type' => $type],
        );
    }

    public function markAllRead(int $userId): void
    {
        $this->connection->execute(
            'UPDATE `notifications` SET `is_read` = 1 WHERE `user_id` = :user_id',
            ['user_id' => $userId],
        );
    }

    /**
     * Supprime toutes les notifications d'un membre.
     *
     * Action volontaire de l'utilisateur sur ses propres données, distincte du
     * marquage « lu » : marquer conserve l'historique, supprimer libère la page.
     */
    public function deleteAll(int $userId): void
    {
        $this->connection->execute(
            'DELETE FROM `notifications` WHERE `user_id` = :user_id',
            ['user_id' => $userId],
        );
    }

    public function deleteForTopic(int $topicId): void
    {
        $this->connection->execute(
            'DELETE FROM `notifications` WHERE `subject_type` = :type AND `subject_id` = :id',
            ['type' => 'topic', 'id' => $topicId],
        );
    }

    public function deleteForPost(int $postId): void
    {
        $this->connection->execute(
            'DELETE FROM `notifications` WHERE `subject_type` = :type AND `subject_id` = :id',
            ['type' => 'post', 'id' => $postId],
        );
    }

    /**
     * Notifications de messages d'une conversation purgée.
     */
    public function deleteForConversation(int $conversationId): void
    {
        $this->connection->execute(
            'DELETE n FROM `notifications` n
             JOIN `messages` m ON m.`id` = n.`subject_id` AND n.`subject_type` = :type
             WHERE m.`conversation_id` = :c',
            ['type' => 'message', 'c' => $conversationId],
        );
    }
}
