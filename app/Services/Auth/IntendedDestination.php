<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Auth;

use AtlasTorrent\Core\Session\SessionStore;

/**
 * Page demandée avant d'être renvoyé vers la connexion.
 *
 * Quelqu'un qui suit un lien vers un torrent et tombe sur le formulaire doit
 * retrouver ce torrent une fois entré, pas l'accueil : sans cela, il faut
 * refaire le chemin, et le lien reçu ne mène nulle part.
 *
 * Partagée par toutes les façons d'entrer — mot de passe, téléphone — pour
 * qu'elles se comportent pareil.
 */
final class IntendedDestination
{
    private const KEY = 'intended';

    public function __construct(private readonly SessionStore $session)
    {
    }

    /**
     * Rend la destination et l'oublie.
     *
     * Un chemin interne, et rien d'autre : « //exemple.test » commence bien
     * par une barre oblique, mais un navigateur y lit une adresse absolue et
     * quitterait le site avec un compte fraîchement ouvert.
     */
    public function take(): string
    {
        $chemin = $this->session->get(self::KEY);
        $this->session->forget(self::KEY);

        if (!is_string($chemin)
            || !str_starts_with($chemin, '/')
            || str_starts_with($chemin, '//')
            || str_starts_with($chemin, '/connexion')
        ) {
            return '/';
        }

        return $chemin;
    }
}
