<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Torrent;

use AtlasTorrent\Repositories\SettingRepository;
use AtlasTorrent\Repositories\SwarmHistoryRepository;
use AtlasTorrent\Repositories\TorrentFavoriteRepository;
use AtlasTorrent\Repositories\TorrentRepository;
use AtlasTorrent\Services\NotificationService;
use AtlasTorrent\Services\Staff\ModerationLogService;
use AtlasTorrent\Services\TrackerClient;
use AtlasTorrent\Services\TrackerSyncService;

/**
 * Secourt les essaims en difficulté, et prévient ceux qui les suivent.
 *
 * Le catalogue signalait déjà ce qui allait mal, mais il fallait qu'un humain
 * regarde la page et agisse. Or un essaim se perd en quelques jours : à zéro
 * seedeur, il n'y a plus personne à qui offrir une prime, et le freeleech
 * n'attire plus rien puisqu'il n'y a plus rien à prendre. Agir tôt est la
 * seule façon d'agir utilement.
 *
 * Deux gestes distincts, volontairement séparés :
 *
 * - le **freeleech automatique** rend le téléchargement gratuit, donc attirant,
 *   sur les torrents qui manquent de monde ;
 * - l'**alerte** prévient ceux qui ont mis le torrent en favori qu'il est en
 *   train de disparaître — eux seuls ont peut-être encore le fichier.
 *
 * Le service ne décide d'aucun seuil : tout vient des réglages
 * d'administration.
 */
final class SwarmRescueService
{
    /** Notification envoyée quand un favori n'a plus de seedeur. */
    public const NOTIFICATION = 'torrent.swarm_dead';

    public function __construct(
        private readonly TorrentRepository $torrents,
        private readonly SwarmHistoryRepository $history,
        private readonly TorrentFavoriteRepository $favorites,
        private readonly SettingRepository $settings,
        private readonly TrackerClient $tracker,
        private readonly TrackerSyncService $sync,
        private readonly NotificationService $notifications,
        private readonly ModerationLogService $log,
        private readonly UploaderSwarmAlert $uploaderAlert,
    ) {
    }

    /**
     * Passe le catalogue en revue et agit.
     *
     * @return array{secourus: int, leves: int, alertes: int, auteurs: int, ignore: bool, hors_quota: int}
     */
    public function run(): array
    {
        $bilan = ['secourus' => 0, 'leves' => 0, 'alertes' => 0, 'auteurs' => 0, 'ignore' => false, 'hors_quota' => 0];

        $catalogue = $this->torrents->allActiveForDiagnostic();

        if ($catalogue === []) {
            return $bilan;
        }

        $stats = $this->tracker->torrentStats(array_column($catalogue, 'id'));

        // Un tracker muet renvoie un tableau vide, indiscernable d'un catalogue
        // sans aucun pair. Agir dessus poserait le freeleech partout et
        // alerterait tout le monde sur une simple panne réseau.
        if ($stats === []) {
            $bilan['ignore'] = true;

            return $bilan;
        }

        $enChute = $this->declining();
        $parAuteur = [];

        $seedeurs = [];
        $enDanger = [];
        foreach ($catalogue as $torrent) {
            if (!isset($stats[$torrent['id']])) {
                continue;
            }

            $id = (int) $torrent['id'];
            $seedeurs[$id] = (int) $stats[$id]['seeders'] + ($torrent['is_public'] ? $torrent['public_seeders'] : 0);

            if ($this->inDanger($seedeurs[$id], isset($enChute[$id]))) {
                $enDanger[$id] = $seedeurs[$id];
            }
        }

        // Le plafond s'applique à ceux qui en ont besoin : sans lui, un tracker
        // jeune verrait presque tout son catalogue passer en freeleech.
        $retenus = RescueQuota::select($enDanger, RescueQuota::limit(
            count($catalogue),
            $this->settings->integer('swarm.rescue_max_percent', 5),
        ));

        foreach ($catalogue as $torrent) {
            $id = (int) $torrent['id'];

            if (!isset($seedeurs[$id])) {
                continue;
            }

            $this->rescue($torrent, $seedeurs[$id], isset($enDanger[$id]), isset($retenus[$id]), $bilan);
            $this->alert($torrent, $seedeurs[$id], $bilan, $parAuteur);
        }

        $bilan['auteurs'] = $this->uploaderAlert->send($parAuteur);

        return $bilan;
    }

    /** Un torrent est en danger sous le plancher de seedeurs, ou en chute ; sans seedeur il relève de l'alerte. */
    private function inDanger(int $seeders, bool $enChute): bool
    {
        // Un torrent sans le moindre seedeur ne se secourt pas : le freeleech
        // n'attire personne vers un fichier que plus personne ne détient. Il
        // relève de l'alerte, pas de la prime.
        if ($seeders === 0) {
            return false;
        }

        $plancher = max(0, $this->settings->integer('swarm.rescue_max_seeders', 2));

        return $seeders <= $plancher || $enChute;
    }

