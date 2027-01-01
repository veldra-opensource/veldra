<?php

declare(strict_types=1);

namespace AtlasTorrent\Core\Text;

/**
 * Mise en forme limitée du Markdown du site : alignement, couleurs du thème,
 * tailles, soulignement et blocs à déplier.
 *
 * Aucune couleur, taille ni police libre : tout se choisit dans une courte
 * liste, rendue par des classes CSS liées aux variables du thème. Rien de ce
 * que saisit un membre n'arrive dans un attribut `style`.
 *
 *   {danger|texte}          texte coloré (COLORS)
 *   {grand|texte}           petit, grand ou souligne (FORMATS)
 *   {grand|{danger|texte}}  styles combinés
 *   :::centre … :::         bloc centré ; de même :::gauche et :::droite
 *   :::spoiler Titre … :::  bloc caché, à déplier
 *   :::galerie … :::        images placées côte à côte (retour à la ligne si
 *                           l'écran est étroit), une image par ligne
 *
 * Les blocs `:::` ne s'imbriquent pas : la première ligne `:::` ferme le bloc.
 * Les méthodes travaillent sur du texte déjà échappé par Markdown.
 */
final class MarkdownStyle
{
    /** Couleurs autorisées, dans l'ordre affiché par l'éditeur. */
    public const COLORS = ['accent', 'succes', 'attention', 'danger', 'discret'];

    /** Autres styles de texte, dans l'ordre affiché par l'éditeur. */
    public const FORMATS = ['petit', 'grand', 'souligne'];

    /** Libellés affichés par l'éditeur. */
    public const LABELS = [
        'accent' => 'Accent',
        'succes' => 'Succès',
        'attention' => 'Attention',
        'danger' => 'Danger',
        'discret' => 'Discret',
        'petit' => 'Petit',
        'grand' => 'Grand',
        'souligne' => 'Souligné',
    ];

    private const INLINE_PATTERN = '/\{(accent|succes|attention|danger|discret|petit|grand|souligne)\|([^{}\n]+)\}/u';

    private const ALIGNMENTS = ['centre' => 'center', 'gauche' => 'left', 'droite' => 'right'];

    private const SPOILER_TITLE_MAX = 80;

    /** Styles emboîtés au plus (couleur, taille, soulignement). */
    private const MAX_NESTING = 4;

    /**
     * Ouverture d'un bloc `:::` : renvoie son type (centre, gauche, droite,
     * galerie ou spoiler) et son titre (spoiler seulement), ou null si ce n'est pas une
     * ouverture.
     *
     * @return array{type: string, title: string}|null
     */
    public static function blockOpen(string $line): ?array
    {
        if (preg_match('/^:::\s*(centre|gauche|droite|galerie)\s*$/u', $line, $m) === 1) {
            return ['type' => $m[1], 'title' => ''];
        }

        if (preg_match('/^:::\s*spoiler(?:\s+(.*))?$/u', $line, $m) === 1) {
            $title = trim($m[1] ?? '');

            return ['type' => 'spoiler', 'title' => mb_substr($title, 0, self::SPOILER_TITLE_MAX)];
        }

        return null;
    }

    /** Ligne qui ferme un bloc `:::`. */
    public static function isBlockClose(string $line): bool
    {
        return preg_match('/^:::\s*$/u', $line) === 1;
    }

    /** Habille le contenu déjà rendu d'un bloc ouvert par blockOpen(). */
    public static function wrapBlock(array $open, string $innerHtml): string
    {
        if ($open['type'] === 'spoiler') {
            $title = $open['title'] !== '' ? $open['title'] : 'Spoiler';

            return '<details class="markdown__spoiler"><summary class="markdown__spoiler-title">'
                . $title . '</summary><div class="markdown__spoiler-body">'
                . $innerHtml . "</div></details>\n";
        }

        if ($open['type'] === 'galerie') {
            return '<div class="markdown__gallery">' . $innerHtml . "</div>\n";
        }

        return '<div class="markdown__' . self::ALIGNMENTS[$open['type']] . '">' . $innerHtml . "</div>\n";
    }

    /**
     * Remplace `{style|texte}` par un span à classe ; le texte est déjà échappé.
     *
     * Les styles s'emboîtent (`{grand|{danger|texte}}`) : on traite d'abord le
     * plus interne, puis l'enveloppe, sur quelques passes au plus.
     */
    public static function colorize(string $line): string
    {
        for ($pass = 0; $pass < self::MAX_NESTING; ++$pass) {
            $next = preg_replace_callback(
                self::INLINE_PATTERN,
                static function (array $m): string {
                    $class = in_array($m[1], self::COLORS, true)
                        ? 'markdown__color markdown__color--' . $m[1]
                        : 'markdown__fx markdown__fx--' . $m[1];

                    return '<span class="' . $class . '">' . $m[2] . '</span>';
                },
                $line,
            ) ?? $line;

            if ($next === $line) {
                break;
            }

            $line = $next;
        }

        return $line;
    }
}
