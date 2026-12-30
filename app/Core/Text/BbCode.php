<?php

declare(strict_types=1);

namespace AtlasTorrent\Core\Text;

/**
 * Traduit le BBCode des présentations en Markdown du site.
 *
 * Beaucoup de teams copient une présentation écrite pour d'autres trackers,
 * en BBCode (`[img]`, `[b]`, `[color]`, `[table]`…). Le site ne rend que son
 * Markdown : sans traduction, ces présentations s'affichent en balises brutes
 * et aucune image n'apparaît.
 *
 * La sortie est du Markdown ordinaire, rendu ensuite par Markdown — mêmes
 * échappements, mêmes règles d'images et de vidéos (SECURITY.md). Ce qui n'a
 * pas d'équivalent (police, alignement à gauche ou à droite, souligné) est
 * retiré en gardant le texte ; `[center]` et les couleurs usuelles deviennent
 * le centrage et les couleurs du thème (MarkdownStyle). Les blocs de code ``` ne sont jamais touchés.
 */
final class BbCode
{
    /** Balises sans équivalent : on retire la balise, on garde le contenu. */
    private const STRIPPED = 'color|colour|font|size|center|left|right|align|justify|indent|u|sup|sub|spoiler|hide|highlight|table|tbody|thead|tr';

    /** Toute balise reconnue : sans aucune, le texte n'est pas du BBCode. */
    private const KNOWN = 'b|i|s|strike|del|url|img|quote|list|code|hr|youtube|video|td|th|' . self::STRIPPED;

    /** Gras, italique, barré : balise BBCode → marqueur Markdown. */
    private const EMPHASIS = ['b' => '**', 'i' => '*', 's' => '~~', 'strike' => '~~', 'del' => '~~'];

    /** Couleurs BBCode usuelles → couleur du thème (MarkdownStyle). Les autres sont retirées. */
    private const COLOR_MAP = [
        'red' => 'danger', 'darkred' => 'danger', 'crimson' => 'danger', 'firebrick' => 'danger',
        'orange' => 'attention', 'yellow' => 'attention', 'gold' => 'attention', 'darkorange' => 'attention',
        'green' => 'succes', 'lime' => 'succes', 'limegreen' => 'succes', 'darkgreen' => 'succes',
        'blue' => 'accent', 'royalblue' => 'accent', 'skyblue' => 'accent', 'cyan' => 'accent', 'darkblue' => 'accent',
        'gray' => 'discret', 'grey' => 'discret', 'silver' => 'discret', 'darkgray' => 'discret',
    ];

    /** Garde-fou contre une imbrication pathologique. */
    private const MAX_PASSES = 20;

    public static function toMarkdown(string $text): string
    {
        // Rien à traduire : le texte Markdown ressort tel quel.
        if (preg_match('#\[/?(?:' . self::KNOWN . ')(?:=[^\]\n]*|\s+[a-z-]+=[^\]\n]*)?\]#i', $text) !== 1) {
            return $text;
        }

        // Les présentations rédigées sous Windows arrivent en \r\n : sans
        // normalisation, les motifs ancrés en fin de ligne (titres) échouent.
        $text = str_replace(["\r\n", "\r"], "\n", $text);

        $parts = preg_split('/^(```[^\n]*\n.*?^```[ \t]*$)/msu', $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$text];

        foreach ($parts as $i => $part) {
            if ($i % 2 === 0) {
                $parts[$i] = self::convert($part);
            }
        }

        return implode('', $parts);
    }

