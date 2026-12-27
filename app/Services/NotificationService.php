<?php

declare(strict_types=1);

namespace AtlasTorrent\Services;

use AtlasTorrent\Repositories\NotificationRepository;

/**
 * Notifications utilisateur.
 *
 * Création, comptage et marquage de lecture. Le texte d'une notification est
 * écrit ici, jamais dans les vues : le message et la politique de notification
 * (qui notifier, pour quoi) restent au même endroit.
 */
final class NotificationService
{
    /** Longueur de la colonne `notifications.title`. */
    private const TITLE_MAX = 190;

    /** @var array<int, string> Types d'événements notifiables. */
    /**
     * Types de notification, groupés par domaine.
     *
     * Chaque entrée porte le libellé du type, le groupe d'affichage et la
     * préférence qui le commande. Un seul endroit décrit tout : ajouter un
     * type sans lui donner de préférence, ou l'inverse, ne peut plus arriver.
     * Une préférence `null` signifie « toujours envoyé » : c'est le cas des
     * alertes du staff, qui ne doivent pas pouvoir être désactivées au risque
     * de faire passer un signalement sous silence.
     *
     * @var array<string, array{label: string, group: string, preference: string|null}>
     */
    public const TYPES = [
        // --- Forum ---
        'forum.reply' => ['label' => 'réponse', 'group' => 'forum', 'preference' => 'notify.forum_reply'],
        'forum.mention' => ['label' => 'mention', 'group' => 'forum', 'preference' => 'notify.forum_mention'],
        'forum.solution' => ['label' => 'réponse acceptée', 'group' => 'forum', 'preference' => 'notify.forum_solution'],
        'chat.mention' => ['label' => 'mention dans le chat', 'group' => 'forum', 'preference' => 'notify.chat_mention'],

        // --- Torrents ---
        'torrent.approved' => ['label' => 'publication validée', 'group' => 'torrents', 'preference' => 'notify.torrent_approved'],
        'torrent.rejected' => ['label' => 'publication refusée', 'group' => 'torrents', 'preference' => 'notify.torrent_rejected'],
        'torrent.comment' => ['label' => 'commentaire reçu', 'group' => 'torrents', 'preference' => 'notify.torrent_comment'],
        'torrent.swarm_dead' => ['label' => 'essaim éteint', 'group' => 'torrents', 'preference' => 'notify.swarm_dead'],
        'torrent.hit_and_run' => ['label' => 'Hit & Run', 'group' => 'torrents', 'preference' => 'notify.hit_and_run'],
        // Rappel avant refus automatique : le couper ferait perdre la
        // publication sans prévenir. L'anti-spam est dans SeedReminderService.
        'torrent.unseeded' => ['label' => 'publication sans seed', 'group' => 'torrents', 'preference' => null],
        // L'auteur d'une publication en ligne dont plus personne n'a le
        // fichier : lui seul peut la relancer. Toujours envoyée, au même
        // titre que le rappel avant refus.
        'torrent.uploader_unseeded' => ['label' => 'publication en ligne sans seedeur', 'group' => 'torrents', 'preference' => null],

        // --- Messagerie ---
        'message' => ['label' => 'message privé', 'group' => 'messages', 'preference' => 'notify.message'],

        // --- Compte ---
        'badge' => ['label' => 'badge obtenu', 'group' => 'compte', 'preference' => 'notify.badge'],
        'promotion' => ['label' => 'changement de rôle', 'group' => 'compte', 'preference' => 'notify.promotion'],
        'bonus.received' => ['label' => 'points bonus reçus', 'group' => 'compte', 'preference' => 'notify.bonus'],
        'shop.gift' => ['label' => 'don reçu', 'group' => 'compte', 'preference' => 'notify.gift'],
        'invitation.used' => ['label' => 'invitation utilisée', 'group' => 'compte', 'preference' => 'notify.invitation'],
        // La réponse à une démarche du membre ne se coupe pas : sans elle, il
        // ne saurait jamais si sa team a été créée ou pourquoi elle est refusée.
        'team.request_accepted' => ['label' => 'team acceptée', 'group' => 'compte', 'preference' => null],
        'team.request_refused' => ['label' => 'team refusée', 'group' => 'compte', 'preference' => null],
        'team.join_request' => ['label' => 'demande d\'adhésion à votre team', 'group' => 'compte', 'preference' => null],
        'team.join_accepted' => ['label' => 'adhésion à une team acceptée', 'group' => 'compte', 'preference' => null],
        // Le suivi d'un don réel ne se coupe pas : un membre qui a payé doit
        // savoir si son don a été encaissé ou refusé, quelles que soient ses
        // préférences d'affichage.
        'donation.completed' => ['label' => 'don confirmé', 'group' => 'compte', 'preference' => null],
        'donation.rejected' => ['label' => 'don refusé', 'group' => 'compte', 'preference' => null],

        // --- Modération ---
        'warning' => ['label' => 'avertissement', 'group' => 'moderation', 'preference' => 'notify.warning'],
        'restriction' => ['label' => 'restriction', 'group' => 'moderation', 'preference' => 'notify.restriction'],
        // Un silence se subit : le membre doit savoir pourquoi il ne peut plus écrire.
        'chat.muted' => ['label' => 'silence dans le chat', 'group' => 'moderation', 'preference' => null],
        'report.submitted' => ['label' => 'signalement reçu', 'group' => 'moderation', 'preference' => null],
        // Les alertes staff ne se coupent pas : une file d'attente non traitée
        // doit toujours remonter, quelles que soient les préférences.
        'torrent.submitted' => ['label' => 'torrent à valider', 'group' => 'moderation', 'preference' => null],
        'torrent.correction_done' => ['label' => 'publication corrigée par son auteur', 'group' => 'moderation', 'preference' => null],
        'torrent.possible_duplicate' => ['label' => 'doublon possible à vérifier', 'group' => 'moderation', 'preference' => null],
        'support.submitted' => ['label' => 'demande d\'aide reçue', 'group' => 'moderation', 'preference' => null],
        'chat.staff_called' => ['label' => 'appel au staff dans le chat', 'group' => 'moderation', 'preference' => null],
        'team.request_submitted' => ['label' => 'demande de team à examiner', 'group' => 'moderation', 'preference' => null],

        // --- Site ---
        'announcement' => ['label' => 'annonce officielle', 'group' => 'site', 'preference' => 'notify.announcement'],
        'request.comment' => ['label' => 'commentaire sur votre demande', 'group' => 'site', 'preference' => null],
        'request.reward' => ['label' => 'prime de demande reçue', 'group' => 'site', 'preference' => null],
        'request.filled' => ['label' => 'demande de contenu remplie', 'group' => 'site', 'preference' => null],
    ];

