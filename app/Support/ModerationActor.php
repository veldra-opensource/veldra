<?php

declare(strict_types=1);

namespace AtlasTorrent\Support;

/**
 * Nom à afficher pour l'auteur d'une décision du journal de modération.
 */
final class ModerationActor
{
    /** Sans auteur, une action automatique vient du site ; les autres d'un compte fermé. */
    public static function name(?string $staffName, string $action): string
    {
        if ($staffName !== null) {
            return $staffName;
        }

        return preg_match('/[._]auto_/', $action) === 1 ? 'Système' : 'compte supprimé';
    }
}
