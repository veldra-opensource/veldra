<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Torrent\Suggestion;

/**
 * Lit un nom de release : en extrait une requête de recherche propre et son
 * année, et devine le type d'œuvre (nom, catégorie choisie, fichiers).
 */
final class ReleaseNameParser
{
    /**
     * Nettoie le nom d'une release pour en faire une requête de recherche.
     *
     * Les noms de release empilent des métadonnées techniques (résolution,
     * codec, source, langue, groupe de release, canaux audio, numéros de
     * version) autour du titre. Cette fonction retire tout ce qui n'est pas
     * le titre lui-même, puis détache l'année pour le paramètre dédié de TMDB.
     *
     * L'ordre des opérations compte : on efface les balises avant de
     * convertir les séparateurs en espaces, et on ne retire les nombres
     * isolés que si d'autres mots survivent (sinon « 65 » deviendrait vide).
     *
     * @param int $maxChars Longueur maximale de la requête produite.
     * @return array{0: string, 1: ?int} le titre propre et son année, le cas échéant
     */
    public function normalize(string $title, int $maxChars): array
    {
        $title = str_replace("\0", '', $title);

        // Préfixe « [ Torrent911.my ] » : le nom d'un site en tête de release,
        // jamais une partie du titre.
        $title = preg_replace('/^\s*\[[^\]]+\]\s*/', '', $title) ?? $title;

        // Extension de fichier connue à la fin — uniquement les extensions
        // reconnues, pas n'importe quel suffixe de 2-5 caractères (sinon
        // « .20054 » dans une numéro de version serait retiré).
        $exts = 'mkv|mp4|avi|mov|wmv|flv|m4v|webm|mpg|mpeg|m2ts|mp3|flac|aac|'
            . 'ogg|wav|m4a|opus|wma|alac|pdf|epub|mobi|azw3?|cbz|cbr|djvu|'
            . 'exe|msi|dmg|iso|nsp|xci|nfo|txt|jpe?g|png|webp|gif|bmp|srt|ass|ssa';
        $title = preg_replace("/\.({$exts})$/i", '', trim($title)) ?? $title;

        // Groupe de release : ce qui suit le dernier tiret (ex. -ZT, -DDLPZ,
        // -ACOOL, -CaptainHarlock76). Toujours un identifiant de groupe, jamais
        // une partie du titre.
        $title = preg_replace('/-([A-Za-z0-9]+)$/', '', $title) ?? $title;

        // Titre fait uniquement de nombres, suivi d'un marqueur d'épisode :
        // « 9.1.1.S10E01… » est la série 9-1-1. Le nettoyage ci-dessous y verrait
        // des canaux audio (« 9.1 ») et ne laisserait que le « H » de « H.264 ».
        if (preg_match('/^(\d+(?:[ ._-]\d+)*)[ ._-]s\d{1,2}(?:e\d{1,2})?\b/i', $title, $numerique) === 1) {
            return [preg_replace('/[ ._-]+/', ' ', $numerique[1]) ?? $numerique[1], null];
        }

        // « Ralph.2.0.2018 » : un « 2.0 » juste avant l'année est le numéro de
        // suite, pas des canaux audio (ceux-ci suivent l'année). Il est mis à
        // l'abri du nettoyage des canaux, puis rendu avec son point.
        $title = preg_replace('/\b(\d)\.(\d)(?=[ ._-]+(?:19|20)\d{2}\b)/', '$1~$2', $title) ?? $title;

        // Crochets n'importe où dans le nom : ils contiennent toujours des
        // métadonnées techniques ([SACD-Rip 5.1, FLAC 24bit-88,2kHz], [AMZN]),
        // jamais une partie du titre. Les préfixes de site ont déjà été retirés.
        $title = preg_replace('/\[[^\]]*\]/', ' ', $title) ?? $title;

        // Groupes entre parenthèses en fin de nom : (AXALAR), (x64) — répété
        // pour retirer plusieurs couches (ex. "...(2004) [meta]" → "...(2004)").
        do {
            $prev = $title;
            $title = preg_replace('/\s*\([^\)]*\)\s*$/', '', $title) ?? $title;
        } while ($title !== $prev);

        // Codec suivi de ses canaux : AAC2.0, DDP5.1, E-AC-3.5.1…
        // Retirer le bloc entier avant de traiter les canaux isolés.
        $title = preg_replace(
            '/\b(?:aac|ddp?|e-?ac-?3|ac-?3|dts(?:[ ._-]?hd(?:[ ._-]?ma)?)?|truehd|flac|opus)[ ._-]*[1-9][.][01]\b/i',
            ' ',
            $title,
        ) ?? $title;

        // Canaux audio : 5.1, 7.1, 2.0, 2.1, 6.1 — jamais dans un titre.
        $title = preg_replace('/\b\d\.\d\b/', ' ', $title) ?? $title;

        // Fréquences audio : 88,2kHz, 44,1kHz, 48kHz, 24bit, 16bit — avec ou
        // sans virgule, collés ou non. Jamais dans un titre.
        $title = preg_replace('/\d+[,.]?\d*\s?(?:khz|hz)\b/i', ' ', $title) ?? $title;

        // Épisode : « Chicago.Fire.S15E01.NewBlood.2012… ». Ce qui suit le
        // marqueur (titre de l'épisode, « FiNAL ») n'est pas le nom de la
        // série ; collé à la requête, il fait échouer la recherche. Son année
        // reste utile pour départager deux séries du même nom.
        $anneeApresEpisode = null;

        if (preg_match('/\bs\d{1,2}(?:e\d{1,4})?\b/i', $title, $marqueur, PREG_OFFSET_CAPTURE) === 1) {
            $avantMarqueur = substr($title, 0, $marqueur[0][1]);

            if (trim(preg_replace('/[_.,\-()\[\]{}\s]+/', ' ', $avantMarqueur) ?? '') !== '') {
                if (preg_match_all('/\b(?:19|20)\d{2}\b/', substr($title, $marqueur[0][1]), $apres) > 0) {
                    $anneeApresEpisode = (int) end($apres[0]);
                }

                $title = $avantMarqueur;
            }
        }

        // Balises de release — liste exhaustive. On utilise \b pour les
        // frontières de mot, ce qui fonctionne aussi bien avec les noms à
        // points (« Film.2024.1080p.BluRay ») qu'à espaces (« Film 1080p BluRay »).
        $tags = implode('|', [
            // Résolution
            '2160p', '1080p', '720p', '576p', '480p', '360p', '1440p',
            '4k', 'uhd', 'hd', 'sd',
            // Source vidéo
            'bluray', 'blu-?ray', 'remux', 'bdrip', 'brrip',
            'web-?dl', 'webrip', 'web-?rip', 'web',
            'hdtv', 'dvdrip', 'dvd', 'hdrip', 'cam', 'vodrip', 'vod',
            // Identifiants de streaming (Amazon, Netflix, Apple TV, Disney+, etc.)
            'amzn', 'nf', 'atvp', 'dsnp', 'pcok', 'stan', 'cr', 'hmax', 'mz', 'pmtp', 'sho',
            // Codec vidéo
            'x264', 'x265', 'h\.?26[45]', 'hevc', 'avc', 'av1', 'vp9', 'xvid', 'divx',
            // Codec audio
            'truehd', 'tru-?hd', 'dts', 'e-?ac-?3', 'ac-?3', 'aac', 'flac', 'mp3', 'opus',
            'ddp', 'dd\+?', 'atmos', 'sacd',
            // Plage dynamique
            'hdr10\+', 'hdr10', 'hdr', 'dolby', 'vision', 'dv', 'hlg', 'sdr', '10bits?', '8bits?',
            '16bits?', '24bits?', '32bits?',
            // Formats audio techniques
            'rip', 'khz', 'hz', 'kbps', 'mbps', 'vbr', 'cbr',
            // Langue
            'multi', 'french', 'truefrench', 'vostfr', 'subfrench',
            'vff', 'vf2', 'vfq', 'vfi', 'vf',
            'eng', 'fastsub', 'fansub', 'hardsub', 'softsub',
            // Modificateurs de qualité
            'hdlight', '4klight', 'light',
            // Marqueurs de release
            'repack', 'proper', 'internal', 'extended', 'criterion', 'imax',
            // « final » n'y figure pas : c'est aussi le premier mot de
            // « Final Destination ». Le « FiNAL » d'un épisode suit son
            // marqueur et part avec lui, plus haut.
            'remaster(?:ed)?', 'uncut', 'uncensored', 'complete', 'int[eé]grale',
            // Épisode / saison
            'saison', 'season',
            // Logiciels
            'x64', 'x86', 'x32', 'arm64', 'portable', 'crack', 'keygen', 'patch',
            'retail', 'pre-?activated', 'multilingual', 'setup', 'build', 'version',
            // Numéros de version
            'v\d+',
        ]);

        $title = preg_replace("/\b(?:{$tags})\b/i", ' ', $title) ?? $title;

        // Marqueurs d'épisode restants (S01E08, S02)
        $title = preg_replace('/\bs\d{1,2}e\d{1,2}\b/i', ' ', $title) ?? $title;
        $title = preg_replace('/\bs\d{1,2}\b/i', ' ', $title) ?? $title;
        $title = preg_replace('/\be\d{1,4}\b/i', ' ', $title) ?? $title;

        // Année — extraite puis retirée : TMDB l'accepte dans un paramètre dédié,
        // pas dans la requête de texte où elle fait chou blanc.
        // Une release s'écrit « Titre.Année.balises-Groupe » : tout ce qui
        // suit l'année est technique. On coupe donc à la dernière année quand
        // un titre la précède — sinon un reste comme « E Dread » (de
        // « E-AC3 » et « Dread-Team ») part dans la requête et TMDB répond
        // par une œuvre sans rapport (Soleil vert pour Green Room).
        preg_match_all('/\b(?:19|20)\d{2}\b/', $title, $annees, PREG_OFFSET_CAPTURE);
        $year = null;
        $suite = null;

        if ($annees[0] !== []) {
            [$texte, $position] = end($annees[0]);
            $year = (int) $texte;
            $avant = substr($title, 0, $position);

            if (trim(preg_replace('/[_.,\-()\[\]{}\s]+/', ' ', $avant) ?? '') !== '') {
                // Une année plus tôt dans le nom fait partie du titre (« 1917 »).
                $title = $avant;

                // Le nombre qui précède l'année est le numéro de suite
                // (« Child's.Play.3.1991 », « Rocky.4.1985 ») : il fait partie
                // du titre, contrairement aux nombres perdus ailleurs dans le nom.
                if (preg_match('/(?:^|[\s._\-])(\d~\d|\d{1,4})[\s._\-]*$/', $avant, $fin) === 1) {
                    $suite = $fin[1];
                }
            } else {
                $title = preg_replace('/\b(?:19|20)\d{2}\b/', ' ', $title) ?? $title;
            }
        }

        // Séparateurs → espaces
        $title = preg_replace('/[_.,\-()\[\]{}]+/', ' ', $title) ?? $title;

        // Nombres isolés — retirés seulement si d'autres mots survivent.
        // Sinon « 65 » (titre d'un film) deviendrait une requête vide.
        $corps = $title;

        if ($suite !== null) {
            // Le numéro de suite est mis de côté pendant le nettoyage, puis rendu.
            $corps = preg_replace('/[\s]*\b' . preg_quote($suite, '/') . '\s*$/', '', $title, 1) ?? $title;
        }

        // Un nombre en tête, suivi d'un mot, ouvre le titre (« 28 Days Later »,
        // « 12 Years a Slave ») : le retirer donnait « Days Later ».
        $debut = preg_match('/^(\d{1,4})\s+(?=\p{L})/u', $corps, $ouverture) === 1 ? $ouverture[1] . ' ' : '';
        $sansNombres = preg_replace('/\b\d+\b/', ' ', $corps) ?? $corps;
        $sansNombres = preg_replace('/\s+/', ' ', trim($sansNombres)) ?? $sansNombres;
        if ($sansNombres !== '') {
            $sansNombres = $debut . $sansNombres;
            $title = $suite !== null ? $sansNombres . ' ' . $suite : $sansNombres;
        }

        // Collapse des espaces
        $title = preg_replace('/\s+/', ' ', trim($title)) ?? $title;

        $title = str_replace('~', '.', $title);

        $year ??= $anneeApresEpisode;

        // Le nombre était le titre (« 2012.MULTi.1080p ») : on le rend à la
        // requête plutôt que de chercher un texte vide.
        if ($title === '' && $year !== null) {
            return [(string) $year, null];
        }

        return [mb_substr($title, 0, $maxChars), $year];
    }

