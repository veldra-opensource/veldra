<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Torrent;

use AtlasTorrent\Services\NotificationService;

/**
 * Prévient l'auteur d'une publication dont l'essaim est éteint.
 *
 * Sans seedeur, personne ne peut télécharger le torrent : c'est d'abord à
 * l'auteur, qui détient le fichier, de le remettre en partage. Une seule
 * notification par auteur et par passe, quel que soit le nombre de torrents
 * touchés : un membre qui en a publié des centaines ne reçoit pas des centaines
 * de messages.
 */
final class UploaderSwarmAlert
{
    private const TITRE_MAX = 50;

    private const MESSAGE_MAX = 190;

    public function __construct(
        private readonly NotificationService $notifications,
    ) {
    }

    /**
     * @param array<int, non-empty-list<array{id: int, title: string}>> $parAuteur Torrents éteints, par auteur.
     * @return int Nombre d'auteurs prévenus.
     */
    public function send(array $parAuteur): int
    {
        foreach ($parAuteur as $auteurId => $torrents) {
            $seul = count($torrents) === 1;

            $this->notifications->notify(
                $auteurId,
                SwarmRescueService::NOTIFICATION,
                self::message($torrents),
                $seul ? '/torrents/' . $torrents[0]['id'] : '/mes-envois?filtre=sans-seedeur',
                null,
                $seul ? 'torrent' : null,
                $seul ? $torrents[0]['id'] : null,
            );
        }

        return count($parAuteur);
    }

    /**
     * @param non-empty-list<array{id: int, title: string}> $torrents
     */
    public static function message(array $torrents): string
    {
        $texte = count($torrents) === 1
            ? sprintf(
                '« %s » n’a plus aucun seedeur. Relancez votre client pour la remettre en partage',
                mb_strimwidth($torrents[0]['title'], 0, self::TITRE_MAX, '…'),
            )
            : sprintf(
                '%d de vos publications n’ont plus aucun seedeur. Relancez votre client pour les remettre en partage',
                count($torrents),
            );

        return mb_strimwidth($texte . '.', 0, self::MESSAGE_MAX, '…');
    }
}