    private static function convert(string $text): string
    {
        $text = self::code($text);
        $text = self::media($text);
        $text = self::headings($text);
        $text = self::innermost($text, 'url', static function (string $content, string $arg): string {
            $target = trim($arg, " \"'");

            if ($target === '') {
                return trim($content);
            }

            $content = trim($content);

            return $content === '' ? $target : '[' . $content . '](' . $target . ')';
        });

        foreach (self::EMPHASIS as $tag => $marker) {
            $text = self::innermost(
                $text,
                $tag,
                static fn (string $content): string => self::wrapLines($content, $marker),
            );
        }

        $text = self::innermost($text, 'quote', static function (string $content): string {
            $lines = preg_split('/\R/u', trim($content)) ?: [];

            return "\n" . implode("\n", array_map(static fn (string $l): string => '>' . $l, $lines)) . "\n";
        });

        $text = self::lists($text);

        // Une cellule ou une ligne de tableau devient un passage à la ligne :
        // pas de tableau en Markdown du site, mais le contenu reste lisible.
        $text = preg_replace('#\[/t[dh]\]|\[/tr\]#i', "\n", $text) ?? $text;
        $text = preg_replace('#\[t[dh](?:=[^\]\n]*|\s+[a-z-]+=[^\]\n]*)?\]#i', '', $text) ?? $text;
        $text = preg_replace('#\[hr\]#i', "\n---\n", $text) ?? $text;
        $text = self::blocks($text);
        $text = self::colors($text);
        $text = self::underline($text);
        $text = preg_replace('#\[/?(?:' . self::STRIPPED . ')(?:=[^\]\n]*|\s+[a-z-]+=[^\]\n]*)?\]#i', '', $text) ?? $text;

        // Les balises orphelines (fermeture sans ouverture) ne doivent pas
        // rester visibles.
        $text = preg_replace('#\[/(?:b|i|s|strike|del|url|quote|list|img|youtube|video)\]#i', '', $text) ?? $text;

        // Pas plus d'une ligne vide d'affilée : les tableaux en laissent beaucoup.
        return preg_replace('/\n{3,}/u', "\n\n", $text) ?? $text;
    }

    /**
     * `[center]`, `[left]`, `[right]` et `[spoiler]` deviennent des blocs `:::`.
     * Une balise sans sa fermeture (citée dans un message qui parle de BBCode,
     * par exemple) ne fait rien : elle est retirée plus loin avec les autres
     * balises ignorées.
     */
    private static function blocks(string $text): string
    {
        foreach (['center' => 'centre', 'left' => 'gauche', 'right' => 'droite'] as $tag => $block) {
            $text = preg_replace(
                '#\[' . $tag . '\](.*?)\[/' . $tag . '\]#is',
                "\n:::" . $block . "\n$1\n:::\n",
                $text,
            ) ?? $text;
        }

        return preg_replace_callback(
            '#\[spoiler(?:=["\']?([^\]\n]*?)["\']?)?\](.*?)\[/spoiler\]#is',
            static fn (array $m): string => rtrim("\n:::spoiler " . trim($m[1] ?? '')) . "\n" . $m[2] . "\n:::\n",
            $text,
        ) ?? $text;
    }

    /** `[u]…[/u]` (sur une ligne) devient `{souligne|…}`. */
    private static function underline(string $text): string
    {
        return preg_replace_callback(
            '#\[u\]([^\n]*?)\[/u\]#i',
            static fn (array $m): string => $m[1] === '' || preg_match('/[{}|]/', $m[1]) === 1
                ? $m[1]
                : '{souligne|' . $m[1] . '}',
            $text,
        ) ?? $text;
    }

    /**
     * `[color=red]…[/color]` devient `{danger|…}` pour les couleurs usuelles ;
     * toute autre couleur est retirée en gardant le texte (le retrait des
     * balises sans équivalent s'en charge ensuite).
     */
    private static function colors(string $text): string
    {
        return preg_replace_callback(
            '#\[colou?r=\s*["\']?([a-z]+)["\']?\s*\]([^\n]*?)\[/colou?r\]#i',
            static function (array $m): string {
                $theme = self::COLOR_MAP[strtolower($m[1])] ?? null;

                // Les accolades ou la barre du texte casseraient la syntaxe : on garde le texte seul.
                if ($theme === null || $m[2] === '' || preg_match('/[{}|]/', $m[2]) === 1) {
                    return $m[2];
                }

                return '{' . $theme . '|' . $m[2] . '}';
            },
            $text,
        ) ?? $text;
    }

    /** `[code]…[/code]` devient un bloc ``` ; son contenu n'est plus traduit. */
    private static function code(string $text): string
    {
        return preg_replace_callback(
            '#\[code\](.*?)\[/code\]#is',
            static fn (array $m): string => "\n```\n" . trim($m[1], "\r\n") . "\n```\n",
            $text,
        ) ?? $text;
    }

