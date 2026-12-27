<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Community;

use AtlasTorrent\Core\Config;
use AtlasTorrent\Core\Exceptions\ForbiddenException;
use AtlasTorrent\Core\Exceptions\HttpException;
use AtlasTorrent\Core\Exceptions\NotFoundException;
use AtlasTorrent\Core\Exceptions\UploadException;
use AtlasTorrent\Core\Security\RateLimiter;
use AtlasTorrent\Core\Text\Markdown;
use AtlasTorrent\Repositories\ChatMuteRepository;
use AtlasTorrent\Repositories\ChatReactionRepository;
use AtlasTorrent\Repositories\ChatRepository;
use AtlasTorrent\Repositories\UserRepository;
use AtlasTorrent\Services\NotificationService;
use AtlasTorrent\Services\PermissionService;

/**
 * Chat global des membres.
 *
 * Écrire demande le même droit que répondre sur le forum (`forum.reply`) : un
 * compte restreint garde la lecture mais perd la parole, sans règle de plus.
 * Les messages sont courts, en texte brut (jamais interprété en HTML), et
 * s'effacent après quelques jours : un chat n'est pas une archive (Zero Log).
 */
final class ChatService
{
    public const MAX_LENGTH = 500;

    /** Réactions proposées : une liste fermée, rien d'arbitraire en base. */
    public const REACTIONS = ['👍', '❤️', '😂', '😮', '😢'];

    /** Nombre de messages chargés à l'ouverture d'un salon ou en remontant. */
    public const HISTORY = 50;

    /** Au plus 5 messages par tranche de 20 secondes et par membre. */
    private const FLOOD_MAX = 5;
    private const FLOOD_WINDOW = 20;

    /** Au plus 5 membres prévenus par message : une mention n'est pas un envoi groupé. */
    private const MAX_MENTIONS = 5;

    /**
     * Mots qui appellent la modération quand on ne sait pas qui est de garde.
     *
     * Écrits sans accent et comparés en minuscules : personne ne doit rater
     * l'aide parce qu'il a tapé « @moderation » au lieu de « @modération ».
     */
    private const STAFF_CALLS = ['staff', 'admin', 'admins', 'moderation', 'moderateur', 'moderateurs'];

    /** Un appel au staff par membre et par quart d'heure : au-delà, c'est du harcèlement. */
    private const STAFF_CALL_WINDOW = 900;

    /** Au plus 3 images par membre et par tranche de 5 minutes : une image pèse plus qu'une ligne. */
    private const IMAGE_MAX = 3;
    private const IMAGE_WINDOW = 300;

    public const MODERATE_PERMISSION = 'forum.moderate';
    private const POST_PERMISSION = 'forum.reply';

    public function __construct(
        private readonly ChatRepository $chat,
        private readonly ChatReactionRepository $reactions,
        private readonly ChatMuteRepository $mutes,
        private readonly ChatPresence $presence,
        private readonly PermissionService $permissions,
        private readonly RateLimiter $limiter,
        private readonly Config $config,
        private readonly ?UserRepository $users = null,
        private readonly ?NotificationService $notifications = null,
        private readonly ?Markdown $markdown = null,
        private readonly ?ChatAttachmentService $images = null,
    ) {
    }

    /**
     * @return array<int, array{slug: string, name: string}>
     */
    public function channels(): array
    {
        return array_map(
            static fn (array $c): array => ['slug' => (string) $c['slug'], 'name' => (string) $c['name']],
            $this->chat->channels(),
        );
    }

