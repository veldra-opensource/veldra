<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Torrent;

use AtlasTorrent\Core\Exceptions\ForbiddenException;
use AtlasTorrent\Core\Exceptions\NotFoundException;

/**
 * « Corriger et mettre en ligne » : le titre conseillé est appliqué puis la
 * publication est validée, en un seul geste du modérateur.
 *
 * La mise en ligne n'a lieu que si le renommage a vraiment été fait : titre déjà
 * pris par un autre torrent, publication disparue ou titre changé entre-temps,
 * et rien n'est publié (le modérateur tranche à la main). Les règles de mise en
 * ligne, dont la preuve de seed, restent celles de TorrentValidationService.
 */
final class TitleAndPublishService
{
    public const PUBLISHED = 'published';
    public const TITLE_TAKEN = 'title_taken';
    public const TITLE_UNCHANGED = 'title_unchanged';
    public const GONE = 'gone';
    /** Titre corrigé mais publication refusée (seed non prouvé). */
    public const NOT_PUBLISHED = 'not_published';

    public function __construct(
        private readonly TitleCorrectionService $titles,
        private readonly TorrentValidationService $validation,
    ) {
    }

    /** @return array{status: string, detail: string|null} */
    public function run(int $torrentId, int $moderatorId): array
    {
        $titre = $this->titles->applyByModerator($torrentId, $moderatorId);

        if ($titre === TitleCorrectionService::TAKEN) {
            return ['status' => self::TITLE_TAKEN, 'detail' => null];
        }
        if ($titre === TitleCorrectionService::GONE) {
            return ['status' => self::GONE, 'detail' => null];
        }
        if ($titre !== TitleCorrectionService::APPLIED) {
            return ['status' => self::TITLE_UNCHANGED, 'detail' => null];
        }

        try {
            $this->validation->approve($torrentId, $moderatorId);
        } catch (ForbiddenException $refus) {
            return ['status' => self::NOT_PUBLISHED, 'detail' => $refus->getMessage()];
        } catch (NotFoundException) {
            return ['status' => self::GONE, 'detail' => null];
        }

        return ['status' => self::PUBLISHED, 'detail' => null];
    }
}
