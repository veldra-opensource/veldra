<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Community;

use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Repositories\ContentRequestCommentRepository;
use AtlasTorrent\Repositories\ContentRequestRepository;
use AtlasTorrent\Repositories\ContentRequestVoteRepository;
use AtlasTorrent\Services\NotificationService;

/**
 * Vie sociale des demandes de contenu : votes « moi aussi » et commentaires.
 */
final class ContentRequestCommunityService
{
    public const MAX_COMMENT = 2000;

    public function __construct(
        private readonly ContentRequestRepository $requests,
        private readonly ContentRequestVoteRepository $votes,
        private readonly ContentRequestCommentRepository $comments,
        private readonly NotificationService $notifications,
        private readonly Connection $connection,
    ) {
    }

    /**
     * Pose ou retire le vote d'un membre sur une demande ouverte qui n'est
     * pas la sienne.
     *
     * @return array{voted: bool, count: int}|null null si le vote est impossible.
     */
    public function toggleVote(int $requestId, int $userId): ?array
    {
        $demande = $this->requests->find($requestId);

        if ($demande === null || (int) $demande['user_id'] === $userId) {
            return null;
        }

        return $this->connection->transaction(function () use ($requestId, $userId, $demande): ?array {
            if ($this->votes->has($requestId, $userId)) {
                $this->votes->remove($requestId, $userId);
                $voted = false;
            } elseif ($demande['status'] === 'open') {
                $this->votes->add($requestId, $userId);
                $voted = true;
            } else {
                return null;
            }

            return ['voted' => $voted, 'count' => $this->votes->refreshCount($requestId)];
        });
    }

    public function hasVoted(int $requestId, int $userId): bool
    {
        return $this->votes->has($requestId, $userId);
    }

    /** @return array<int, array<string, mixed>> */
    public function comments(int $requestId): array
    {
        return $this->comments->forRequest($requestId);
    }

    /**
     * Ajoute un commentaire et prévient l'auteur de la demande (sauf si c'est
     * lui qui commente).
     *
     * @return bool false si la demande n'existe pas ou si le texte est vide ou trop long.
     */
    public function addComment(int $requestId, int $userId, string $content): bool
    {
        $content = trim($content);
        $demande = $this->requests->find($requestId);

        if ($demande === null || $content === '' || mb_strlen($content) > self::MAX_COMMENT) {
            return false;
        }

        $id = $this->comments->add($requestId, $userId, $content);

        if ((int) $demande['user_id'] !== $userId) {
            $this->notifications->notify(
                (int) $demande['user_id'],
                'request.comment',
                'Nouveau commentaire sur votre demande « ' . $demande['title'] . ' ».',
                '/demandes/' . $requestId,
                $userId,
                'content_request_comment',
                $id,
            );
        }

        return true;
    }

    /** Supprime un commentaire : son auteur, ou le staff (`$asStaff`). */
    public function deleteComment(int $commentId, int $requestId, int $userId, bool $asStaff): bool
    {
        return $this->comments->deleteFor($commentId, $requestId, $asStaff ? null : $userId);
    }
}
