<?php

declare(strict_types=1);

namespace AtlasTorrent\Services;

use AtlasTorrent\Core\Log\Logger;
use AtlasTorrent\Repositories\TorrentPublishRepository;
use AtlasTorrent\Repositories\TrackerSyncStateRepository;
use AtlasTorrent\Repositories\UserCredentialRepository;
use AtlasTorrent\Repositories\UserRepository;

/**
 * Synchronisation des comptes et torrents vers le tracker.
 *
 * Cette couche décide de l'état à propager (can_download dérivé du niveau de
 * restriction, is_active depuis l'état du compte) et ne fait jamais échouer
 * l'action web d'origine : tout échec réseau ou tracker est avalé et
 * journalisé par le client (Zero Log, aucune donnée utilisateur).
 *
 * Exception à la règle du « une fois et on oublie » : l'enregistrement d'un
 * torrent. Un torrent inconnu du tracker voit toutes ses annonces refusées,
 * auteur compris ; l'échec est donc noté sur le torrent et repris par la
 * tâche planifiée `tracker-retry` jusqu'à confirmation.
 */
final class TrackerSyncService
{
    /** Comptes poussés par requête au tracker. */
    private const TAILLE_LOT = 200;

    /** Torrents repris par passe de la tâche planifiée. */
    private const REPRISE_MAX = 100;

    /** Refus consécutifs au-delà desquels la passe s'arrête. */
    private const ECHECS_AVANT_ARRET = 3;

    public function __construct(
        private readonly TrackerClient $tracker,
        private readonly UserRepository $users,
        private readonly UserCredentialRepository $credentials,
        private readonly TorrentPublishRepository $publications,
        private readonly TrackerSyncStateRepository $syncState,
        private readonly Logger $logger,
    ) {
    }

    /**
     * Pousse l'état complet d'un compte vers le tracker.
     *
     * Appelé à l'inscription ; la passkey seule identifie le compte au tracker,
     * son pseudo et ses secrets ne quittent jamais le site.
     */
    public function syncUser(int $userId): void
    {
        $user = $this->users->findById($userId);
        $passkey = $this->credentials->passkey($userId);

        if ($user === null || $passkey === null) {
            return;
        }

        $this->safe(fn () => $this->tracker->syncUsers([[
            'user_id' => $user->id,
            'passkey' => $passkey,
            'is_active' => true,
            'can_download' => $user->canDownload(),
        ]]));
    }

    /**
     * Repousse l'intégralité des comptes et des torrents en ligne au tracker.
     *
     * Le tracker tient sa propre base : si elle est perdue ou repartie de zéro,
     * rien dans le flux normal ne la repeuple — les comptes ne sont poussés
     * qu'à l'inscription, et les torrents qu'à leur mise en ligne. Ce
     * rattrapage est le seul chemin de retour, et il est rejouable : les deux
     * appels sont des upserts.
     *
     * Les torrents refusés sont notés pour la reprise planifiée et comptés à
     * part : annoncer « poussés » ce que le tracker n'a pas accepté masquait
     * justement la panne qu'on venait réparer.
     *
     * @return array{comptes: int, torrents: int, echecs: int}
     */
    public function syncAll(): array
    {
        $comptes = 0;
        $lot = [];

        foreach ($this->users->allIds() as $userId) {
            $user = $this->users->findById($userId);
            $passkey = $this->credentials->passkey($userId);

            if ($user === null || $passkey === null) {
                continue;
            }

            $lot[] = [
                'user_id' => $user->id,
                'passkey' => $passkey,
                'is_active' => true,
                'can_download' => $user->canDownload(),
            ];
            ++$comptes;

            // Par paquets : une seule requête portant des milliers de comptes
            // dépasserait la taille de corps acceptée par le tracker.
            if (count($lot) >= self::TAILLE_LOT) {
                $this->tracker->syncUsers($lot);
                $lot = [];
            }
        }

        if ($lot !== []) {
            $this->tracker->syncUsers($lot);
        }

        $torrents = 0;
        $echecs = 0;

        foreach ($this->publications->onlineForTracker() as $torrent) {
            $this->pushTorrent($torrent) ? ++$torrents : ++$echecs;
        }

        return ['comptes' => $comptes, 'torrents' => $torrents, 'echecs' => $echecs];
    }

    /**
     * Reprend les torrents dont l'enregistrement n'a pas été confirmé.
     *
     * @return array{repris: int, echecs: int}
     */
    public function retryUnsyncedTorrents(): array
    {
        $repris = 0;
        $echecs = 0;
        $echecsDeSuite = 0;

        foreach ($this->syncState->unsynced(self::REPRISE_MAX) as $torrent) {
            if ($this->pushTorrent($torrent)) {
                ++$repris;
                $echecsDeSuite = 0;
                continue;
            }

            ++$echecs;

            // Un tracker qui refuse plusieurs fois de suite est en panne :
            // inutile d'empiler cent délais d'attente dans le cron.
            if (++$echecsDeSuite >= self::ECHECS_AVANT_ARRET) {
                break;
            }
        }

        return ['repris' => $repris, 'echecs' => $echecs];
    }

