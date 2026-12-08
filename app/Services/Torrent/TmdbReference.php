<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Torrent;

/**
 * Lit un lien TMDB saisi à la main et en extrait l'œuvre désignée.
 *
 * La correspondance trouvée automatiquement se trompe parfois : deux films
 * portent le même titre, une release est nommée autrement que l'œuvre. Celui
 * qui publie doit pouvoir trancher en collant simplement le lien de la bonne
 * fiche, sans rien connaître des identifiants.
 *
 * Sont acceptés le lien complet (avec ou sans protocole, avec ou sans le
 * libellé qui suit l'identifiant, avec ou sans paramètres), ainsi que la
 * forme courte `movie/603`. Tout le reste est refusé : mieux vaut dire que
 * le lien n'est pas reconnu que d'enregistrer une œuvre au hasard.
 */
final class TmdbReference
{
    /**
     * @return array{id: int, type: string}|null null si rien de sûr n'a pu
     *                                           être lu.
     */
    public function parse(string $saisie): ?array
    {
        $saisie = trim($saisie);

        if ($saisie === '') {
            return null;
        }

        // L'identifiant peut être suivi d'un libellé (`603-fight-club`), et le
        // lien d'une langue ou d'une ancre, qui ne changent pas l'œuvre.
        $motif = '#^(?:https?://)?(?:www\.)?(?:themoviedb\.org/)?(movie|tv)/(\d+)(?:[-/?\#].*)?$#i';

        if (preg_match($motif, $saisie, $trouve) !== 1) {
            return null;
        }

        $id = (int) $trouve[2];

        return $id > 0 ? ['id' => $id, 'type' => strtolower($trouve[1])] : null;
    }

    /**
     * Lien de la fiche, pour réafficher ce qui est enregistré.
     *
     * @param array<string, mixed> $torrent
     */
    public function url(array $torrent): string
    {
        $type = $torrent['tmdb_type'] ?? null;
        $id = $torrent['tmdb_id'] ?? null;

        if (($type !== 'movie' && $type !== 'tv') || !is_numeric($id) || (int) $id <= 0) {
            return '';
        }

        return 'https://www.themoviedb.org/' . $type . '/' . (int) $id;
    }
}
