<?php

declare(strict_types=1);

namespace AtlasTorrent\Core\Text;

/**
 * Rendu Markdown minimal et sûr.
 *
 * Le HTML entrant est échappé en premier : toute balise saisie par un membre
 * devient du texte, et les balises de sortie sont uniquement celles produites
 * ici. Aucun script n'est rendu ; les seules ressources externes autorisées
 * sont les images TMDB et zupimages (SECURITY.md).
 *
 * Une présentation écrite en BBCode est d'abord traduite (BbCode).
 *
 * Sous-ensemble supporté : titres, listes, citations, code (bloc et en ligne),
 * gras, italique, barré `~~texte~~`, liens `[texte](url)` ou URL nues http(s),
 * mentions `@membre`, images `![alt](url)` et vidéos `![video](url)`.
 * Centrage et couleurs du thème : voir MarkdownStyle.
 *
 * Règles média (SECURITY.md) :
 * - une image n'est rendue que si elle pointe vers une pièce jointe du forum
 *   (`/uploads/forum/…`), vers TMDB (`https://image.tmdb.org/t/p/…`) ou vers
 *   zupimages (`https://zupimages.net/up/…`, ou son lien de visionneuse
 *   `viewer.php?id=…`, converti en lien direct) — choix assumé pour les
 *   présentations ; toute autre URL devient un simple lien ; une image tierce
 *   est chargée sans referrer ;
 * - la taille d'affichage se choisit dans l'URL : `![alt](url =640)` pour une
 *   largeur, `![alt](url =640x480)` pour les deux dimensions ;
 * - une vidéo n'est intégrée que pour les plateformes de VideoEmbed, via la
 *   syntaxe explicite `![video](url)` — sinon un lien sûr est affiché ;
 *   exception : une ligne qui ne contient qu'un lien YouTube devient le
 *   lecteur (une fois par vidéo, les suivantes restent des liens) ;
 * - les mentions ne sont transformées en lien que si elles figurent dans la
 *   liste fournie par l'appelant — une mention de membre inconnu reste du
 *   texte brut, sans lien mort.
 */
final class Markdown
{
    /** Largeur/hauteur maximale d'affichage, en pixels. */
    private const MAX_DISPLAY_SIZE = 2000;

    /** Seul hôte d'images tiers autorisé : chemin TMDB d'image, sans requête ni fragment. */
    private const TMDB_IMAGE_PATTERN = '#^https://image\.tmdb\.org/t/p/[a-z0-9]{1,12}/[A-Za-z0-9_-]{1,64}\.(?:jpg|jpeg|png|webp|svg)$#u';

    /**
     * Image zupimages : lien direct (`/up/…`) ou visionneuse (`viewer.php?id=…`).
     * Le groupe 1 porte le chemin `AA/SS/nom.ext`, seul élément repris.
     */
    private const ZUPIMAGES_PATTERN = '#^https?://(?:www\.)?zupimages\.net/(?:up/|viewer\.php\?id=)(\d{2}/\d{2}/[A-Za-z0-9_-]{1,64}\.(?:jpg|jpeg|png|gif|webp))$#Du';

    private const LINK_PATTERN = '#\[([^\]\n]+)\]\(((?:https?://)[^\s)\]]+)\)#u';
    private const IMAGE_PATTERN = '#!\[([^\]\n]*)\]\(([^\s)]+)(?:\s*=\s*(\d{1,4})(?:x(\d{1,4}))?)?\)#u';

    /** @param array<int, string> $knownUsernames Pseudos canoniques des membres mentionnables. */
    public function __construct(private readonly array $knownUsernames = [])
    {
    }

    /**
     * Rend le texte Markdown en HTML sûr.
     *
     * @param array<int, string> $knownUsernames Pseudos (forme canonique) qui deviennent des liens.
     */
    public function render(string $text, array $knownUsernames = []): string
    {
        $knownUsernames = $knownUsernames === [] ? $this->knownUsernames : $knownUsernames;

        return $this->blocks($this->escape(BbCode::toMarkdown($text)), $knownUsernames);
    }