    /**
     * Nouveaux messages d'autres membres depuis le dernier vu par le navigateur.
     *
     * Le serveur ne retient rien : la position de lecture reste dans le
     * navigateur, donc aucune donnée comportementale n'est enregistrée. Sans
     * position (`$afterId` à 0), on ne renvoie que le point de départ, pour
     * ne pas déverser tout l'historique en alerte à la première activation.
     *
     * @return array{latest: int, count: int, author: ?string, text: ?string}
     */
    public function alerts(int $userId, int $afterId): array
    {
        $latest = $this->chat->latestId();

        if ($afterId <= 0 || $latest <= $afterId) {
            return ['latest' => $latest, 'count' => 0, 'author' => null, 'text' => null];
        }

        $nouveaux = $this->chat->othersAfter($userId, $afterId);
        $dernier = $nouveaux['last'];

        return [
            'latest' => $latest,
            'count' => $nouveaux['count'],
            'author' => $dernier === null ? null : (string) $dernier['username'],
            'text' => $dernier === null ? null : (trim((string) $dernier['content']) === ''
                ? '📷 Image'
                : mb_substr(trim((string) $dernier['content']), 0, 120)),
        ];
    }

    public function canPost(int $userId): bool
    {
        return $this->permissions->has($userId, self::POST_PERMISSION);
    }

    public function canModerate(int $userId): bool
    {
        return $this->permissions->has($userId, self::MODERATE_PERMISSION);
    }

    public function mutedUntil(int $userId): ?string
    {
        return $this->mutes->activeUntil($userId);
    }

    /**
     * Présents par salon, le demandeur compté dans celui qu'il regarde.
     *
     * @return array<string, int>
     * @throws NotFoundException
     */
    public function online(int $userId, string $slug): array
    {
        return $this->presence->touch($userId, (string) $this->channel($slug)['slug']);
    }

    /**
     * Messages d'un salon : les nouveaux (`$afterId`), les plus anciens
     * (`$beforeId`), ou l'historique récent si les deux valent 0.
     *
     * @return array<int, array<string, mixed>>
     * @throws NotFoundException
     */
    public function messages(int $userId, string $slug, int $afterId, int $beforeId = 0): array
    {
        $salon = (int) $this->channel($slug)['id'];

        $lignes = match (true) {
            $beforeId > 0 => $this->chat->before($salon, $beforeId, self::HISTORY),
            $afterId > 0 => $this->chat->after($salon, $afterId, self::HISTORY),
            default => $this->chat->latest($salon, self::HISTORY),
        };

        return $this->present($lignes, $userId);
    }

    /**
     * Parmi les messages affichés, ceux qui existent encore.
     *
     * @param array<int, int> $ids
     * @return array<int, int>
     * @throws NotFoundException
     */
    public function stillThere(string $slug, array $ids): array
    {
        return $this->chat->existing((int) $this->channel($slug)['id'], array_slice($ids, 0, 400));
    }

    /**
     * @param array<int, int> $ids
     * @return array<int, list<array{emoji: string, count: int, mine: bool}>>
     */
    public function reactionsFor(array $ids, int $userId): array
    {
        return $this->reactions->summaryFor(array_slice($ids, 0, 400), $userId);
    }

