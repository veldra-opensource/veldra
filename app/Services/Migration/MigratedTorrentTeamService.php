<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Migration;

use AtlasTorrent\Repositories\MigratedTorrentRepository;
use AtlasTorrent\Repositories\TeamRepository;

/**
 * Rattache à une team les fiches reprises d'un membre qui n'en ont pas.
 *
 * La team se choisit à chaque lot sur la page « À compléter » ; un membre qui
 * l'a laissée vide se retrouve avec des fiches à son seul nom. L'administration
 * peut les rattacher d'un coup, à une team dont le membre fait partie.
 */
final class MigratedTorrentTeamService
{
    public const ATTACHED = 'attached';
    public const NOT_MEMBER = 'not_member';
    public const NOTHING = 'nothing';

    public function __construct(
        private readonly MigratedTorrentRepository $torrents,
        private readonly TeamRepository $teams,
    ) {
    }

    /** @return array<int, array<string, mixed>> */
    public function teamsOf(int $memberId): array
    {
        return $this->teams->forMember($memberId);
    }

    public function countWithoutTeam(int $memberId): int
    {
        return $this->torrents->countWithoutTeam($memberId);
    }

    /**
     * @return array{result: string, count: int}
     */
    public function attach(int $memberId, int $teamId): array
    {
        if ($teamId <= 0 || !$this->teams->isMember($teamId, $memberId)) {
            return ['result' => self::NOT_MEMBER, 'count' => 0];
        }

        $count = $this->torrents->attachTeam($memberId, $teamId);

        return ['result' => $count > 0 ? self::ATTACHED : self::NOTHING, 'count' => $count];
    }
}
