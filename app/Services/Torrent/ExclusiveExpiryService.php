<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Torrent;

use AtlasTorrent\Repositories\SettingRepository;
use AtlasTorrent\Repositories\TorrentRepository;
use AtlasTorrent\Services\Staff\ModerationLogService;

/**
 * Met fin à l'exclusivité d'un torrent après un délai.
 *
 * Une exclusivité est une release qu'on ne trouve que sur le site ; elle
 * alimente la vitrine de l'accueil. Au bout de `torrent.exclusive_days` jours
 * (21 par défaut, 0 pour ne jamais l'échoir), le marquage est retiré : le
 * torrent reste en ligne, il quitte seulement la vitrine et le filtre
 * « exclusivités ». Chaque fin est journalisée, donc réversible à la main.
 */
final class ExclusiveExpiryService
{
    public const SETTING = 'torrent.exclusive_days';

    public const DEFAULT_DAYS = 21;

    public function __construct(
        private readonly TorrentRepository $torrents,
        private readonly SettingRepository $settings,
        private readonly ModerationLogService $log,
    ) {
    }

    /** Nombre d'exclusivités terminées pendant cette passe. */
    public function run(int $batch = 200): int
    {
        $jours = $this->settings->integer(self::SETTING, self::DEFAULT_DAYS);

        if ($jours <= 0) {
            return 0;
        }

        $terminees = 0;

        foreach ($this->torrents->exclusivesOlderThan($jours, $batch) as $torrent) {
            if ($this->torrents->endExclusive($torrent['id'])) {
                $this->log->record(null, 'torrent.exclusive_ended', 'torrent', $torrent['id'], $torrent['title']);
                ++$terminees;
            }
        }

        return $terminees;
    }
}
