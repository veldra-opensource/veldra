<?php

declare(strict_types=1);

namespace AtlasTorrent\Controllers\Community;

use AtlasTorrent\Core\Controller;
use AtlasTorrent\Core\Exceptions\ForbiddenException;
use AtlasTorrent\Core\Exceptions\HttpException;
use AtlasTorrent\Core\Exceptions\NotFoundException;
use AtlasTorrent\Core\Http\JsonResponse;
use AtlasTorrent\Core\Http\Request;
use AtlasTorrent\Core\Http\Response;
use AtlasTorrent\Core\Session\SessionStore;
use AtlasTorrent\Core\View\View;
use AtlasTorrent\Services\AuthService;
use AtlasTorrent\Services\Community\ChatAttachmentService;
use AtlasTorrent\Services\Community\ChatModerationService;
use AtlasTorrent\Services\Community\ChatService;

/**
 * Chat global : points d'accès JSON du panneau présent en bas de chaque page.
 */
final class ChatController extends Controller
{
    public function __construct(
        View $view,
        SessionStore $session,
        private readonly AuthService $auth,
        private readonly ChatService $chat,
        private readonly ChatModerationService $moderation,
        private readonly ChatAttachmentService $images,
    ) {
        parent::__construct($view, $session);
    }

    public function channels(): Response
    {
        $userId = $this->userId();
        $fin = $this->chat->mutedUntil($userId);

        return new JsonResponse([
            'channels' => $this->chat->channels(),
            'me' => $this->auth->user()?->username ?? '',
            'can_post' => $this->chat->canPost($userId),
            'can_moderate' => $this->chat->canModerate($userId),
            'muted_until' => $fin === null ? null : date('d/m à H\hi', (int) strtotime($fin)),
            'reactions' => ChatService::REACTIONS,
            'mute_hours' => ChatModerationService::MUTE_HOURS,
            'max_length' => ChatService::MAX_LENGTH,
            'history' => ChatService::HISTORY,
        ]);
    }

    /**
     * Alerte légère : combien de nouveaux messages depuis `after`.
     */
    public function news(Request $request): Response
    {
        return $this->attempt(fn (): array => $this->chat->alerts($this->userId(), (int) $request->string('after')));
    }

    public function messages(Request $request): Response
    {
        $slug = (string) $request->route('channel');
        $visibles = array_map('intval', array_filter(explode(',', $request->string('ids'))));

        return $this->attempt(function () use ($request, $slug, $visibles): array {
            $messages = $this->chat->messages(
                $this->userId(),
                $slug,
                (int) $request->string('after'),
                (int) $request->string('before'),
            );
            $ids = [...$visibles, ...array_column($messages, 'id')];

            return [
                'messages' => $messages,
                'existing' => $this->chat->stillThere($slug, $visibles),
                'reactions' => (object) $this->chat->reactionsFor($ids, $this->userId()),
                'online' => (object) $this->chat->online($this->userId(), $slug),
            ];
        });
    }

    public function send(Request $request): Response
    {
        return $this->attempt(fn (): array => [
            'message' => $this->chat->post(
                $this->userId(),
                (string) $request->route('channel'),
                $request->string('content'),
                $request->files('image')[0] ?? null,
            ),
        ]);
    }

    /**
     * Sert une image du chat. Réservé aux membres connectés (route protégée) ;
     * le nom est vérifié contre la base, jamais utilisé tel quel comme chemin.
     */
    public function image(Request $request): Response
    {
        try {
            $path = $this->images->pathFor((string) $request->route('file'));
        } catch (NotFoundException) {
            return new Response('Image introuvable', 404);
        }

        return new Response((string) @file_get_contents($path), 200, [
            'Content-Type' => 'image/webp',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, max-age=86400',
        ]);
    }

    public function react(Request $request): Response
    {
        $id = (int) $request->route('id');

        return $this->attempt(fn (): array => [
            'id' => $id,
            'reactions' => $this->chat->react($this->userId(), $id, $request->string('emoji')),
        ]);
    }

    public function destroy(Request $request): Response
    {
        return $this->attempt(function () use ($request): array {
            $this->chat->delete($this->userId(), (int) $request->route('id'));

            return ['ok' => true];
        });
    }

    public function report(Request $request): Response
    {
        return $this->attempt(fn (): array => [
            'message' => $this->moderation->report(
                $this->userId(),
                (int) $request->route('id'),
                $request->string('reason'),
            ),
        ]);
    }

    public function mute(Request $request): Response
    {
        return $this->attempt(function () use ($request): array {
            $fin = $this->moderation->mute(
                $this->userId(),
                (int) $request->route('userId'),
                (int) $request->string('hours'),
            );

            return ['until' => date('d/m à H\hi', (int) strtotime($fin))];
        });
    }

    public function unmute(Request $request): Response
    {
        return $this->attempt(function () use ($request): array {
            $this->moderation->unmute($this->userId(), (int) $request->route('userId'));

            return ['ok' => true];
        });
    }

    /**
     * Les refus prévus deviennent des réponses JSON lisibles par le panneau,
     * plutôt que des pages d'erreur HTML qu'il ne saurait pas afficher.
     *
     * @param callable(): array<string, mixed> $action
     */
    private function attempt(callable $action): Response
    {
        try {
            return new JsonResponse($action());
        } catch (NotFoundException) {
            return new JsonResponse(['error' => 'Salon ou message introuvable.'], 404);
        } catch (ForbiddenException $refus) {
            return new JsonResponse(['error' => $refus->getMessage()], 403);
        } catch (HttpException $refus) {
            return new JsonResponse(['error' => $refus->getMessage()], $refus->status());
        }
    }

    private function userId(): int
    {
        return (int) $this->auth->id();
    }
}