    /**
     * @param array<string, mixed>|null $image Entrée $_FILES d'une image jointe, non fiable.
     * @return array<string, mixed> Le message tel qu'affiché.
     * @throws ForbiddenException|HttpException|NotFoundException|UploadException
     */
    public function post(int $userId, string $slug, string $content, ?array $image = null): array
    {
        $this->assertCanSpeak($userId);
        $salon = $this->channel($slug);

        // Caractères de contrôle retirés, sauts de ligne compris : un message
        // de chat tient sur une ligne.
        $texte = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $content));

        if ($texte === '' && $image === null) {
            throw new HttpException(422, 'Le message est vide.');
        }

        if (mb_strlen($texte) > self::MAX_LENGTH) {
            throw new HttpException(422, sprintf('%d caractères au maximum.', self::MAX_LENGTH));
        }

        $cle = 'chat:' . $userId;

        if ($this->limiter->tooManyAttempts($cle, self::FLOOD_MAX)) {
            throw new HttpException(429, 'Doucement : attendez quelques secondes avant d’écrire à nouveau.');
        }

        $this->limiter->hit($cle, self::FLOOD_WINDOW);
        $envoi = $image === null ? null : $this->prepareImage($userId, $image);
        $id = $this->chat->post((int) $salon['id'], $userId, $texte);

        if ($envoi !== null) {
            $this->images?->attach($id, $envoi);
        }

        $message = $this->present($this->chat->after((int) $salon['id'], $id - 1, 1), $userId)[0];

        $this->notifyMentions($texte, $userId, (string) $message['author'], $salon, $id);
        $this->notifyStaffCall($texte, $userId, (string) $message['author'], $salon, $id);

        return $message;
    }

    /**
     * Pose ou retire une réaction.
     *
     * @return list<array{emoji: string, count: int, mine: bool}> Réactions du message après coup.
     * @throws ForbiddenException|HttpException|NotFoundException
     */
    public function react(int $userId, int $messageId, string $emoji): array
    {
        $this->assertCanSpeak($userId);

        if (!in_array($emoji, self::REACTIONS, true)) {
            throw new HttpException(422, 'Réaction inconnue.');
        }

        $this->chat->findMessage($messageId) ?? throw new NotFoundException();
        $this->reactions->toggle($messageId, $userId, $emoji);

        return $this->reactions->summaryFor([$messageId], $userId)[$messageId] ?? [];
    }

    /**
     * Supprime un message : son auteur, ou un modérateur du forum.
     *
     * @throws ForbiddenException|NotFoundException
     */
    public function delete(int $userId, int $messageId): void
    {
        $message = $this->chat->findMessage($messageId) ?? throw new NotFoundException();

        if ((int) $message['user_id'] !== $userId && !$this->canModerate($userId)) {
            throw new ForbiddenException('Vous ne pouvez pas supprimer ce message.');
        }

        $this->images?->removeFileOf($messageId);
        $this->chat->deleteMessage($messageId);
    }

    /**
     * Durée de conservation, plafonnée à 14 jours comme le chat du staff.
     */
    public function retentionDays(): int
    {
        $jours = (int) $this->config->get('site.chat.retention_days', 7);

        return $jours < 1 || $jours > 14 ? 7 : $jours;
    }

    public function purge(): int
    {
        $this->mutes->purgeExpired();
        $this->images?->removeFilesOlderThan($this->retentionDays());
        $supprimes = $this->chat->purgeOlderThan($this->retentionDays());
        $this->images?->purgeOrphans();

        return $supprimes;
    }

    /**
     * Contrôle et recompresse l'image jointe, avec sa propre limite d'envoi.
     *
     * @param array<string, mixed> $image
     * @return array{filename: string, width: int, height: int}
     * @throws HttpException|UploadException
     */
    private function prepareImage(int $userId, array $image): array
    {
        if ($this->images === null) {
            throw new HttpException(422, 'Les images ne sont pas disponibles.');
        }

        $cle = 'chat-image:' . $userId;

        if ($this->limiter->tooManyAttempts($cle, self::IMAGE_MAX)) {
            throw new HttpException(429, 'Trop d’images d’un coup : patientez quelques minutes.');
        }

        $this->limiter->hit($cle, self::IMAGE_WINDOW);

        return $this->images->store($image);
    }

    /**
     * @throws ForbiddenException
     */
    private function assertCanSpeak(int $userId): void
    {
        if (!$this->canPost($userId)) {
            throw new ForbiddenException('Votre compte ne peut pas écrire dans le chat.');
        }

        $fin = $this->mutes->activeUntil($userId);

        if ($fin !== null) {
            throw new ForbiddenException(sprintf(
                'Vous êtes réduit au silence dans le chat jusqu’au %s.',
                date('d/m à H\hi', (int) strtotime($fin)),
            ));
        }
    }

    /**
     * Prévient les membres mentionnés (@pseudo), sans jamais se prévenir soi-même.
     *
     * @param array<string, mixed> $salon
     */
    private function notifyMentions(string $texte, int $userId, string $auteur, array $salon, int $messageId): void
    {
        if ($this->markdown === null || $this->users === null || $this->notifications === null) {
            return;
        }

        foreach (array_slice($this->markdown->mentions($texte), 0, self::MAX_MENTIONS) as $pseudo) {
            $cible = $this->users->findByUsername($pseudo);

            if ($cible === null || $cible->id === $userId) {
                continue;
            }

            $this->notifications->notify(
                $cible->id,
                'chat.mention',
                sprintf('%s vous a mentionné dans le chat (%s)', $auteur, (string) $salon['name']),
                '/#chat-' . (string) $salon['slug'],
                actorId: $userId,
                subjectType: 'chat_message',
                subjectId: $messageId,
            );
        }
    }

    /**
     * Appelle la modération quand un membre écrit @staff ou @admin.
     *
     * Un membre en difficulté ne sait pas qui est de garde, ni qui est
     * connecté : sans ce raccourci, il cite un pseudo au hasard et attend.
     *
     * L'appel ne se coupe pas dans les préférences : il est limité à un par
     * quart d'heure et par membre, ce qui suffit contre l'abus. Chaque appel
     * reste une entrée distincte, sans quoi le nom du premier à demander de
     * l'aide serait remplacé par celui du suivant.
     *
     * @param array<string, mixed> $salon
     */
    private function notifyStaffCall(string $texte, int $userId, string $auteur, array $salon, int $messageId): void
    {
        if ($this->markdown === null || $this->notifications === null) {
            return;
        }

        $appelle = false;

        foreach ($this->markdown->mentions($texte) as $pseudo) {
            if (in_array(mb_strtolower($pseudo), self::STAFF_CALLS, true)) {
                $appelle = true;

                break;
            }
        }

        if (!$appelle) {
            return;
        }

        $cle = 'chat:staff-call:' . $userId;

        if ($this->limiter->tooManyAttempts($cle, 1)) {
            return;
        }

        $this->limiter->hit($cle, self::STAFF_CALL_WINDOW);

        foreach ($this->permissions->userIdsWith(self::MODERATE_PERMISSION) as $staffId) {
            $this->notifications->notify(
                $staffId,
                'chat.staff_called',
                sprintf('%s appelle le staff dans le chat (%s)', $auteur, (string) $salon['name']),
                '/#chat-' . (string) $salon['slug'],
                actorId: $userId,
                subjectType: 'chat_message',
                subjectId: $messageId,
            );
        }
    }

    /**
     * @return array<string, mixed>
     * @throws NotFoundException
     */
    private function channel(string $slug): array
    {
        return $this->chat->channelBySlug($slug) ?? throw new NotFoundException();
    }

    /**
     * @param array<int, array<string, mixed>> $lignes
     * @return array<int, array<string, mixed>>
     */
    private function present(array $lignes, int $userId): array
    {
        $moderateur = $this->canModerate($userId);
        $images = $this->images?->forMessages(array_map(static fn (array $l): int => (int) $l['id'], $lignes)) ?? [];

        return array_map(static fn (array $l): array => [
            'id' => (int) $l['id'],
            'user_id' => (int) $l['user_id'],
            'author' => (string) $l['username'],
            'content' => (string) $l['content'],
            'time' => date('H:i', (int) strtotime((string) $l['created_at'])),
            'date' => date('d/m', (int) strtotime((string) $l['created_at'])),
            'staff' => (int) ($l['is_staff'] ?? 0) === 1,
            'role' => (int) ($l['is_staff'] ?? 0) === 1 ? (string) ($l['role_name'] ?? '') : '',
            'mine' => (int) $l['user_id'] === $userId,
            'can_delete' => $moderateur || (int) $l['user_id'] === $userId,
            'can_mute' => $moderateur && (int) $l['user_id'] !== $userId,
            'image' => isset($images[(int) $l['id']]) ? [
                'url' => '/chat/image/' . $images[(int) $l['id']]['filename'],
                'width' => $images[(int) $l['id']]['width'],
                'height' => $images[(int) $l['id']]['height'],
            ] : null,
        ], $lignes);
    }
}