    /**
     * Devine le type d'œuvre : la catégorie déjà choisie fait foi, l'indice
     * du contenu (extensions des fichiers) sert de repli, le nom de la
     * release en dernier ressort.
     */
    public function detectKind(string $title, ?string $categorySlug, ?string $kindHint): ?string
    {
        if ($categorySlug !== null) {
            $kind = array_search($categorySlug, SuggestionFactory::CATEGORY_SLUGS, true);

            return $kind !== false ? $kind : ($kindHint ?? $this->detectFromName($title));
        }

        return $kindHint ?? $this->detectFromName($title);
    }

    /**
     * Repli sur le nom de la release : marqueurs d'épisode et saisons orientent
     * vers les séries, extensions vers la musique et les livres, noms de
     * logiciels et plateformes de jeu vers leurs catégories, tout le reste
     * (le plus fréquent à la publication) vers les films.
     */
    private function detectFromName(string $title): ?string
    {
        // Séries : marqueurs d'épisode ou de saison
        if (preg_match('/\bs\d{1,2}e\d{1,2}\b|\bs\d{2}\b|\b(?:saison|season|complete)\b/i', $title)) {
            return 'tv';
        }

        // Logiciels : noms d'éditeurs, de produits et marqueurs de distribution
        if (preg_match('/\b(?:adobe|photoshop|lightroom|illustrator|indesign|premiere|'
            . 'after\s?effects|audition|bridge|acrobat|office|microsoft|windows|macos|linux|'
            . 'crack|keygen|patch|portable|x64|x86|pre-?activated|multilingual|retail|setup|'
            . 'install|build|version|autodesk|corel|vmware|virtualbox|nero|ccleaner|winrar|'
            . '7zip|python|java|node|npm|docker|git|steam|epic|gog|origin|uplay|'
            . 'techsmith|camtasia|snagit|defrag|oo\s?defrag|malwarebytes|avast|kaspersky|'
            . 'avira|bitdefender|reaper|fl\s?studio|ableton|cubase|logic\s?pro|'
            . 'final\s?cut|davinci|handbrake|obs|vlc|notepad\+\+|sublime|vscode|'
            . 'intellij|eclipse|netbeans|phpstorm|webstorm|pycharm|ruby|rails|'
            . 'composer|laravel|wordpress|joomla|drupal|mysql|phpmyadmin|nginx|apache|'
            . 'xampp|wamp|laragon)\b/i', $title)) {
            return 'software';
        }

        // Jeux : plateformes et marqueurs de jeu
        if (preg_match('/\b(?:ps5|ps4|ps3|ps2|psp|vita|xbox|switch|3ds|nds|wii|n64|snes|nes|'
            . 'megadrive|genesis|gamecube|dreamcast|atari|commodore|amiga|repack|dlc|update|'
            . 'rom|emu|cemu|rpcs3|ryujinx|yuzu)\b/i', $title)) {
            return 'game';
        }

        // Musique : extensions audio ou marqueurs musicaux
        if (preg_match('/\.(?:mp3|flac|m4a|ogg|wav|aac|opus|alac|wma)$/i', trim($title))) {
            return 'music';
        }
        if (preg_match('/\b(?:best\s+of|discography|greatest\s+hits|vinyl|sacd|cassette|'
            . 'bootleg|remix|acoustic|deluxe\s+edition|lp|ep|single)\b/i', $title)) {
            return 'music';
        }

        // Livres : extensions de livre
        if (preg_match('/\.(?:epub|pdf|mobi|azw3?|cbz|cbr|djvu)$/i', trim($title))) {
            return 'book';
        }

        // Défaut : film (le plus fréquent à la publication)
        return 'movie';
    }

