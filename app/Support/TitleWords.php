<?php

declare(strict_types=1);

namespace AtlasTorrent\Support;

/**
 * Recherche par mots dans un titre de release.
 *
 * Les titres s'écrivent « C.Est.La.Famille.S08E01… » : chercher la phrase
 * entière (« c'est la famille ») avec un LIKE ne retrouve jamais rien, ni les
 * points ni l'apostrophe ne s'y trouvent. On cherche donc chaque mot
 * séparément, séparateurs ignorés, et tous doivent figurer dans le titre.
 */
final class TitleWords
{
    /** Au-delà, une recherche n'est plus une recherche de titre. */
    private const MAX_WORDS = 8;

    /**
     * Les lettres isolées (le « c » de « c'est ») sont écartées : elles sont
     * dans presque tous les titres et ne départagent rien. Une recherche qui
     * n'en contient que garde les siennes.
     *
     * @return list<string>
     */
    public static function of(string $search): array
    {
        $words = preg_split('/[^\p{L}\p{N}]+/u', $search, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $longs = array_values(array_filter($words, static fn (string $word): bool => mb_strlen($word) >= 2));

        return array_slice($longs !== [] ? $longs : array_values($words), 0, self::MAX_WORDS);
    }

    /**
     * Une condition LIKE par mot, à joindre par AND. Vide si la recherche ne
     * contient aucun mot : à l'appelant de décider quoi répondre.
     *
     * @param string $column Colonne qualifiée, déjà protégée (`t`.`title`).
     * @return array{0: list<string>, 1: array<string, string>} [conditions, paramètres]
     */
    public static function conditions(string $column, string $search, string $prefix = 'word'): array
    {
        $conditions = [];
        $bindings = [];

        foreach (self::of($search) as $i => $word) {
            $conditions[] = $column . ' LIKE :' . $prefix . $i;
            $bindings[$prefix . $i] = '%' . addcslashes($word, '\\%_') . '%';
        }

        return [$conditions, $bindings];
    }
}
