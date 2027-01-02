<?php

declare(strict_types=1);

namespace AtlasTorrent\Controllers\Torrent;

/**
 * Message de confirmation d'une publication ou d'une modification.
 *
 * Partagé par l'envoi et la modification d'un torrent : les deux doivent
 * prévenir l'auteur de la même façon quand le tracker n'a pas confirmé.
 */
trait FlashesPublication
{
    /**
     * Confirme la publication, en prévenant l'auteur si le tracker n'a pas
     * confirmé l'enregistrement.
     *
     * Sans cet avertissement, son client affiche « torrent non enregistré » et
     * forcer la réannonce n'y change rien : rien ne lui disait que la cause
     * était côté site, ni que la reprise est automatique. Un seul message : la
     * session ne garde qu'une alerte.
     */
    private function flashPublication(string $message, bool $enregistre): void
    {
        if ($enregistre) {
            $this->flash('success', $message);

            return;
        }

        $this->flash(
            'warning',
            $message . ' Le tracker n\'a pas encore confirmé ce torrent : votre client peut afficher une erreur '
            . 'd\'annonce d\'ici là. Un nouvel essai est fait automatiquement toutes les 5 minutes, inutile de le renvoyer.',
        );
    }
}
