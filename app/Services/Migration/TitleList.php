<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Migration;

/**
 * Lecture d'une liste de titres voulus, une ligne « id;titre » par fiche.
 *
 * Les lignes vides et celles qui commencent par « # » sont ignorées, un BOM
 * de début de fichier aussi. Le titre est tout ce qui suit le premier « ; ».
 * Un identifiant répété, une ligne mal formée ou une liste vide sont des
 * erreurs : rien n'est appliqué sur une liste dont on n'est pas sûr.
 */
final class TitleList
{
    /**
     * @return array{titles: array<int, string>, errors: list<string>}
     */
    public static function parse(string $content): array
    {
        $titles = [];
        $errors = [];
        $content = (string) preg_replace('/^\xEF\xBB\xBF/', '', $content);

        foreach (preg_split('/\R/u', $content) ?: [] as $index => $line) {
            $line = trim($line);

            if ($line === '' || $line[0] === '#') {
                continue;
            }

            if (preg_match('/^(\d+)\s*;\s*(.+)$/u', $line, $found) !== 1) {
                $errors[] = sprintf('ligne %d : attendu « id;titre »', $index + 1);

                continue;
            }

            $id = (int) $found[1];

            if (isset($titles[$id])) {
                $errors[] = sprintf('ligne %d : identifiant %d déjà présent', $index + 1, $id);

                continue;
            }

            $titles[$id] = trim($found[2]);
        }

        if ($titles === [] && $errors === []) {
            $errors[] = 'liste vide';
        }

        return ['titles' => $titles, 'errors' => $errors];
    }
}
