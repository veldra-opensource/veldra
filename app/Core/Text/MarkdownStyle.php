<?php

declare(strict_types=1);

namespace AtlasTorrent\Core\Text;

/**
 * Mise en forme limitée du Markdown du site : centrage et couleurs du thème.
 *
 * Aucune couleur ni police libre : la couleur se choisit dans une courte liste
 * (COLORS), rendue par des classes CSS liées aux variables du thème. Rien de
 * ce que saisit un membre n'arrive dans un attribut `style`.
 *
 *   {danger|texte}        texte coloré (accent, succes, attention, danger, discret)
 *   :::centre … :::       bloc centré (sans imbrication)
 *
 * Les méthodes travaillent sur du texte déjà échappé par Markdown.
 */
final class MarkdownStyle
{
    /** Couleurs autorisées, dans l'ordre affiché par l'éditeur. */
    public const COLORS = ['accent', 'succes', 'attention', 'danger', 'discret'];

    private const COLOR_PATTERN = '/\{(accent|succes|attention|danger|discret)\|([^{}\n]+)\}/u';

    /** Ligne qui ouvre un bloc centré. */
    public static function isCenterOpen(string $line): bool
    {
        return preg_match('/^:::\s*centre\s*$/u', $line) === 1;
    }

    /** Ligne qui ferme un bloc centré. */
    public static function isCenterClose(string $line): bool
    {
        return preg_match('/^:::\s*$/u', $line) === 1;
    }

    /** Remplace `{couleur|texte}` par un span à classe ; le texte est déjà échappé. */
    public static function colorize(string $line): string
    {
        return preg_replace(
            self::COLOR_PATTERN,
            '<span class="markdown__color markdown__color--$1">$2</span>',
            $line,
        ) ?? $line;
    }
}
