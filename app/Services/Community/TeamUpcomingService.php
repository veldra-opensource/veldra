<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Community;

use AtlasTorrent\Core\Exceptions\ForbiddenException;
use AtlasTorrent\Core\Exceptions\NotFoundException;
use AtlasTorrent\Repositories\TeamRepository;
use AtlasTorrent\Repositories\TeamUpcomingRepository;

/**
 * Annonces de sorties d'une team.
 *
 * L'annonce est lue par tout le site — c'est son but — mais n'est écrite que
 * par la team concernée : elle engage un travail que ses seuls membres
 * peuvent tenir, et une promesse faite au nom d'autrui n'engage personne.
 */
final class TeamUpcomingService
{
    /** Plafond par team : au-delà, la liste cesse d'être une annonce. */
    public const MAX_PER_TEAM = 20;

    public function __construct(
        private readonly TeamRepository $teams,
        private readonly TeamUpcomingRepository $upcoming,
    ) {
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function forTeam(int $teamId): array
    {
        return $this->upcoming->forTeam($teamId);
    }

    /**
     * @throws NotFoundException|ForbiddenException
     */
    public function add(string $slug, int $userId, string $title, ?string $note, ?string $plannedFor): void
    {
        $teamId = $this->editableTeam($slug, $userId);

        if ($this->upcoming->countForTeam($teamId) >= self::MAX_PER_TEAM) {
            throw new ForbiddenException(
                'Votre team a déjà ' . self::MAX_PER_TEAM . ' sorties annoncées : retirez-en une avant d\'en ajouter.'
            );
        }

        $this->upcoming->add($teamId, $title, $note, $plannedFor, $userId);
    }

    /**
     * @throws NotFoundException|ForbiddenException
     */
    public function remove(string $slug, int $userId, int $id): bool
    {
        return $this->upcoming->remove($this->editableTeam($slug, $userId), $id);
    }

    /**
     * Identifiant de la team, si ce membre a le droit d'y écrire.
     *
     * @throws NotFoundException|ForbiddenException
     */
    private function editableTeam(string $slug, int $userId): int
    {
        $team = $this->teams->findBySlug($slug);

        if ($team === null) {
            throw new NotFoundException();
        }

        $teamId = (int) $team['id'];

        if ($userId <= 0 || !$this->teams->isMember($teamId, $userId)) {
            throw new ForbiddenException('Seuls les membres de cette team peuvent annoncer ses sorties.');
        }

        return $teamId;
    }
}