    /**
     * Extrait les mentions d'un texte brut.
     *
     * @return array<int, string> Pseudos canoniques mentionnés.
     */
    public function mentions(string $text): array
    {
        preg_match_all('/(?:^|[\s(>])@([\p{L}\p{N}_-]{2,32})\b/u', $text, $matches);

        $names = [];

        foreach ($matches[1] ?? [] as $name) {
            $names[] = mb_strtolower($name, 'UTF-8');
        }

        return array_values(array_unique($names));
    }

    /**
     * Échappe toute balise : rien de ce que saisit un membre ne doit pouvoir
     * sortir en tant que HTML.
     */
    private function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * Découpe le texte en blocs et rend chaque bloc.
     *
     * @param array<int, string> $knownUsernames
     */
    private function blocks(string $escaped, array $knownUsernames): string
    {
        $lines = preg_split('/\R/u', $escaped) ?: [];
        $html = '';
        $embedded = [];
        $count = count($lines);

        for ($i = 0; $i < $count; ++$i) {
            $line = $lines[$i];

            // Bloc de code : collection jusqu'au délimiteur fermant.
            if ($this->startsCodeFence($line)) {
                $code = [];
                ++$i;

                for (; $i < $count; ++$i) {
                    if ($this->startsCodeFence($lines[$i])) {
                        break;
                    }

                    $code[] = $lines[$i];
                }

                $html .= '<pre class="markdown__code"><code>'
                    . ($code === [] ? '' : implode("\n", $code))
                    . "</code></pre>\n";

                continue;
            }

            // Bloc de mise en forme (centré, aligné, spoiler) : le contenu est
            // rendu comme n'importe quel texte.
            $open = MarkdownStyle::blockOpen($line);

            if ($open !== null) {
                $inner = [];
                ++$i;

                for (; $i < $count; ++$i) {
                    if (MarkdownStyle::isBlockClose($lines[$i])) {
                        break;
                    }

                    $inner[] = $lines[$i];
                }

                $html .= MarkdownStyle::wrapBlock($open, $this->blocks(implode("\n", $inner), $knownUsernames));

                continue;
            }

            // Fermeture sans ouverture : ignorée plutôt qu'affichée.
            if (MarkdownStyle::isBlockClose($line)) {
                continue;
            }

            // Citation : collection des lignes consécutives.
            if (str_starts_with($line, '&gt;')) {
                $quotes = [];
                $j = $i;

                while ($j < $count && str_starts_with($lines[$j], '&gt;')) {
                    $quotes[] = $this->inline(substr($lines[$j], 4), $knownUsernames);
                    ++$j;
                }

                $html .= '<blockquote class="markdown__quote">'
                    . implode("<br>\n", $quotes)
                    . "</blockquote>\n";
                $i = $j - 1;

                continue;
            }

            if (preg_match('/^(#{1,3})\s+(.+)$/u', $line, $m) === 1) {
                $level = strlen($m[1]);
                $html .= sprintf(
                    '<h%d class="markdown__h markdown__h--%d">%s</h%d>',
                    $level,
                    $level,
                    $this->inline($m[2], $knownUsernames),
                    $level,
                );

                continue;
            }

            if (preg_match('/^\s*---\s*$/u', $line) === 1) {
                $html .= "<hr class=\"markdown__rule\">\n";

                continue;
            }

            if (preg_match('/^[-*+]\s+(.+)$/u', $line, $m) === 1) {
                $items = [$this->inline($m[1], $knownUsernames)];
                $j = $i + 1;

                while ($j < $count && preg_match('/^[-*+]\s+(.+)$/u', $lines[$j], $im) === 1) {
                    $items[] = $this->inline($im[1], $knownUsernames);
                    ++$j;
                }

                $html .= '<ul class="markdown__list">'
                    . implode('', array_map(static fn (string $item): string => "<li>{$item}</li>", $items))
                    . "</ul>\n";
                $i = $j - 1;

                continue;
            }

            if (preg_match('/^\d+\.\s+(.+)$/u', $line, $m) === 1) {
                $items = [$this->inline($m[1], $knownUsernames)];
                $j = $i + 1;

                while ($j < $count && preg_match('/^\d+\.\s+(.+)$/u', $lines[$j], $im) === 1) {
                    $items[] = $this->inline($im[1], $knownUsernames);
                    ++$j;
                }

                $html .= '<ol class="markdown__list">'
                    . implode('', array_map(static fn (string $item): string => "<li>{$item}</li>", $items))
                    . "</ol>\n";
                $i = $j - 1;

                continue;
            }

            if (trim($line) === '') {
                continue;
            }

            $video = VideoEmbed::youtubeFromLine($line);

            if ($video !== null && !isset($embedded[$video])) {
                $embedded[$video] = true;
                $html .= $this->videoFrame($video) . "\n";

                continue;
            }

            // Paragraphe : on regroupe les lignes suivantes non vides.
            $paragraph = [$this->inline($line, $knownUsernames)];
            $j = $i + 1;

            while (
                $j < $count
                && trim($lines[$j]) !== ''
                && !$this->startsCodeFence($lines[$j])
                && MarkdownStyle::blockOpen($lines[$j]) === null
                && !MarkdownStyle::isBlockClose($lines[$j])
                && str_starts_with($lines[$j], '&gt;')
                === false
                && preg_match('/^(?:#{1,3}\s+|[-*+]\s+|\d+\.\s+|\s*---\s*$)/u', $lines[$j]) !== 1
                && VideoEmbed::youtubeFromLine($lines[$j]) === null
            ) {
                $paragraph[] = $this->inline($lines[$j], $knownUsernames);
                ++$j;
            }

            $html .= '<p class="markdown__p">' . implode("<br>\n", $paragraph) . "</p>\n";
            $i = $j - 1;
        }

        return rtrim($html);
    }

