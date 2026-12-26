<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Torrent;

use AtlasTorrent\Repositories\SettingRepository;
use AtlasTorrent\Repositories\TorrentReleaseTagsRepository;
use AtlasTorrent\Repositories\TorrentRepository;
use AtlasTorrent\Services\Staff\ModerationLogService;

/**
 * Remet les titres du catalogue à la convention du site, par petits lots.
 *
 * Deux gestes : ranger ce que le titre dit déjà, et lui ajouter la langue, la
 * source et les codecs que la fiche connaît mais que le titre oublie (voir
 * TitleCompleter).
 * Le second a son propre interrupteur, `torrent.title_completion`.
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
        private readonly TitleCompleter $completer,
        private readonly TorrentReleaseTagsRepository $tags,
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

        $ids = array_map(static fn (array $ligne): int => (int) $ligne['id'], $lignes);
        $completer = $this->settings->boolean('torrent.title_completion', true);
        $fiches = $completer ? $this->tags->namesFor($ids, ['langue-audio', 'source']) : [];
        $codecs = $completer ? $this->tags->slugsFor($ids, ['codec-video', 'codec-audio']) : [];
        $corrigees = 0;

        foreach ($lignes as $ligne) {
            $id = (int) $ligne['id'];
            $titre = (string) $ligne['title'];
            $range = $this->normalizer->propose($titre);
            $complet = $this->completer->complete(
                $range ?? $titre,
                $fiches[$id]['langue-audio'] ?? [],
                $fiches[$id]['source'] ?? [],
                $codecs[$id]['codec-video'] ?? [],
                $codecs[$id]['codec-audio'] ?? [],
            );
            $propose = $complet ?? $range;

            if ($propose === null) {
                continue;
            }

            // Deux publications au meme titre deviennent indistinguables dans
            // le catalogue et la recherche : on laisse celle-ci tranquille.
            if ($this->torrents->titleTakenByOther($id, $propose)) {
                continue;
            }

            // Si quelqu'un vient de modifier ce titre, sa version l'emporte.
            if ($this->torrents->correctTitle($id, $titre, $propose)) {
                $action = $complet !== null ? 'torrent.title_completed' : 'torrent.title_normalized';
                $this->log->record(null, $action, 'torrent', $id, $titre);
                $corrigees++;
            }
        }

        $this->settings->set(self::CURSOR, (string) (int) $lignes[count($lignes) - 1]['id']);

        return ['examinees' => count($lignes), 'corrigees' => $corrigees];
    }
}
