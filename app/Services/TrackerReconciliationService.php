<?php

declare(strict_types=1);

namespace AtlasTorrent\Services;

use AtlasTorrent\Core\Log\Logger;
use AtlasTorrent\Repositories\SettingRepository;
use AtlasTorrent\Repositories\TrackerSyncStateRepository;

/**
 * Vérifie que le tracker connaît bien les torrents du site, et réenregistre
 * ceux qu'il ne connaît pas.
 *
 * La reprise `tracker-retry` ne couvre que les échecs que le site a constatés.
 * Elle ne voit pas un tracker qui a répondu « ok » puis perdu l'information
 * (redémarrage, base restaurée, écriture perdue) : le torrent paraît
 * enregistré côté site, mais aucune annonce n'est acceptée et son auteur
 * semble ne pas seeder. Ici, c'est le tracker qui est interrogé.
 *
 * Les publications en attente sont vérifiées à chaque passe ; le catalogue en
 * ligne l'est par lots, en reprenant d'une passe à l'autre là où la
 * précédente s'est arrêtée.
 */
final class TrackerReconciliationService
{
    private const CURSOR = 'tracker.reconcile_cursor';

    /** Torrents en ligne vérifiés par passe. */
    private const LOT_EN_LIGNE = 600;

    /** Publications en attente vérifiées par passe. */
    private const LOT_EN_ATTENTE = 500;

    /** Identifiants par requête au tracker. */
    private const TAILLE_REQUETE = 150;

    public function __construct(
        private readonly TrackerClient $tracker,
        private readonly TrackerSyncService $sync,
        private readonly TrackerSyncStateRepository $torrents,
        private readonly SettingRepository $settings,
        private readonly Logger $logger,
    ) {
    }

    /**
     * @return array{verifies: int, absents: int, repris: int, injoignable: bool}
     */
    public function run(): array
    {
        $depuis = $this->settings->integer(self::CURSOR, 0);
        $enLigne = $this->torrents->activeAfter($depuis, self::LOT_EN_LIGNE);
        $enAttente = $this->torrents->pendingForReconcile(self::LOT_EN_ATTENTE);

        $bilan = ['verifies' => 0, 'absents' => 0, 'repris' => 0, 'injoignable' => false];

        foreach (array_chunk([...$enAttente, ...$enLigne], self::TAILLE_REQUETE) as $groupe) {
            $connus = $this->tracker->knownTorrentIds(array_column($groupe, 'id'));

            // Un tracker muet n'apprend rien : on s'arrête, la prochaine passe
            // reprendra. Surtout, on ne le prend pas pour « aucun torrent connu ».
            if ($connus === null) {
                $bilan['injoignable'] = true;

                break;
            }

            $bilan['verifies'] += count($groupe);

            foreach ($groupe as $torrent) {
                if (in_array($torrent['id'], $connus, true)) {
                    continue;
                }

                ++$bilan['absents'];

                if ($this->sync->registerTorrent(
                    $torrent['info_hash'],
                    $torrent['id'],
                    $torrent['is_freeleech'],
                    $torrent['is_public'],
                )) {
                    ++$bilan['repris'];
                }
            }
        }

        // La position n'avance que si le tracker a répondu : sinon le même lot
        // est repris à la prochaine passe, et aucun torrent n'est sauté. Fin du
        // catalogue : la passe suivante repart du début.
        if (!$bilan['injoignable']) {
            $this->settings->upsert(
                self::CURSOR,
                count($enLigne) < self::LOT_EN_LIGNE ? '0' : (string) $enLigne[count($enLigne) - 1]['id'],
            );
        }

        if ($bilan['absents'] > 0) {
            // Technique uniquement : des comptes, jamais de titre ni de membre.
            $this->logger->error('Torrents inconnus du tracker, réenregistrés', [
                'absents' => $bilan['absents'],
                'repris' => $bilan['repris'],
            ]);
        }

        return $bilan;
    }
}