    /**
     * @param array<int, string> $knownUsernames
     */
    private function inline(string $line, array $knownUsernames): string
    {
        $protected = [];

        // Le code en ligne est isolé d'abord : rien de ce qu'il contient
        // (crochets, astérisques, chevrons) ne doit être interprété.
        $line = preg_replace_callback(
            '/`([^`\n]+)`/',
            function (array $m) use (&$protected): string {
                $index = count($protected);
                $protected[] = '<code class="markdown__inline-code">' . $m[1] . '</code>';

                return "\x1A{$index}\x1A";
            },
            $line,
        );

        // Images et vidéos : traitées avant les liens, sinon le `!` serait
        // avalé par le motif des liens.
        $line = preg_replace_callback(
            self::IMAGE_PATTERN,
            function (array $m) use (&$protected): string {
                $index = count($protected);
                $protected[] = $this->media(
                    $m[1],
                    $m[2],
                    isset($m[3]) && $m[3] !== '' ? (int) $m[3] : null,
                    isset($m[4]) && $m[4] !== '' ? (int) $m[4] : null,
                );

                return "\x1A{$index}\x1A";
            },
            $line,
        );

        // Liens markdown : schéma restreint à http(s), jamais javascript: ni
        // protocole maison.
        $line = preg_replace_callback(
            self::LINK_PATTERN,
            function (array $m) use (&$protected): string {
                $index = count($protected);
                $protected[] = $this->link($this->emphasis($this->escape($m[1])), $this->escape($m[2]));

                return "\x1A{$index}\x1A";
            },
            $line,
        );

        $line = MarkdownStyle::colorize($this->emphasis($line));

        // URL nues.
        $line = preg_replace_callback(
            '#(^|[\s(>])(https?://[^\s<]+)#u',
            function (array $m) use (&$protected): string {
                $index = count($protected);
                $protected[] = $this->link($this->escape($m[2]), $this->escape($m[2]));

                return $m[1] . "\x1A{$index}\x1A";
            },
            $line,
        );

        // Mentions : uniquement pour les membres connus, sinon simple texte.
        $line = preg_replace_callback(
            '/(^|[\s(>])@([\p{L}\p{N}_-]{2,32})\b/u',
            function (array $m) use ($knownUsernames, &$protected): string {
                $name = mb_strtolower($m[2], 'UTF-8');

                if (!in_array($name, $knownUsernames, true)) {
                    return $m[1] . '@' . $m[2];
                }

                $index = count($protected);
                $protected[] = sprintf(
                    '<a class="markdown__mention" href="/profil/pseudo/%s">@%s</a>',
                    rawurlencode($name),
                    $m[2],
                );

                return $m[1] . "\x1A{$index}\x1A";
            },
            $line,
        );

        return strtr($line, $protected === [] ? [] : array_combine(
            array_map(static fn (int $i): string => "\x1A{$i}\x1A", array_keys($protected)),
            $protected,
        ));
    }

