<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Torrent;

use AtlasTorrent\Repositories\SettingRepository;
use AtlasTorrent\Repositories\TorrentRepository;
use AtlasTorrent\Services\Staff\ModerationLogService;

/**
 * Remet les titres du catalogue à la convention du site, par petits lots.
 *
 * Trois verrous, parce qu'un titre est ce par quoi un membre retrouve une
 * publication et qu'une passe automatique ne se rattrape pas :
 *
 *   - seules les catégories vidéo sont reprises : la convention décrit des
 *     résolutions et des codecs, elle n'a rien à dire d'un livre ou d'un
 *     album ;
 *   - un titre n'est corrigé que si la proposition ne perd rien de
 *     l'original (voir TitleNormalizer::safe) ;
 *   - chaque correction est journalisée avec le titre précédent, donc
 *     réversible.
 */
final class TitleNormalizationService
{
    /** Fragments de slug des catégories dont les titres suivent la convention. */
    private const VIDEO_CATEGORIES = ['film', 'serie', 'anim', 'docu', 'emission', 'spectacle', 'concert'];

    public function __construct(
        private readonly TorrentRepository $torrents,
        private readonly TitleNormalizer $normalizer,
        private readonly ModerationLogService $log,
        private readonly SettingRepository $settings,
    ) {
    }

    /** Position de la passe dans le catalogue, pour avancer d'un lot à l'autre. */
    private const CURSOR = 'torrent.title_cursor';

    /**
     * @return array{examinees: int, corrigees: int}
     */
    public function run(int $batch = 25): array
    {
        // Interrupteur : une passe automatique sur les titres doit pouvoir
        // s'arreter sans deploiement, le temps de comprendre.
        if (!$this->settings->boolean('torrent.title_normalization', true)) {
            return ['examinees' => 0, 'corrigees' => 0];
        }

        $depuis = $this->settings->integer(self::CURSOR, 0);
        $lignes = $this->torrents->activeTitlesAfter($depuis, $batch, self::VIDEO_CATEGORIES);

        // Fin du catalogue : la passe repart du debut, et ne corrigera que ce
        // qui aura ete publie entre-temps — un titre deja conforme ne bouge pas.
        if ($lignes === []) {
            $this->settings->set(self::CURSOR, '0');

            return ['examinees' => 0, 'corrigees' => 0];
        }

        $corrigees = 0;

        foreach ($lignes as $ligne) {
            $titre = (string) $ligne['title'];
            $propose = $this->normalizer->propose($titre);

            if ($propose === null) {
                continue;
            }

            // Deux publications au meme titre deviennent indistinguables dans
            // le catalogue et la recherche : on laisse celle-ci tranquille.
            if ($this->torrents->titleTakenByOther((int) $ligne['id'], $propose)) {
                continue;
            }

            // Si quelqu'un vient de modifier ce titre, sa version l'emporte.
            if ($this->torrents->correctTitle((int) $ligne['id'], $titre, $propose)) {
                $this->log->record(null, 'torrent.title_normalized', 'torrent', (int) $ligne['id'], $titre);
                $corrigees++;
            }
        }

        $this->settings->set(self::CURSOR, (string) (int) $lignes[count($lignes) - 1]['id']);

        return ['examinees' => count($lignes), 'corrigees' => $corrigees];
    }
}
