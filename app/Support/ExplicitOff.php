<?php

declare(strict_types=1);

namespace AtlasTorrent\Support;

/**
 * Réglage qu'on ne désactive que par une valeur écrite sans ambiguïté.
 *
 * Utilisé pour les protections qui doivent rester en place sur une valeur
 * illisible (« oui », « n'importe quoi ») : seul un « false », « 0 », « no »,
 * « off » ou une valeur vide les retire.
 */
final class ExplicitOff
{
    public static function is(mixed $value): bool
    {
        return in_array(strtolower(trim((string) $value)), ['0', 'false', 'no', 'off', ''], true);
    }
}
