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

    /** Notification envoyée à l'auteur d'une publication sans seedeur. */
    public const NOTIFICATION_UPLOADER = 'torrent.uploader_unseeded';

    public function __construct(
        private readonly TorrentRepository $torrents,
        private readonly SwarmHistoryRepository $history,
        private readonly TorrentFavoriteRepository $favorites,
        private readonly SettingRepository $settings,
        private readonly TrackerClient $tracker,
        private readonly TrackerSyncService $sync,
        private readonly NotificationService $notifications,
        private readonly ModerationLogService $log,
    ) {
    }

    /**
     * Passe le catalogue en revue et agit.
     *
     * @return array{secourus: int, leves: int, alertes: int, ignore: bool}
     */
    public function run(): array
    {
        $bilan = ['secourus' => 0, 'leves' => 0, 'alertes' => 0, 'ignore' => false];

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
        $auteurs = [];

        foreach ($catalogue as $torrent) {
            if (!isset($stats[$torrent['id']])) {
                continue;
            }

            $seeders = (int) $stats[$torrent['id']]['seeders']
                + ($torrent['is_public'] ? $torrent['public_seeders'] : 0);

            $this->rescue($torrent, $seeders, isset($enChute[$torrent['id']]), $bilan);
            $this->alert($torrent, $seeders, $bilan, $auteurs);
        }

        $this->alertUploaders($auteurs);

        return $bilan;
    }

    /**
     * Pose ou lève le freeleech automatique d'un torrent.
     *
     * @param array<string, mixed> $torrent
     * @param array{secourus: int, leves: int, alertes: int, ignore: bool} $bilan
     */
    private function rescue(array $torrent, int $seeders, bool $enChute, array &$bilan): void
    {
        if (!$this->settings->boolean('swarm.rescue_enabled', true)) {
            return;
        }

        $plancher = max(0, $this->settings->integer('swarm.rescue_max_seeders', 2));
        $enDanger = $seeders <= $plancher || $enChute;

        // Un torrent sans le moindre seedeur ne se secourt pas : le freeleech
        // n'attire personne vers un fichier que plus personne ne détient. Il
        // relève de l'alerte, pas de la prime.
        if ($seeders === 0) {
            $enDanger = false;
        }

        if ($enDanger && !$torrent['is_freeleech']) {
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
        if (!$enDanger && $torrent['freeleech_auto']
            && $this->settings->boolean('swarm.rescue_lift', true)
        ) {
            $this->applyFreeleech($torrent, false);
            ++$bilan['leves'];

            $this->log->record(
                null,
                'torrent.freeleech_auto_off',
                'torrent',
                (int) $torrent['id'],
                sprintf('« %s » — essaim rétabli (%d seedeurs)', (string) $torrent['title'], $seeders),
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
     * Prévient ceux qui suivent un torrent tombé à zéro seedeur, et note son
     * auteur pour qu'il soit prévenu en fin de passage.
     *
     * @param array<string, mixed> $torrent
     * @param array{secourus: int, leves: int, alertes: int, ignore: bool} $bilan
     * @param array<int, list<array{id: int, title: string}>> $auteurs
     */
    private function alert(array $torrent, int $seeders, array &$bilan, array &$auteurs): void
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

        // L'auteur est le premier concerné : c'est souvent lui qui a coupé son
        // client, et lui seul a sûrement encore le fichier. Un auteur
        // désengagé a rendu la main, il n'est plus sollicité.
        $auteur = ($torrent['uploader_id'] ?? null) !== null && !($torrent['uploader_retired'] ?? false)
            ? (int) $torrent['uploader_id']
            : null;

        // Il reçoit son propre avis : pas de doublon s'il suit aussi le torrent.
        $suiveurs = array_values(array_filter(
            $this->favorites->usersFollowing($id),
            static fn (int $userId): bool => $userId !== $auteur,
        ));

        // Personne à prévenir : rien à signaler, et surtout pas de trace à
        // poser — elle empêcherait une alerte le jour où quelqu'un s'y
        // intéressera enfin.
        if ($suiveurs === [] && $auteur === null) {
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

        if ($auteur !== null) {
            $auteurs[$auteur][] = ['id' => $id, 'title' => (string) $torrent['title']];
        }

        $this->torrents->markSwarmAlerted($id);
        ++$bilan['alertes'];
    }

    /**
     * Une notification par auteur et par passage, quel que soit le nombre de
     * ses publications tombées : un membre dont le client s'est arrêté
     * recevrait sinon des dizaines d'avis d'un coup pour une seule cause.
     *
     * @param array<int, list<array{id: int, title: string}>> $auteurs
     */
    private function alertUploaders(array $auteurs): void
    {
        foreach ($auteurs as $userId => $torrents) {
            $seul = count($torrents) === 1 ? $torrents[0] : null;

            $this->notifications->notify(
                $userId,
                self::NOTIFICATION_UPLOADER,
                self::uploaderMessage(array_column($torrents, 'title')),
                $seul !== null ? '/torrents/' . $seul['id'] : '/profil/' . $userId,
                null,
                $seul !== null ? 'torrent' : null,
                $seul['id'] ?? null,
            );
        }
    }

    /**
     * Texte de l'avis à l'auteur : le titre s'il n'y en a qu'un, le compte et
     * les premiers titres sinon.
     *
     * @param list<string> $titles
     */
    public static function uploaderMessage(array $titles): string
    {
        $count = count($titles);

        if ($count === 1) {
            return sprintf(
                'Votre publication « %s » n’a plus aucun seedeur : relancez votre client pour la garder en vie.',
                $titles[0],
            );
        }

        $apercu = implode(', ', array_map(
            static fn (string $title): string => '« ' . $title . ' »',
            array_slice($titles, 0, 3),
        ));

        return sprintf(
            '%d de vos publications n’ont plus aucun seedeur (%s%s) : relancez votre client pour les garder en vie.',
            $count,
            $apercu,
            $count > 3 ? '…' : '',
        );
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