    /**
     * Devine le type de contenu à partir des extensions de fichiers présents
     * dans le .torrent. Plus fiable que le nom seul : un dossier de 22 fichiers
     * .flac est clairement de la musique, quand le nom « Louane - Tiens mon best
     * of-G11 » ne dit rien d'évident.
     *
     * @param list<array{path: string, size: int}> $files
     */
    public function detectKindFromFiles(array $files, string $name): ?string
    {
        $extensions = [];

        foreach ($files as $file) {
            $ext = strtolower(pathinfo($file['path'], PATHINFO_EXTENSION));
            if ($ext !== '') {
                $extensions[$ext] = ($extensions[$ext] ?? 0) + 1;
            }
        }

        $video = array_sum(array_intersect_key($extensions, array_flip(
            ['mkv', 'mp4', 'avi', 'mov', 'wmv', 'flv', 'm4v', 'webm', 'mpg', 'mpeg', 'm2ts'],
        )));
        $audio = array_sum(array_intersect_key($extensions, array_flip(
            ['mp3', 'flac', 'aac', 'ogg', 'wav', 'm4a', 'opus', 'wma', 'alac'],
        )));
        $book = array_sum(array_intersect_key($extensions, array_flip(
            ['pdf', 'epub', 'mobi', 'azw', 'azw3', 'cbz', 'cbr', 'djvu'],
        )));
        $software = array_sum(array_intersect_key($extensions, array_flip(
            ['exe', 'msi', 'dmg', 'app', 'deb', 'rpm', 'apk', 'ipa', 'jar', 'bat', 'ps1', 'command', 'zip', 'rar', '7z'],
        )));
        $game = array_sum(array_intersect_key($extensions, array_flip(
            ['iso', 'nsp', 'xci', 'nca', 'wad', 'wbfs', 'cia', '3ds', 'nds', 'psp', 'pkg', 'rap', 'rpf', 'cso'],
        )));

        if ($audio > 0 && $audio >= $video && $audio >= $book) {
            return 'music';
        }
        if ($book > 0 && $book >= $video && $book >= $audio) {
            return 'book';
        }
        if ($software > 0 && $software >= $video) {
            return 'software';
        }
        if ($game > 0) {
            return 'game';
        }
        if ($video > 0) {
            if (preg_match('/\bS\d{1,2}E\d{1,2}\b|\bS\d{2}\b|\b(?:saison|season|complete)\b/i', $name)) {
                return 'tv';
            }
            return 'movie';
        }

        return null;
    }
}