    /**
     * Torrents en ligne ou en attente que le tracker n'a pas confirmés.
     */
    public function unsyncedTorrentCount(): int
    {
        return $this->syncState->countUnsynced();
    }

    /**
     * Pousse un compte au tracker et rapporte s'il a confirmé.
     *
     * `syncUser()` avale les échecs, ce qui convient à l'inscription : un
     * tracker muet ne doit pas empêcher quelqu'un de créer son compte. Mais
     * pour une révocation de clé, avaler l'échec laisserait l'ancienne clé
     * active côté tracker tout en la remplaçant côté site — le contraire de ce
     * qu'on demandait.
     */
    public function pushUser(int $userId): bool
    {
        $user = $this->users->findById($userId);
        $passkey = $this->credentials->passkey($userId);

        if ($user === null || $passkey === null) {
            return false;
        }

        return $this->tracker->syncUsers([[
            'user_id' => $user->id,
            'passkey' => $passkey,
            'is_active' => true,
            'can_download' => $user->canDownload(),
        ]]);
    }

    /**
     * Restreint le téléchargement d'un compte (niveau >= 3).
     */
    public function restrictDownload(int $userId, bool $canDownload): void
    {
        $this->safe(fn () => $this->tracker->restrictUser($userId, $canDownload));
    }

    /**
     * Active ou désactive un compte auprès du tracker.
     */
    public function setActive(int $userId, bool $isActive): void
    {
        $this->safe(fn () => $this->tracker->activateUser($userId, $isActive));
    }

    /**
     * Enregistre un torrent publié sur le site et rapporte si le tracker a
     * confirmé.
     *
     * Ne lève jamais : un échec est journalisé et, quand le torrent est
     * identifié, noté pour la reprise planifiée.
     *
     * @param bool|null $isFreeleech Marquage posé à l'upload ; null = ne pas
     *                                modifier l'état côté tracker.
     */
    public function registerTorrent(
        string $infoHash,
        ?int $torrentId = null,
        ?bool $isFreeleech = null,
        ?bool $isPublic = null,
    ): bool {
        try {
            $ok = $this->tracker->upsertTorrent($infoHash, $torrentId, $isFreeleech, $isPublic);
        } catch (\Throwable) {
            $ok = false;
        }

        if ($torrentId === null) {
            return $ok;
        }

        try {
            if ($ok) {
                $this->syncState->markSynced($torrentId);
            } else {
                $this->syncState->markUnsynced($torrentId);
                // Niveau erreur : le client journalise l'appel en simple
                // avertissement, sous le seuil de la production. Seul
                // l'identifiant technique du torrent est noté (Zero Log).
                $this->logger->error('Torrent non enregistré au tracker, nouvel essai planifié', [
                    'torrent_id' => $torrentId,
                ]);
            }
        } catch (\Throwable $exception) {
            $this->logger->exception($exception);
        }

        return $ok;
    }

    /**
     * @param array{id: int, info_hash: string, is_freeleech: bool, is_public: bool} $torrent
     */
    private function pushTorrent(array $torrent): bool
    {
        return $this->registerTorrent(
            $torrent['info_hash'],
            $torrent['id'],
            $torrent['is_freeleech'],
            $torrent['is_public'],
        );
    }

    /**
     * Pousse les règles de comptabilisation au tracker.
     */
    public function syncPolicy(
        int $publicUploadPercent,
        bool $maintenance = false,
        int $uploadMultiplier = 100,
        ?string $multiplierUntil = null,
    ): void {
        $this->safe(fn () => $this->tracker->syncPolicy(
            $publicUploadPercent,
            $maintenance,
            $uploadMultiplier,
            $multiplierUntil,
        ));
    }

    /**
     * Pousse le freeleech personnel d'un membre au tracker.
     */
    public function syncPersonalFreeleech(int $userId, ?string $untilAt): void
    {
        $this->safe(fn () => $this->tracker->setUserFreeleech($userId, $untilAt));
    }

    /**
     * Pousse l'état de l'événement freeleech global au tracker.
     */
    public function syncFreeleechEvent(bool $active, ?string $untilAt, int $weekday): void
    {
        $this->safe(fn () => $this->tracker->syncFreeleechEvent($active, $untilAt, $weekday));
    }

    /**
     * Retire un torrent retiré du site.
     */
    public function removeTorrent(int $torrentId): void
    {
        $this->safe(fn () => $this->tracker->deleteTorrent($torrentId));
    }

    /**
     * Exécute un appel tracker sans jamais lever d'exception vers le web.
     */
    private function safe(callable $callback): void
    {
        try {
            $callback();
        } catch (\Throwable) {
            // Le client journalise déjà ; l'action web doit rester transparente.
        }
    }
}