    /** Images et vidéos : la validation des hôtes reste celle de Markdown. */
    private static function media(string $text): string
    {
        $text = preg_replace_callback(
            '#\[img(?:=(\d{1,4})(?:x(\d{1,4}))?|\s+[a-z-]+=[^\]\n]*)?\]\s*(\S+?)\s*\[/img\]#i',
            static function (array $m): string {
                $size = '';

                if ($m[1] !== '') {
                    $size = ' =' . $m[1] . ($m[2] !== '' ? 'x' . $m[2] : '');
                } elseif (preg_match('/width="?(\d{1,4})/i', $m[0], $w) === 1) {
                    $size = ' =' . $w[1];
                }

                return '![](' . $m[3] . $size . ')';
            },
            $text,
        ) ?? $text;

        $text = preg_replace_callback(
            '#\[youtube\]\s*([A-Za-z0-9_-]{11})\s*\[/youtube\]#i',
            static fn (array $m): string => "\nhttps://www.youtube.com/watch?v=" . $m[1] . "\n",
            $text,
        ) ?? $text;

        return preg_replace_callback(
            '#\[(?:video|youtube)\]\s*(https?://\S+?)\s*\[/(?:video|youtube)\]#i',
            static fn (array $m): string => '![video](' . $m[1] . ')',
            $text,
        ) ?? $text;
    }

    /**
     * Une ligne entière en grande taille est un titre de présentation :
     * `[size=5]` et plus deviennent `##`, `[size=6]` et plus `#`.
     */
    private static function headings(string $text): string
    {
        return preg_replace_callback(
            '#^[ \t]*\[size=(\d{1,2})(?:pt|px)?\]([^\n]+?)\[/size\][ \t]*$#mi',
            static function (array $m): string {
                $size = (int) $m[1];

                if ($size < 5 || $size > 7) {
                    return $m[0];
                }

                return ($size >= 6 ? '# ' : '## ') . $m[2];
            },
            $text,
        ) ?? $text;
    }

    /**
     * Remplace une balise appariée, de l'intérieur vers l'extérieur, pour que
     * les imbrications (`[b][b]…[/b][/b]`) soient traduites correctement.
     *
     * @param callable(string, string): string $replace Reçoit le contenu et l'argument `=…`.
     */
    private static function innermost(string $text, string $tag, callable $replace): string
    {
        $pattern = '#\[' . $tag . '(?:=([^\]\n]*))?\]((?:(?!\[/?' . $tag . '(?:=[^\]\n]*)?\]).)*)\[/' . $tag . '\]#isu';

        for ($pass = 0; $pass < self::MAX_PASSES; ++$pass) {
            $next = preg_replace_callback(
                $pattern,
                static fn (array $m): string => $replace($m[2], $m[1]),
                $text,
                -1,
                $count,
            );

            if ($next === null || $count === 0) {
                break;
            }

            $text = $next;
        }

        return $text;
    }

    /**
     * Le Markdown du site met en forme ligne par ligne : un `[b]` qui couvre
     * plusieurs lignes est refermé puis rouvert sur chacune.
     */
    private static function wrapLines(string $content, string $marker): string
    {
        $lines = preg_split('/(\R)/u', $content, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];

        foreach ($lines as $i => $line) {
            if ($i % 2 === 0 && trim($line) !== '') {
                $lines[$i] = $marker . trim($line) . $marker;
            }
        }

        return implode('', $lines);
    }

    /** `[list][*]…[/list]` devient une liste `-` (ou `1.` pour `[list=1]`). */
    private static function lists(string $text): string
    {
        return self::innermost($text, 'list', static function (string $content, string $arg): string {
            $items = preg_split('#\[\*\]#', $content) ?: [];
            array_shift($items);
            $ordered = $arg !== '';
            $out = [];

            foreach ($items as $n => $item) {
                $item = trim(preg_replace('/\s*\R\s*/u', ' ', $item) ?? $item);

                if ($item !== '') {
                    $out[] = ($ordered ? ($n + 1) . '. ' : '- ') . $item;
                }
            }

            return "\n" . implode("\n", $out) . "\n";
        });
    }
}