    /**
     * Construit un lien externe sûr : ouverture dans un nouvel onglet, sans
     * transmission de l'origine (referrer no-referrer global + noreferrer).
     */
    private function link(string $label, string $url): string
    {
        return sprintf(
            '<a class="markdown__link" href="%s" target="_blank" rel="nofollow noopener noreferrer">%s</a>',
            $url,
            $label,
        );
    }

    /**
     * Rend `![alt](url)` : intégration vidéo si demandée explicitement, image
     * uniquement pour les pièces jointes du site, sinon lien sûr (ou simple
     * texte pour un URL non http(s)). La taille d'affichage, optionnelle, est
     * appliquée via les attributs width/height — jamais de style inline
     * (CLAUDE.md, CSP).
     */
    private function media(string $alt, string $url, ?int $width = null, ?int $height = null): string
    {
        // Clamp : une taille hors limites (max 4 chiffres dans la regex) est
        // plafonnée à MAX_DISPLAY_SIZE, jamais transmise telle quelle.
        $width = $width !== null ? min(max($width, 1), self::MAX_DISPLAY_SIZE) : null;
        $height = $height !== null ? min(max($height, 1), self::MAX_DISPLAY_SIZE) : null;

        // Vidéo : syntaxe explicite et plateforme connue uniquement.
        if (mb_strtolower($alt, 'UTF-8') === 'video') {
            $embed = VideoEmbed::embedUrl($url);

            if ($embed !== null) {
                return $this->videoFrame($embed);
            }

            // Plateforme inconnue : un lien reste toujours sûr.
            return $this->isHttpUrl($url)
                ? $this->link($this->escape($alt), $this->escape($url))
                : $this->escape($alt);
        }

        // Les anciens messages contiennent encore le chemin d'origine.
        $url = preg_replace('#^/uploads/messages/(?=[a-f0-9]{32}\.webp$)#D', '/messages/attachments/', $url) ?? $url;

        // Pièce jointe du site, image TMDB ou zupimages, jamais un autre
        // serveur tiers. Une visionneuse zupimages devient son lien direct.
        $isLocal = preg_match('#^/(?:uploads/forum|messages/attachments)/[a-f0-9]{32}\.webp$#D', $url) === 1;

        if (preg_match(self::ZUPIMAGES_PATTERN, $url, $zup) === 1) {
            $url = 'https://zupimages.net/up/' . $zup[1];
        }

        if ($isLocal || isset($zup[1]) || preg_match(self::TMDB_IMAGE_PATTERN, $url) === 1) {
            $size = '';
            $size .= $width !== null ? ' width="' . $width . '"' : '';
            $size .= $height !== null ? ' height="' . $height . '"' : '';

            return sprintf(
                '<img class="markdown__img" src="%s" alt="%s"%s loading="lazy" decoding="async"%s>',
                $this->escape($url),
                $this->escape($alt),
                $size,
                $isLocal ? '' : ' referrerpolicy="no-referrer"',
            );
        }

        $label = $alt !== '' ? $alt : $url;

        return $this->isHttpUrl($url)
            ? $this->link($this->escape($label), $this->escape($url))
            : $this->escape($label);
    }

    /** Gras, italique et barré, y compris dans le texte d'un lien. */
    private function emphasis(string $text): string
    {
        $text = preg_replace('/\*\*(.+?)\*\*/u', '<strong>\1</strong>', $text) ?? $text;
        $text = preg_replace('/\*([^*\n]+)\*/u', '<em>\1</em>', $text) ?? $text;

        return preg_replace('/~~(.+?)~~/u', '<del class="markdown__del">\1</del>', $text) ?? $text;
    }

    /** Lecteur intégré pour une URL déjà produite par VideoEmbed. */
    private function videoFrame(string $embedUrl): string
    {
        return sprintf(
            '<div class="markdown__video"><iframe class="markdown__video-frame" src="%s" title="Vidéo intégrée" loading="lazy" allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture" allowfullscreen referrerpolicy="no-referrer"></iframe></div>',
            $this->escape($embedUrl),
        );
    }

    private function isHttpUrl(string $url): bool
    {
        return preg_match('#^https?://#u', $url) === 1;
    }

    private function startsCodeFence(string $line): bool
    {
        return preg_match('/^```(?:\s*)$/u', $line) === 1;
    }
}