    /**
     * Pose ou lève le freeleech automatique d'un torrent.
     *
     * @param array<string, mixed> $torrent
     * @param bool $enDanger Torrent en difficulté.
     * @param bool $retenu Torrent en danger gardé par le plafond de sauvetage.
     * @param array{secourus: int, leves: int, alertes: int, auteurs: int, ignore: bool, hors_quota: int} $bilan
     */
    private function rescue(array $torrent, int $seeders, bool $enDanger, bool $retenu, array &$bilan): void
    {
        if (!$this->settings->boolean('swarm.rescue_enabled', true)) {
            return;
        }

        if ($enDanger && $retenu && !$torrent['is_freeleech']) {
            $this->applyFreeleech($torrent, true);
            ++$bilan['secourus'];

            $this->log->record(
                null,
                'torrent.freeleech_auto_on',
                'torrent',
                (int) $torrent['id'],
                sprintf('« %s » — %d seedeur(s)', (string) $torrent['title'], $seeders),
            );

            return;
        }

        // Seul ce que la tâche a posé se lève tout seul : un freeleech décidé
        // par le staff ne lui appartient pas.
        if (!($enDanger && $retenu) && $torrent['freeleech_auto']
            && $this->settings->boolean('swarm.rescue_lift', true)
        ) {
            $this->applyFreeleech($torrent, false);
            ++$bilan['leves'];
            if ($enDanger) {
                ++$bilan['hors_quota'];
            }

            $this->log->record(
                null,
                'torrent.freeleech_auto_off',
                'torrent',
                (int) $torrent['id'],
                $enDanger
                    ? sprintf('« %s » — hors plafond de sauvetage (%d seedeur(s))', (string) $torrent['title'], $seeders)
                    : sprintf('« %s » — essaim rétabli (%d seedeurs)', (string) $torrent['title'], $seeders),
            );
        }
    }

    /**
     * @param array<string, mixed> $torrent
     */
    private function applyFreeleech(array $torrent, bool $actif): void
    {
        $this->torrents->setAutoFreeleech((int) $torrent['id'], $actif);

        // Le tracker décide seul à chaque annonce : sans cette poussée, le
        // freeleech serait posé sur le site et sans effet sur les ratios.
        $this->sync->registerTorrent(
            (string) $torrent['info_hash'],
            (int) $torrent['id'],
            $actif,
            (bool) $torrent['is_public'],
        );
    }

    /**
     * Prévient ceux qui suivent un torrent tombé à zéro seedeur, et son auteur.
     *
     * Les suiveurs sont prévenus tout de suite ; l'auteur est inscrit dans
     * `$parAuteur`, envoyé en une notification groupée à la fin de la passe.
     *
     * @param array<string, mixed> $torrent
     * @param array{secourus: int, leves: int, alertes: int, auteurs: int, ignore: bool, hors_quota: int} $bilan
     * @param array<int, list<array{id: int, title: string}>> $parAuteur
     */
    private function alert(array $torrent, int $seeders, array &$bilan, array &$parAuteur): void
    {
        if (!$this->settings->boolean('swarm.alert_enabled', true)) {
            return;
        }

        $id = (int) $torrent['id'];

        // L'essaim est reparti : effacer la trace, pour que la prochaine chute
        // puisse être signalée à son tour.
        if ($seeders > 0) {
            if ($torrent['swarm_alerted_at'] !== null) {
                $this->torrents->clearSwarmAlert($id);
            }

            return;
        }

        $delai = $this->settings->integer('swarm.alert_cooldown_days', 14);

        if (!TorrentRepository::alertable($torrent, $delai)) {
            return;
        }

        $suiveurs = $this->favorites->usersFollowing($id);
        $auteurId = (int) ($torrent['uploader_id'] ?? 0);
        $prevenirAuteur = $auteurId > 0 && $this->settings->boolean('swarm.alert_uploader', true);

        // Ni suiveur ni auteur à prévenir : rien à signaler, et surtout pas de
        // trace à poser — elle empêcherait une alerte le jour où quelqu'un
        // s'y intéressera enfin.
        if ($suiveurs === [] && !$prevenirAuteur) {
            return;
        }

        foreach ($suiveurs as $userId) {
            $this->notifications->notify(
                $userId,
                self::NOTIFICATION,
                sprintf('« %s » n’a plus aucun seedeur', (string) $torrent['title']),
                '/torrents/' . $id,
                null,
                'torrent',
                $id,
            );
        }

        if ($prevenirAuteur) {
            $parAuteur[$auteurId][] = ['id' => $id, 'title' => (string) $torrent['title']];
        }

        $this->torrents->markSwarmAlerted($id);
        ++$bilan['alertes'];
    }

    /**
     * Identifiants des torrents en effondrement, indexés pour la recherche.
     *
     * @return array<int, true>
     */
    private function declining(): array
    {
        $chute = max(1, $this->settings->integer('swarm.rescue_drop_percent', 60));
        $fenetre = max(2, $this->settings->integer('diagnostic.decline_days', 14));

        $index = [];

        foreach ($this->history->declining($fenetre, $chute) as $ligne) {
            $index[(int) $ligne['torrent_id']] = true;
        }

        return $index;
    }
}
