<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Community;

use AtlasTorrent\Core\Exceptions\NotFoundException;
use AtlasTorrent\Models\User;
use AtlasTorrent\Repositories\BadgeRepository;
use AtlasTorrent\Repositories\ForumPostRepository;
use AtlasTorrent\Repositories\RoleRepository;
use AtlasTorrent\Repositories\TeamRepository;
use AtlasTorrent\Repositories\TorrentRepository;
use AtlasTorrent\Repositories\UserRepository;
use AtlasTorrent\Services\PreferenceService;
use AtlasTorrent\Services\ReputationService;
use AtlasTorrent\Services\Staff\AdminUserService;

/**
 * Profil public d'un membre.
 *
 * Ce qui s'affiche est ce que le membre expose, pas ce que la base contient :
 * la préférence « Afficher mes statistiques » (SECURITY.md) coupe le partage,
 * le ratio et le temps de seed. Le reste — pseudo, rôle, ancienneté, badges,
 * réputation, teams — reste visible : c'est ce qui fait la réputation d'un
 * membre dans la communauté, et la masquer viderait le profil de son sens.
 *
 * Aucun historique de navigation, aucune adresse, aucune donnée
 * comportementale : le profil ne dit pas ce qu'un membre regarde.
 */
final class ProfileService
{
    /** Publications et messages récents affichés sur le profil. */
    private const RECENT = 6;

    public function __construct(
        private readonly UserRepository $users,
        private readonly RoleRepository $roles,
        private readonly BadgeRepository $badges,
        private readonly TeamRepository $teams,
        private readonly TorrentRepository $torrents,
        private readonly ForumPostRepository $posts,
        private readonly ReputationService $reputation,
        private readonly PreferenceService $preferences,
    ) {
    }

    /**
     * @return array<string, mixed>
     * @throws NotFoundException
     */
    public function forUsername(string $username, int $viewerId): array
    {
        return $this->build(
            $this->users->findByUsername($username) ?? throw new NotFoundException(),
            $viewerId,
        );
    }

    /**
     * @return array<string, mixed>
     * @throws NotFoundException
     */
    public function forId(int $userId, int $viewerId): array
    {
        return $this->build(
            $this->users->findById($userId) ?? throw new NotFoundException(),
            $viewerId,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function build(User $user, int $viewerId): array
    {
        $role = $this->roles->find($user->primaryRoleId);

        // Un membre voit toujours ses propres chiffres : la préférence protège
        // du regard des autres, pas du sien.
        $partageVisible = $viewerId === $user->id
            || $this->preferences->enabled($user->id, 'privacy.show_activity');

        return [
            'user' => $user,
            'role' => $role,
            'isSelf' => $viewerId === $user->id,
            // Libellés des niveaux, pour le formulaire de restriction réservé à la modération.
            'restrictionLevels' => AdminUserService::RESTRICTION_LEVELS,
            'showActivity' => $partageVisible,
            'badges' => $this->badges->forUser($user->id),
            'teams' => $this->teams->forMember($user->id),
            'reputation' => $this->reputation->summaryFor($user->id),
            'torrents' => $this->torrents->latestByUploader($user->id, self::RECENT),
            'posts' => $this->posts->latestByAuthor($user->id, self::RECENT),
        ];
    }
}
