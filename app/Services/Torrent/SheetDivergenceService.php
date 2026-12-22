<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Torrent;

use AtlasTorrent\Repositories\TorrentAttributeRepository;

/**
 * Contradictions entre le titre saisi et la fiche cochée, avant l'envoi.
 *
 * L'auteur voit l'avertissement pendant qu'il remplit le formulaire, au lieu de
 * le découvrir dans un message de correction après coup. Rien n'est bloqué :
 * la comparaison est celle de la modération (TitleSheetChecker).
 */
final class SheetDivergenceService
{
    public function __construct(
        private readonly TorrentAttributeRepository $attributes,
    ) {
    }

    /**
     * @param list<int> $valueIds Valeurs de fiche cochées dans le formulaire.
     * @return list<string> Phrases courtes, vide si rien ne se contredit.
     */
    public function mismatches(string $title, array $valueIds): array
    {
        $title = trim($title);
        $valueIds = array_values(array_filter($valueIds, static fn (int $id): bool => $id > 0));

        if ($title === '' || $valueIds === []) {
            return [];
        }

        $sheet = [];

        foreach ($this->attributes->describe($valueIds) as $group) {
            $sheet[] = [
                'group' => $group['group'],
                'values' => array_map(static fn (array $value): string => $value['name'], array_values($group['values'])),
            ];
        }

        return TitleSheetChecker::mismatches($title, $sheet);
    }

    /**
     * Identifiants de valeurs dans le champ « attributes[groupe][] » du formulaire.
     *
     * @return list<int>
     */
    public static function idsFromForm(mixed $attributes): array
    {
        if (!is_array($attributes)) {
            return [];
        }

        $ids = [];

        foreach ($attributes as $values) {
            foreach ((array) $values as $value) {
                if (is_scalar($value) && ctype_digit((string) $value)) {
                    $ids[] = (int) $value;
                }
            }
        }

        return array_values(array_unique($ids));
    }
}