    /**
     * Ordre et intitulés des groupes sur la page de réglages.
     *
     * @var array<string, string>
     */
    public const GROUPS = [
        'forum' => 'Forum',
        'torrents' => 'Torrents',
        'messages' => 'Messagerie',
        'compte' => 'Compte',
        'moderation' => 'Modération',
        'site' => 'Site',
    ];

    public function __construct(
        private readonly NotificationRepository $notifications,
        private readonly PreferenceService $preferences,
        private readonly ?PushService $push = null,
    ) {
    }

    public function unreadCount(int $userId): int
    {
        return $this->notifications->unreadCount($userId);
    }

    /**
     * Dernières notifications pour la cloche.
     *
     * @return array<int, array<string, mixed>>
     */
    public function recent(int $userId, int $limit = 6): array
    {
        return $this->notifications->recent($userId, $limit);
    }

    /**
     * Données de la page « Notifications ».
     *
     * @return array{items: array<int, mixed>, page: int, perPage: int, total: int, pages: int}
     */
    public function paginated(int $userId, int $page, int $perPage, bool $unreadOnly = false): array
    {
        $page = max(1, $page);
        $total = $unreadOnly ? $this->notifications->unreadCount($userId) : $this->notifications->countForUser($userId);
        $pages = max(1, (int) ceil($total / $perPage));

        return [
            'items' => $this->notifications->paginate($userId, $perPage, ($page - 1) * $perPage, $unreadOnly),
            'page' => $page,
            'perPage' => $perPage,
            'total' => $total,
            'pages' => $pages,
            'unreadOnly' => $unreadOnly,
            'unread' => $this->notifications->unreadCount($userId),
        ];
    }

    /**
     * URL de destination d'une notification, si elle appartient à l'utilisateur.
     */
    public function urlOf(int $notificationId, int $userId): ?string
    {
        $notification = $this->notifications->findForUser($notificationId, $userId);

        if ($notification === null || !is_string($notification['url'])) {
            return null;
        }

        return $notification['url'];
    }

    /**
     * Marque une notification comme lue, si elle appartient bien à l'utilisateur.
     */
    public function markRead(int $notificationId, int $userId): bool
    {
        $notification = $this->notifications->findForUser($notificationId, $userId);

        if ($notification === null) {
            return false;
        }

        $this->notifications->markRead($notificationId, $userId);

        return true;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function clock(): string
    {
        return $this->notifications->now();
    }

    public function unreadSince(int $userId, string $since, int $limit = 20): array
    {
        return $this->notifications->unreadSince($userId, $since, $limit);
    }

    /**
     * Ce qu'on vient de consulter n'a plus à être signalé : ouvrir une
     * conversation, un sujet ou un torrent marque lues ses notifications, et
     * elles seules. Le statut est en base : site et application le partagent.
     */
    public function markSeen(int $userId, string $subjectType, int $subjectId): void
    {
        if ($userId <= 0 || $subjectId <= 0) {
            return;
        }

        $types = match ($subjectType) {
            'topic' => ['topic', 'forum_topic'],
            default => [$subjectType],
        };

        $this->notifications->markReadAbout($userId, $types, $subjectId);
    }

    /**
     * Ouvrir une file (torrents à valider, signalements) vaut lecture de
     * toutes les notifications qui l'annonçaient : elles mènent toutes au
     * même endroit.
     */
    public function markQueueSeen(int $userId, string $type): void
    {
        if ($userId > 0 && isset(self::TYPES[$type])) {
            $this->notifications->markTypeRead($userId, $type);
        }
    }

    public function markAllRead(int $userId): void
    {
        $this->notifications->markAllRead($userId);
    }

    public function deleteAll(int $userId): void
    {
        $this->notifications->deleteAll($userId);
    }

    /**
     * Le destinataire accepte-t-il ce type de notification ?
     *
     * Un type sans préférence associée est toujours envoyé : on ne fait pas
     * disparaître silencieusement un événement pour lequel personne n'a choisi.
     */
    private function wanted(int $userId, string $type): bool
    {
        $cle = self::TYPES[$type]['preference'] ?? null;

        return $cle === null || $this->preferences->enabled($userId, $cle);
    }

    /**
     * Notifie un utilisateur d'un événement.
     *
     * Par défaut, l'auteur de l'événement ne se notifie jamais lui-même. Les
     * communications officielles (annonces) passent avec `$notifySelf` : là,
     * le staff est un destinataire comme un autre — « tous les membres sans
     * exception ».
     */
    public function notify(
        int $userId,
        string $type,
        string $title,
        string $url,
        ?int $actorId = null,
        ?string $subjectType = null,
        ?int $subjectId = null,
        bool $notifySelf = false,
    ): void {
        if (!isset(self::TYPES[$type])) {
            return;
        }

        // La colonne du titre est limitée à 190 caractères : un titre de torrent
        // long suivi d'un motif de refus la dépasse et faisait échouer l'action
        // (erreur 500) après le changement de statut.
        if (mb_strlen($title) > self::TITLE_MAX) {
            $title = mb_substr($title, 0, self::TITLE_MAX - 1) . '…';
        }

        // On ne se notifie jamais soi-même, sauf demande explicite.
        if (!$notifySelf && $actorId !== null && $actorId === $userId) {
            return;
        }

        // Préférence du destinataire. Une notification refusée est écrite
        // quand même, marquée lue : l'historique reste complet — on peut
        // toujours retrouver ce qui s'est passé — mais la cloche ne sonne pas.
        // La supprimer purement et simplement effaçait des événements dont le
        // membre pouvait avoir besoin plus tard.
        $lue = !$this->wanted($userId, $type);

        // Regroupement quand l'objet est identifié : une conversation ou un
        // sujet actif ne doit produire qu'une entrée tant qu'elle n'est pas lue.
        if ($subjectType !== null && $subjectId !== null) {
            $this->notifications->createOrBump(
                $userId,
                $actorId,
                $type,
                $title,
                $url,
                $subjectType,
                $subjectId,
                $lue,
            );
        } else {
            $this->notifications->create($userId, $actorId, $type, $title, $url, $subjectType, $subjectId, $lue);
        }

        // Web Push : envoyé seulement si la notification n'est pas marquée lue
        // (c'est-à-dire si le destinataire a accepté ce type) et si le service
        // est configuré. Le push est un canal supplémentaire, pas un doublon.
        // Le type est transmis pour que PushService puisse vérifier la préférence
        // push par domaine de l'utilisateur.
        if (!$lue && $this->push !== null) {
            $this->push->send($userId, $title, self::TYPES[$type]['label'] ?? 'Notification', $url, $type);
        }
    }
}
