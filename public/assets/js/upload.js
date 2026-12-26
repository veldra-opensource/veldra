/**
 * Publication d'un torrent.
 *
 * Deux aides à la saisie : les attributs de la catégorie choisie apparaissent
 * seuls, et le fichier déposé renseigne le titre.
 */

import {
    applyCategory,
    applyExternalIds,
    applyGenres,
    descriptionFrom,
    fetchSuggestions,
    importImages,
    suggestionCard,
} from './suggestions.js';
import { initTmdbPicker } from './upload-tmdb-picker.js';

// Attributs techniques détectés dans le nom de la release, disponibles pour
// pré-cocher les panneaux dès qu'une catégorie est sélectionnée.
let detectedFromFilename = null;

// Type de contenu détecté des extensions de fichiers dans le .torrent,
// transmis au serveur pour guider la recherche de correspondances.
let detectedKindHint = null;

// Correspondance entre le type détecté et le slug de catégorie du site.
const KIND_TO_SLUG = {
    movie: 'films',
    tv: 'series',
    music: 'musique',
    book: 'livres-bd',
    software: 'logiciels',
    game: 'jeux-video',
};

/**
 * Sélectionne automatiquement la catégorie correspondant au type détecté.
 * Ne fait rien si l'utilisateur a déjà choisi une catégorie, ou si le select
 * n'existe pas, ou si aucune option ne correspond.
 */
function autoSelectCategory(kind) {
    const slug = KIND_TO_SLUG[kind];
    if (slug === undefined) {
        return;
    }

    const select = document.querySelector('[data-category-select]');
    if (select === null || select.value !== '') {
        return;
    }

    const option = Array.from(select.options).find((o) => o.dataset.slug === slug);
    if (option !== undefined) {
        select.value = option.value;
        select.dispatchEvent(new Event('change', { bubbles: true }));
    }
}

/**
 * Analyse un nom de release et extrait les attributs techniques qu'il porte.
 *
 * Les noms de release suivent des conventions implicites mais très largement
 * répandues. Deux familles coexistent : les noms à points
 * (`Film.Name.2023.1080p.BluRay.x265.VOSTFR`) et les noms à espaces
 * (`Film 2023 MULTI TRUEFRENCH 1080p BluRay x265`). La fonction parcourt
 * ces motifs et renvoie les valeurs telles qu'elles apparaissent dans les
 * pastilles du formulaire, organisées par catégorie.
 *
 * @returns {Map<string, Set<string>>} catégorie → valeurs détectées
 */
function parseReleaseName(name) {
    const detected = new Map();

    /** Ajoute une valeur à une catégorie (choix multiple : accumulation). */
    const addMulti = (category, value) => {
        if (!detected.has(category)) {
            detected.set(category, new Set());
        }
        detected.get(category).add(value);
    };

    /** Ajoute une valeur à une catégorie (choix unique : premier match gagne). */
    const addSingle = (category, value) => {
        if (!detected.has(category)) {
            detected.set(category, new Set([value]));
        }
    };

    // Résolution — un seul choix possible, on prend le premier match.
    // `(?<!\d)` et `(?!\d)` remplacent `\b` pour ne pas rater les tokens
    // collés comme « HDLight1080p » ou « 4KLight2160p ».
    const resolutions = [
        [/(?<!\d)2160p(?!\d)/i, '4K / 2160p'],
        [/(?<!\d)4k(?!p|light|video|youtube|downloader)/i, '4K / 2160p'],
        [/\bultra[\.\-\s]?hd\b/i, '4K / 2160p'],
        [/(?<!\d)uhd(?!blu)/i, '4K / 2160p'],
        [/(?<!\d)1440p(?!\d)/i, '1440p'],
        [/(?<!\d)1080p(?!\d)/i, '1080p'],
        [/(?<!\d)1080i(?!\d)/i, '1080i'],
        [/(?<!\d)720p(?!\d)/i, '720p'],
        [/(?<!\d)576p(?!\d)/i, '576p'],
        [/(?<!\d)480p(?!\d)/i, '480p'],
    ];
    for (const [pattern, value] of resolutions) {
        if (pattern.test(name)) {
            addSingle('resolution', value);
            break;
        }
    }

    // Source vidéo — un seul choix.
    // « WEB » seul (sans -DL ou Rip) est mappé sur WEB-DL, le cas le plus
    // fréquent quand seul « WEB » est écrit dans un nom de release.
    const sources = [
        [/\buhd[\.\-\s]?blu[\.\-\s]?ray\b/i, 'UHD BluRay'],
        [/\bblu[\.\-\s]?ray[\.\-\s]?remux\b/i, 'BluRay Remux'],
        [/\bremux[\.\-\s]?blu[\.\-\s]?ray\b/i, 'BluRay Remux'],
        [/\buhd[\.\-\s]?remux\b/i, 'BluRay Remux'],
        [/\bblu[\.\-\s]?ray\b/i, 'BluRay'],
        [/\bbdrip\b/i, 'BDRip'],
        [/\bweb[\.\-\s]?dl\b/i, 'WEB-DL'],
        [/\bwebrip\b/i, 'WEBRip'],
        [/\bweb\b(?!-?dl|rip)/i, 'WEB-DL'],
        [/\bhdtv\b/i, 'HDTV'],
        [/\bdvdrip\b/i, 'DVDRip'],
        [/\bdvd\b/i, 'DVD'],
        [/\bhdrip\b/i, 'HDRip'],
    ];
    for (const [pattern, value] of sources) {
        if (pattern.test(name)) {
            addSingle('source', value);
            break;
        }
    }

    // Codec vidéo — un seul choix.
    const codecsVideo = [
        [/\bx265\b/i, 'x265 / HEVC'],
        [/\bh[\.\-\s]?265\b/i, 'x265 / HEVC'],
        [/\bhevc\b/i, 'x265 / HEVC'],
        [/\bx264\b/i, 'x264 / H.264'],
        [/\bh[\.\-\s]?264\b/i, 'x264 / H.264'],
        [/\bavc\b/i, 'x264 / H.264'],
        [/\bav1\b/i, 'AV1'],
        [/\bvp9\b/i, 'VP9'],
        [/\bxvid\b/i, 'XviD'],
    ];
    for (const [pattern, value] of codecsVideo) {
        if (pattern.test(name)) {
            addSingle('codec_video', value);
            break;
        }
    }

    // Codec audio — plusieurs choix possibles.
    // Les motifs spécifiques (DTS-HD MA, DTS-X, E-AC3, DD+) sont testés
    // avant les génériques (DTS, AC3, DD) pour éviter les doublons : on
    // retire les génériques si un spécifique a déjà matché.
    const codecsAudio = [
        [/\btruehd[\.\-\s]?atmos\b/i, 'Dolby TrueHD Atmos'],
        [/\btru[\.\-\s]?hd[\.\-\s]?atmos\b/i, 'Dolby TrueHD Atmos'],
        [/\btruehd\b/i, 'Dolby TrueHD Atmos'],
        [/\btru[\.\-\s]?hd\b/i, 'Dolby TrueHD Atmos'],
        [/\bdts[\.\-\s]?hd[\.\-\s]?ma\b/i, 'DTS-HD MA'],
        [/\bdts[\.\-\s]?x\b/i, 'DTS-X'],
        [/\be[\.\-\s]?ac3\b/i, 'E-AC3 / DD+'],
        [/\bdd[\.\-\s]?\+/i, 'E-AC3 / DD+'],
        [/\bac3\b/i, 'AC3 / DD'],
        [/\bdd\b(?![\.\-\s]?\+)/i, 'AC3 / DD'],
        [/\bdts\b(?![\.\-\s]?(?:hd|x|ma))/i, 'DTS'],
        [/\bflac\b/i, 'FLAC'],
        [/\baac\b/i, 'AAC'],
        [/\bopus\b/i, 'Opus'],
        [/\bmp3\b/i, 'MP3'],
    ];
    for (const [pattern, value] of codecsAudio) {
        if (pattern.test(name)) {
            addMulti('codec_audio', value);
        }
    }

    // Plage dynamique — plusieurs choix possibles (HDR10 + Dolby Vision, etc.).
    // « DV » est l'abréviation courante de Dolby Vision dans les noms de release ;
    // le negative lookahead évite de matcher DVD, DVRip, DVP, etc.
    const dynamics = [
        [/\bdolby[\.\-\s]?vision\b/i, 'Dolby Vision'],
        [/(?<![\w])dv(?!d|r|p|c|s)/i, 'Dolby Vision'],
        [/\bhdr10\+\b/i, 'HDR10+'],
        [/\bhdr10\b/i, 'HDR10'],
        [/\bhdr\b/i, 'HDR10'],
        [/\bhlg\b/i, 'HLG'],
        [/\bsdr\b/i, 'SDR'],
    ];
    for (const [pattern, value] of dynamics) {
        if (pattern.test(name)) {
            addMulti('dynamic_range', value);
        }
    }

    // Langue audio — plusieurs choix possibles.
    const languages = [
        [/\bvostfr\b/i, 'VOSTFR'],
        [/\bsubfrench\b/i, 'VOSTFR'],
        [/\btruefrench\b/i, 'VFF (France)'],
        [/\bvff\b/i, 'VFF (France)'],
        [/\bvf2\b/i, 'VFF (France)'],
        [/\bfrench\b/i, 'VFF (France)'],
        [/\bvfq\b/i, 'VFQ (Québec)'],
        [/\bquebec\b/i, 'VFQ (Québec)'],
        [/\bvfi\b/i, 'VFI'],
        [/\bmulti\b/i, 'MULTi'],
    ];
    for (const [pattern, value] of languages) {
        if (pattern.test(name)) {
            addMulti('language', value);
        }
    }

    // Sous-titres — VOSTFR implique des sous-titres français.
    if (/\bvostfr\b/i.test(name) || /\bsubfrench\b/i.test(name)) {
        addMulti('subtitle', 'Français');
    }

    // Édition — plusieurs choix possibles.
    const editions = [
        [/\bdirector[\.\-\s]?s[\.\-\s]?cut\b/i, 'Director’s Cut'],
        [/\bextended\b/i, 'Version longue'],
        [/\bremaster/i, 'Remasterisé'],
        [/\bimax\b/i, 'IMAX'],
        [/\buncut\b/i, 'Non censuré'],
        [/\buncensored\b/i, 'Non censuré'],
        [/\bcomplete\b/i, 'Coffret / Intégrale'],
        [/\bint[ée]grale\b/i, 'Coffret / Intégrale'],
    ];
    for (const [pattern, value] of editions) {
        if (pattern.test(name)) {
            addMulti('edition', value);
        }
    }

    // Décennie — déduite d'une année présente dans le nom.
    const yearMatch = name.match(/(?<!\d)(19\d{2}|20\d{2})(?!\d)/);
    if (yearMatch !== null) {
        const year = parseInt(yearMatch[1], 10);
        const decade = Math.floor(year / 10) * 10;
        addSingle('decade', `${decade}s`);
    }

    // Formats musicaux — un seul choix.
    const musicFormats = [
        [/\bflac\b/i, 'FLAC'],
        [/\balac\b/i, 'ALAC'],
        [/\bwav\b/i, 'WAV'],
        [/\baiff\b/i, 'AIFF'],
        [/\bmp3\b/i, 'MP3'],
        [/\baac\b/i, 'AAC'],
        [/\bopus\b/i, 'Opus'],
        [/\bdsd\b/i, 'DSD'],
    ];
    for (const [pattern, value] of musicFormats) {
        if (pattern.test(name)) {
            addSingle('music_format', value);
            break;
        }
    }

    // Qualité musicale.
    if (/\b24[\.\-\s]?bit\b/i.test(name)) {
        addSingle('music_quality', 'Hi-Res 24 bits');
    } else if (/\b16[\.\-\s]?bit\b/i.test(name)) {
        addSingle('music_quality', 'Lossless 16 bits');
    } else if (/\b320\s*kbps\b/i.test(name)) {
        addSingle('music_quality', '320 kbps');
    } else if (/\bv0\b/i.test(name)) {
        addSingle('music_quality', 'V0 (VBR)');
    } else if (/\bv2\b/i.test(name)) {
        addSingle('music_quality', 'V2 (VBR)');
    }

    // Source musicale.
    const musicSources = [
        [/\bvinyl\b/i, 'Vinyle'],
        [/\bsacd\b/i, 'SACD'],
        [/\bcassette\b/i, 'Cassette'],
        [/\bradio\b/i, 'Radio'],
    ];
    for (const [pattern, value] of musicSources) {
        if (pattern.test(name)) {
            addSingle('music_source', value);
            break;
        }
    }

    // Formats de livres — un seul choix.
    const bookFormats = [
        [/\bepub\b/i, 'EPUB'],
        [/\bpdf\b/i, 'PDF'],
        [/\bcbz\b/i, 'CBZ / CBR'],
        [/\bcbr\b/i, 'CBZ / CBR'],
        [/\bmobi\b/i, 'MOBI / AZW3'],
        [/\bazw3\b/i, 'MOBI / AZW3'],
        [/\bdjvu\b/i, 'DJVU'],
    ];
    for (const [pattern, value] of bookFormats) {
        if (pattern.test(name)) {
            addSingle('book_format', value);
            break;
        }
    }

    // Plateformes de jeux — un seul choix.
    const platforms = [
        [/\bps5\b/i, 'PlayStation 5'],
        [/\bps4\b/i, 'PlayStation 4'],
        [/\bps3\b/i, 'PlayStation 3'],
        [/\bps2\b/i, 'PlayStation 2'],
        [/\bpsp\b/i, 'PSP'],
        [/\bvita\b/i, 'PS Vita'],
        [/\bxbox[\.\-\s]?series\b/i, 'Xbox Series'],
        [/\bxbox[\.\-\s]?one\b/i, 'Xbox One'],
        [/\bxbox[\.\-\s]?360\b/i, 'Xbox 360'],
        [/\bswitch\b/i, 'Nintendo Switch'],
        [/\b3ds\b/i, 'Nintendo 3DS'],
        [/\bnds\b/i, 'Nintendo DS'],
        [/\bwii[\.\-\s]?u\b/i, 'Wii U'],
        [/\bwii\b/i, 'Wii'],
        [/\bn64\b/i, 'Nintendo 64'],
        [/\bsnes\b/i, 'Super Nintendo'],
        [/\bnes\b/i, 'NES'],
        [/\bmegadrive\b/i, 'Mega Drive'],
        [/\bandroid\b/i, 'Android'],
    ];
    for (const [pattern, value] of platforms) {
        if (pattern.test(name)) {
            addSingle('platform', value);
            break;
        }
    }

    // Contenu de jeu.
    if (/\brepack\b/i.test(name)) addMulti('game_content', 'Repack');
    if (/\bdlc\b/i.test(name)) addMulti('game_content', 'DLC / Extension');
    if (/\bupdate\b/i.test(name)) addMulti('game_content', 'Mise à jour');
    if (/\brom\b/i.test(name)) addMulti('game_content', 'ROM');
    if (/\bdemo\b/i.test(name)) addMulti('game_content', 'Démo');
    if (/\bbeta\b/i.test(name)) addMulti('game_content', 'Bêta');

    // Systèmes d'exploitation (logiciels).
    if (/\bwindows\b/i.test(name)) addMulti('os', 'Windows');
    if (/\bmacos\b/i.test(name) || /\bmac[\.\-\s]?os\b/i.test(name)) addMulti('os', 'macOS');
    if (/\blinux\b/i.test(name)) addMulti('os', 'Linux');
    if (/\bios\b/i.test(name)) addMulti('os', 'iOS');

    return detected;
}

/**
 * Fusionne les attributs détectés dans le nom du torrent et dans les fichiers
 * qu'il contient. Les fichiers internes priment : si un fichier dit « WEBRip »
 * et le nom du torrent dit « WEB », c'est « WEBRip » qui gagne.
 *
 * - Choix unique (source, résolution, codec vidéo…) : le fichier interne
 *   remplace la détection du nom du torrent.
 * - Choix multiple (langue, codec audio, plage dynamique…) : les valeurs du
 *   nom du torrent et des fichiers s'accumulent sans doublon.
 *
 * @param {Map<string, Set<string>>} fromTorrent Nom du torrent
 * @param {Map<string, Set<string>>} fromFiles Fichiers internes (prioritaires)
 * @returns {Map<string, Set<string>>} catégories fusionnées
 */
function mergeDetected(fromTorrent, fromFiles) {
    // Catégories en choix multiple : les valeurs s'accumulent.
    const multi = new Set([
        'codec_audio', 'dynamic_range', 'language', 'subtitle',
        'edition', 'game_content', 'os',
    ]);

    const merged = new Map(fromTorrent);

    for (const [category, fileValues] of fromFiles) {
        if (multi.has(category)) {
            // Accumulation : on ajoute les valeurs des fichiers à celles du torrent.
            if (!merged.has(category)) {
                merged.set(category, new Set());
            }
            for (const v of fileValues) {
                merged.get(category).add(v);
            }
        } else {
            // Choix unique : le fichier remplace le torrent.
            merged.set(category, fileValues);
        }
    }

    return merged;
}

/**
 * Aplatit un Map de catégories en un Set de valeurs pour applyDetectedAttributes.
 *
 * @param {Map<string, Set<string>>} detected
 * @returns {Set<string>}
 */
function flattenDetected(detected) {
    const flat = new Set();
    for (const values of detected.values()) {
        for (const v of values) {
            flat.add(v);
        }
    }
    return flat;
}

/**
 * Déduit la source vidéo quand aucune n'a été détectée explicitement.
 *
 * Aucun nom de release ne dit toujours ce qu'il est : « Film.2024.1080p.x265 »
 * ne porte ni BluRay, ni WEB, ni HDTV. Mais le codec audio, la taille du fichier
 * et la plage dynamique laissent des traces — un TrueHD ne se trouve que sur
 * un BluRay, un E-AC3 sur du WEB-DL, un XviD sur un DVDRip.
 *
 * @param {Map<string, Set<string>>} detected Attributs déjà détectés
 * @param {number} sizeInBytes Taille totale du torrent en octets
 * @returns {string|null} Source déduite, ou null si rien ne permet de conclure
 */
function inferSource(detected, sizeInBytes) {
    const sizeGB = sizeInBytes / (1024 * 1024 * 1024);

    // Rassemble toutes les valeurs détectées dans un Set plat pour recherche.
    const all = flattenDetected(detected);

    // Codec vidéo ancien → DVDRip (XviD n'est plus utilisé ailleurs)
    if (all.has('XviD')) {
        return 'DVDRip';
    }

    // Codecs audio lossless → BluRay (TrueHD, DTS-HD MA, DTS-X quasiment
    // jamais sur du WEB — trop de bande passante pour le streaming).
    if (all.has('Dolby TrueHD Atmos') || all.has('DTS-HD MA') || all.has('DTS-X')) {
        if (all.has('4K / 2160p') && sizeGB > 40) {
            return 'UHD BluRay';
        }
        if (all.has('4K / 2160p')) {
            return 'BluRay';
        }
        if (sizeGB > 25) {
            return 'BluRay Remux';
        }
        return 'BluRay';
    }

    // E-AC3 / DD+ → WEB-DL (Netflix, Amazon, Apple TV+ utilisent ce format)
    if (all.has('E-AC3 / DD+')) {
        return 'WEB-DL';
    }

    // Dolby Vision + HDR10 ensemble → souvent WEB-DL (Apple TV+, VUDU)
    if (all.has('Dolby Vision') && all.has('HDR10')) {
        return 'WEB-DL';
    }

    // AAC seul (sans AC3 ni DTS) → WEBRip (ré-encodes utilisent souvent AAC)
    if (all.has('AAC') && !all.has('AC3 / DD') && !all.has('DTS')) {
        return 'WEBRip';
    }

    // Déduction par taille + résolution (dernier recours)
    if (all.has('4K / 2160p')) {
        if (sizeGB > 40) return 'UHD BluRay';
        if (sizeGB > 15) return 'WEB-DL';
        return 'WEBRip';
    }

    if (all.has('1080p')) {
        if (sizeGB > 25) return 'BluRay Remux';
        if (sizeGB > 8) return 'BluRay';
        if (sizeGB > 3) return 'WEB-DL';
        return 'WEBRip';
    }

    if (all.has('720p')) {
        if (sizeGB > 4) return 'BluRay';
        if (sizeGB > 1.5) return 'WEB-DL';
        return 'WEBRip';
    }

    return null;
}

/**
 * Coche, dans le panneau visible, les pastilles dont le texte correspond à
 * un attribut détecté dans le nom de la release.
 *
 * Le rapprochement se fait par texte exact et insensible à la casse : chaque
 * pastille du panneau est comparée à l'ensemble des valeurs détectées. Les
 * groupes en choix unique (radio) ne cochent que la dernière correspondance —
 * le navigateur décoche automatiquement les autres. Les groupes en choix
 * multiple (checkbox) cochent toutes les correspondances.
 */
function applyDetectedAttributes(panel) {
    if (panel === null || panel === undefined || detectedFromFilename === null) {
        return;
    }

    if (detectedFromFilename.size === 0) {
        return;
    }

    panel.querySelectorAll('input[type="checkbox"], input[type="radio"]').forEach((input) => {
        const label = input.closest('label');
        const pill = label?.querySelector('.attrs__pill');

        if (pill === null || pill === undefined) {
            return;
        }

        const pillText = pill.textContent.trim().toLowerCase();

        for (const value of detectedFromFilename) {
            if (value.toLowerCase() === pillText) {
                input.checked = true;

                // Flash visuel pour signaler la détection automatique.
                if (label !== null && label !== undefined) {
                    label.classList.add('attrs__option--auto');
                    setTimeout(() => label.classList.remove('attrs__option--auto'), 2500);
                }
                break;
            }
        }
    });
}

/**
 * Révélation des attributs de la catégorie choisie.
 *
 * Tous les panneaux sont rendus par le serveur ; ce script ne fait que masquer
 * ceux qui ne concernent pas la catégorie sélectionnée. Sans JavaScript, tout
 * reste visible et le formulaire fonctionne — le serveur ignore de toute façon
 * les valeurs qui n'appartiennent pas à la catégorie.
 */
function initAttributePanels() {
    const select = document.querySelector('[data-category-select]');
    const conteneur = document.querySelector('[data-attribute-panels]');

    if (select === null || conteneur === null) {
        return;
    }

    const panneaux = Array.from(conteneur.querySelectorAll('[data-attribute-panel]'));
    const invite = conteneur.querySelector('[data-attribute-placeholder]');

    const afficher = () => {
        const choisie = select.value;
        let visible = false;

        panneaux.forEach((panneau) => {
            const correspond = panneau.dataset.attributePanel === choisie;
            panneau.hidden = !correspond;
            visible = visible || correspond;

            // Un champ masqué ne doit pas être exigé par le navigateur : il
            // bloquerait l'envoi sur une contrainte que personne ne voit.
            panneau.querySelectorAll('input').forEach((champ) => {
                champ.disabled = !correspond;
            });
        });

        if (invite !== null) {
            invite.hidden = visible;
        }

        // La section entière disparaît si la catégorie ne décrit aucun attribut,
        // plutôt que de laisser un titre suivi de rien.
        conteneur.hidden = choisie !== '' && !visible;

        // Pré-coche les attributs techniques détectés dans le nom de la release,
        // dès que le panneau de la catégorie choisie est visible. Le membre
        // garde la main : rien ne l'empêche de décocher ensuite.
        if (visible && choisie !== '') {
            const panneauVisible = panneaux.find((p) => p.dataset.attributePanel === choisie);
            applyDetectedAttributes(panneauVisible ?? null);
        }
    };

    select.addEventListener('change', afficher);
    afficher();
}

/**
 * Reprise du nom porté par le .torrent choisi.
 *
 * Le nom du contenu est à l'intérieur du fichier, pas dans son nom de fichier :
 * seul le serveur sait le lire. Le titre reste modifiable ensuite — c'est une
 * proposition, pas une contrainte —, et une saisie déjà faite n'est jamais
 * écrasée. Une fois le titre posé, la recherche de correspondances part d'elle-
 * même ; toute saisie manuelle la masque à nouveau.
 */
function initTorrentInspection(chercherSuggestions = null, masquerSuggestions = null) {
    const input = document.querySelector('#torrent');
    const titre = document.querySelector('#title');
    const resume = document.querySelector('[data-torrent-summary]');
    const fileListContainer = document.querySelector('[data-torrent-files]');

    if (input === null || titre === null) {
        return;
    }

    const jeton = document.querySelector('.upload__form input[name="_token"]');

    const afficherResume = (texte, erreur = false) => {
        if (resume === null) {
            return;
        }

        resume.textContent = texte;
        resume.hidden = texte === '';
        resume.classList.toggle('upload__summary--error', erreur);
    };

    /**
     * Affiche la liste des fichiers contenus dans le .torrent, dans la carte
     * « Contenu du torrent » du panneau latéral. Limitée à 50 entrées côté
     * serveur ; au-delà, un message indique le nombre total.
     */
    const afficherFichiers = (fileList, total, truncated) => {
        if (fileListContainer === null || fileList.length === 0) {
            return;
        }

        // La carte porte data-torrent-files ; le contenu va dans le div interne.
        const inner = fileListContainer.querySelector('.torrent-files');
        const target = inner ?? fileListContainer;
        target.textContent = '';

        const header = document.createElement('p');
        header.className = 'torrent-files__header';
        header.textContent = `${total} fichier${total > 1 ? 's' : ''}`;
        target.append(header);

        const list = document.createElement('ul');
        list.className = 'torrent-files__list';

        fileList.forEach((f) => {
            const li = document.createElement('li');
            li.className = 'torrent-files__item';

            const name = document.createElement('span');
            name.className = 'torrent-files__name';
            name.textContent = f.path;
            // Infobulle native au survol : le nom complet du fichier, même
            // si le CSS le coupe à l'ellipsis. Posé ici plutôt que via
            // truncation.js, qui ne s'initialise pas sur la page upload
            // (aucun élément à surveiller au chargement).
            name.title = f.path;

            const size = document.createElement('span');
            size.className = 'torrent-files__size';
            size.textContent = formatBytes(f.size);

            li.append(name, size);
            list.append(li);
        });

        target.append(list);

        if (truncated) {
            const more = document.createElement('p');
            more.className = 'torrent-files__more';
            more.textContent = `… et ${total - fileList.length} autres fichiers non affichés.`;
            target.append(more);
        }

        fileListContainer.hidden = false;
    };

    input.addEventListener('change', async () => {
        const fichier = input.files?.[0];

        if (fichier === undefined || jeton === null) {
            afficherResume('');
            if (fileListContainer !== null) {
                fileListContainer.hidden = true;
                fileListContainer.textContent = '';
            }
            return;
        }

        // Le titre saisi à la main fait foi : le membre a pu vouloir autre
        // chose que ce que nomme le fichier.
        const titreLibre = titre.value.trim() === '' || titre.dataset.autoFilled === '1';

        afficherResume('Lecture du fichier…');

        const donnees = new FormData();
        donnees.append('_token', jeton.value);
        donnees.append('torrent', fichier);

        try {
            const reponse = await fetch('/upload/inspecter', {
                method: 'POST',
                body: donnees,
                credentials: 'same-origin',
            });

            const charge = await reponse.json();

            if (!reponse.ok) {
                afficherResume(charge.message ?? 'Ce fichier n’a pas pu être lu.', true);
                if (fileListContainer !== null) {
                    fileListContainer.hidden = true;
                }
                return;
            }

            if (titreLibre) {
                titre.value = charge.title;
                titre.dataset.autoFilled = '1';
                // Le conseil de nommage lit le titre posé par le script.
                titre.dispatchEvent(new CustomEvent('titre:rempli'));

                // Le type de contenu détecté des extensions de fichiers guide
                // la recherche de correspondances et auto-sélectionne la
                // catégorie pour les types sans API externe (logiciels, jeux).
                detectedKindHint = charge.kind_hint ?? null;

                if (charge.kind_hint === 'software' || charge.kind_hint === 'game') {
                    // Pas d'API externe pour les logiciels et jeux : on pose
                    // la catégorie directement, le membre complète à la main.
                    autoSelectCategory(charge.kind_hint);
                } else {
                    // Pour les films, séries, musique et livres : auto-sélectionner
                    // la catégorie si elle est vide, puis chercher des correspondances.
                    autoSelectCategory(charge.kind_hint);
                    chercherSuggestions?.();
                }
            }

            // Analyse du nom de release : on extrait les attributs techniques
            // (résolution, source, codec, langue…) pour pré-cocher les
            // pastilles dès qu'un panneau est visible. Si la catégorie est
            // déjà choisie, l'application est immédiate ; sinon, elle se fera
            // au moment du changement de catégorie.
            //
            // On parse d'abord le nom du torrent, puis les noms des fichiers
            // qu'il contient. Les fichiers internes priment : un dossier
            // générique peut dire « WEB » quand le fichier réel dit « WEBRip ».
            // Pour les choix uniques (source, résolution…), le fichier remplace
            // le torrent. Pour les choix multiples (langue, codec audio…), les
            // valeurs s'accumulent.
            const fromTorrent = parseReleaseName(charge.title);
            const fromFiles = new Map();

            if (Array.isArray(charge.file_list)) {
                for (const f of charge.file_list) {
                    const fname = f.path.split('/').pop() ?? f.path;
                    const extra = parseReleaseName(fname);
                    for (const [category, values] of extra) {
                        if (!fromFiles.has(category)) {
                            fromFiles.set(category, new Set());
                        }
                        for (const v of values) {
                            fromFiles.get(category).add(v);
                        }
                    }
                }
            }

            const merged = mergeDetected(fromTorrent, fromFiles);

            // Si aucune source n'a été détectée, on la déduit du codec audio,
            // de la taille du fichier et de la plage dynamique.
            if (!merged.has('source')) {
                const inferred = inferSource(merged, charge.size);
                if (inferred !== null) {
                    merged.set('source', new Set([inferred]));
                }
            }

            detectedFromFilename = flattenDetected(merged);

            const select = document.querySelector('[data-category-select]');

            if (select !== null && select.value !== '') {
                const panneau = document.querySelector(
                    `[data-attribute-panel="${select.value}"]`,
                );
                applyDetectedAttributes(panneau ?? null);
            }

            // Affichage de la liste des fichiers contenus dans le .torrent.
            afficherFichiers(
                Array.isArray(charge.file_list) ? charge.file_list : [],
                charge.files,
                charge.file_list_truncated === true,
            );

            const octets = formatBytes(charge.size);
            const fichiers = `${charge.files} fichier${charge.files > 1 ? 's' : ''}`;

            // Un .torrent public garde ses trackers d'origine (compteurs du
            // swarm relevés périodiquement) ; un torrent privé du site est
            // reconnu par son drapeau. Ni l'un ni l'autre n'est une erreur.
            let nature = '';
            let erreur = false;

            if (charge.public) {
                nature = ' — torrent public : ses trackers sont conservés';
            } else if (!charge.private) {
                nature = ' — torrent sans drapeau privé : il sera enregistré au tracker du site';
                erreur = true;
            }

            afficherResume(`${octets}, ${fichiers}${nature}`, erreur);
        } catch {
            afficherResume('Le fichier n’a pas pu être lu.', true);
            if (fileListContainer !== null) {
                fileListContainer.hidden = true;
            }
        }
    });

    // Dès que le membre écrit lui-même, la reprise automatique cesse — et les
    // correspondances déjà proposées ne s'appliquent plus à son nouveau titre.
    titre.addEventListener('input', () => {
        delete titre.dataset.autoFilled;
        masquerSuggestions?.();
    });
}

/**
 * Correspondances proposées pour le titre lu dans le .torrent.
 *
 * Le serveur interroge des services externes (TMDB, TVMaze, Open Library,
 * iTunes) — la note le rappelle sous la liste. Les cartes sont construites en
 * DOM, jamais en HTML injecté : les titres viennent d'un tiers. Choisir une
 * correspondance renseigne la catégorie et amorce la description, sans toucher
 * au titre déjà rempli. Rien ici n'est obligatoire : la liste se ferme, et le
 * formulaire reste pleinement utilisable sans elle.
 */
function initSuggestions() {
    const titre = document.querySelector('#title');
    const select = document.querySelector('[data-category-select]');
    const boite = document.querySelector('[data-suggestions]');
    const liste = document.querySelector('[data-suggest-list]');
    const note = document.querySelector('[data-suggest-note]');
    const formulaire = document.querySelector('.upload__form');
    const description = document.querySelector('[name="description"]');

    if (titre === null || select === null || boite === null || liste === null) {
        return { vider: () => {} };
    }

    const jeton = formulaire?.querySelector('input[name="_token"]');
    let enCours = false;
    const miniatures = [];

    // Les URL d'objet des miniatures sont révoquées quand la boîte se vide :
    // sans cela, chaque recherche laisse les images d'avant en mémoire.
    const revoquerMiniatures = () => {
        miniatures.forEach((url) => URL.revokeObjectURL(url));
        miniatures.length = 0;
    };

    const vider = () => {
        enCours = false;
        revoquerMiniatures();
        liste.textContent = '';
        boite.hidden = true;
    };

    const choisir = (s) => {
        applyCategory(select, s);
        // La catégorie choisie commande le panneau visible : le genre ne peut
        // se cocher que sur la catégorie que la correspondance vient de poser.
        applyGenres(select, s);
        applyExternalIds(formulaire, s);

        if (description !== null) {
            description.value = descriptionFrom(s);
            description.dispatchEvent(new Event('input', { bubbles: true }));
        }

        const captures = document.querySelector('[data-screenshots]');

        if (captures !== null && jeton !== null) {
            importImages(s, jeton.value, captures);
        }

        vider();
    };

    /**
     * @param {string|null} requete Terme tapé dans le sélecteur de fiche ; sans
     *     lui, le titre du formulaire sert de requête.
     * @returns {Promise<number|null>} Le nombre de correspondances, null si la
     *     recherche n'a pas eu lieu.
     */
    const chercher = async (requete = null) => {
        if (enCours || jeton === null) {
            return null;
        }

        const intitule = (typeof requete === 'string' ? requete : titre.value).trim();

        if (intitule === '') {
            vider();
            return null;
        }

        // La boîte ne s'ouvre que si une correspondance a été trouvée : un
        // aller-retour de recherche ne doit pas faire apparaître puis
        // disparaître un cadre vide, qui ne ferait que signaler une absence.
        enCours = true;
        revoquerMiniatures();
        liste.textContent = '';

        // L'indice de type (détecté des extensions de fichiers) aide le serveur
        // à choisir la bonne API : TMDB films vs séries, iTunes vs Open Library.
        const resultats = await fetchSuggestions(jeton.value, intitule, select.value, detectedKindHint);
        enCours = false;

        if (resultats.length === 0) {
            vider();
            return 0;
        }

        boite.hidden = false;
        proposerVersions(formulaire, resultats);

        if (note !== null) {
            note.textContent = 'Correspondances trouvées en envoyant ce titre à un service '
                + 'externe (TMDB, TVMaze, Open Library, iTunes). Rien n’est conservé.';
        }

        resultats.forEach((s) => liste.append(suggestionCard(s, jeton.value, miniatures, choisir)));

        return resultats.length;
    };

    return { chercher, vider };
}

/**
 * Montre dès la recherche les versions déjà présentes pour la première
 * correspondance, sans attendre le choix du membre : à confirmer ensuite.
 * Un choix déjà fait n'est jamais remplacé par une simple proposition.
 */
function proposerVersions(formulaire, resultats) {
    if (formulaire?.querySelector('[data-tmdb-id]')?.value) {
        return;
    }

    const premier = resultats.find((r) => r.tmdb_id && (r.kind === 'movie' || r.kind === 'tv'));

    if (premier === undefined) {
        return;
    }

    const annee = premier.year === null || premier.year === undefined ? '' : ` (${premier.year})`;
    formulaire.dispatchEvent(new CustomEvent('tmdb:choisi', {
        detail: { tmdbId: premier.tmdb_id, type: premier.kind, provisoire: true, label: `${premier.title}${annee}` },
    }));
}

function formatBytes(octets) {
    const unites = ['o', 'Ko', 'Mo', 'Go', 'To'];
    let valeur = octets;
    let rang = 0;

    while (valeur >= 1024 && rang < unites.length - 1) {
        valeur /= 1024;
        rang += 1;
    }

    return `${valeur.toFixed(rang === 0 ? 0 : 2)} ${unites[rang]}`;
}

/**
 * Aperçu des captures choisies, avant envoi.
 *
 * Sur un formulaire de publication, on choisit souvent plusieurs images d'un
 * coup sans se souvenir de leur ordre. Or la première devient la miniature du
 * catalogue : la voir marquée comme telle évite de découvrir après coup qu'on a
 * mis en vitrine une capture de menu. Chaque aperçu porte une croix pour
 * retirer une image déplaisante — rien n'est stocké côté serveur avant l'envoi,
 * la retirer d'ici la supprime donc définitivement.
 */
function initScreenshotPreviews() {
    const input = document.querySelector('[data-screenshots]');
    const galerie = document.querySelector('[data-screenshot-previews]');

    if (input === null || galerie === null) {
        return;
    }

    /**
     * Reconstruit la sélection sans l'image d'un index donné, puis relance
     * l'aperçu : les autres images restent en place, et l'URL de l'objet
     * retiré est révoquée par le rendu suivant.
     */
    const retirer = (index) => {
        const transfert = new DataTransfer();

        Array.from(input.files ?? [])
            .filter((_, i) => i !== index)
            .forEach((fichier) => transfert.items.add(fichier));

        input.files = transfert.files;
        input.dispatchEvent(new Event('change', { bubbles: true }));
    };

    let urls = [];

    input.addEventListener('change', () => {
        // Les URL d'objet précédentes sont révoquées : sans cela, chaque
        // nouvelle sélection laisse les images d'avant en mémoire.
        urls.forEach((url) => URL.revokeObjectURL(url));
        urls = [];
        galerie.textContent = '';

        const fichiers = Array.from(input.files ?? []);
        galerie.hidden = fichiers.length === 0;

        fichiers.forEach((fichier, index) => {
            const url = URL.createObjectURL(fichier);
            urls.push(url);

            const figure = document.createElement('figure');
            figure.className = 'shots__item';

            const image = document.createElement('img');
            image.className = 'shots__image';
            image.src = url;
            image.alt = '';
            figure.append(image);

            const retirerBouton = document.createElement('button');
            retirerBouton.type = 'button';
            retirerBouton.className = 'shots__remove';
            retirerBouton.setAttribute('aria-label', 'Retirer cette image');
            retirerBouton.textContent = '×';
            retirerBouton.addEventListener('click', () => retirer(index));
            figure.append(retirerBouton);

            if (index === 0) {
                const marque = document.createElement('figcaption');
                marque.className = 'shots__badge';
                marque.textContent = 'Miniature';
                figure.append(marque);
            }

            galerie.append(figure);
        });
    });
}

/**
 * Champs de dépôt : nom du fichier choisi et glisser-déposer.
 *
 * Le widget natif affiche « Aucun fichier n'a été sélectionné » dans la langue
 * et la police du système ; le label le remplace, encore faut-il qu'il dise ce
 * qui a été choisi. Le glisser-déposer vient avec : la zone existe déjà, autant
 * qu'elle accepte ce qu'on y lâche.
 */
function initFileFields() {
    document.querySelectorAll('[data-filedrop]').forEach((champ) => {
        const input = champ.querySelector('input[type="file"]');
        const nom = champ.querySelector('[data-filedrop-name]');

        if (input === null || nom === null) {
            return;
        }

        const invite = nom.textContent;

        const refleter = () => {
            const fichiers = Array.from(input.files ?? []);

            champ.classList.toggle('filedrop--filled', fichiers.length > 0);
            nom.textContent = fichiers.length === 0
                ? invite
                : (fichiers.length === 1 ? fichiers[0].name : `${fichiers.length} fichiers choisis`);
        };

        input.addEventListener('change', refleter);
        refleter();

        // Sans preventDefault sur dragover, le navigateur ouvre le fichier
        // lâché dans un nouvel onglet au lieu de le confier au champ.
        ['dragenter', 'dragover'].forEach((type) => {
            champ.addEventListener(type, (evenement) => {
                evenement.preventDefault();
                champ.classList.add('filedrop--over');
            });
        });

        ['dragleave', 'drop'].forEach((type) => {
            champ.addEventListener(type, () => champ.classList.remove('filedrop--over'));
        });

        champ.addEventListener('drop', (evenement) => {
            evenement.preventDefault();

            const lachés = evenement.dataTransfer?.files;

            if (lachés === undefined || lachés.length === 0) {
                return;
            }

            input.files = lachés;

            // `files = …` ne déclenche pas « change » : les autres traitements
            // — lecture du .torrent, aperçus — attendent cet événement.
            input.dispatchEvent(new Event('change', { bubbles: true }));
        });
    });
}

/**
 * Affichage du toggle "afficher mon pseudo" selon la team sélectionnée.
 *
 * Par défaut (team sélectionnée), l'uploader est anonyme : le toggle est donc
 * masqué par défaut et révélé quand une team est choisie. En individuel, le
 * toggle reste masqué (le comportement par défaut affiche le pseudo).
 */
function initTeamOptions() {
    const teamSelect = document.querySelector('#team_id');
    const teamOptions = document.querySelector('[data-team-options]');

    if (teamSelect === null || teamOptions === null) {
        return;
    }

    const toggle = () => {
        const hasTeam = teamSelect.value !== '';
        teamOptions.hidden = !hasTeam;

        // Par défaut en team : anonyme (show_uploader = 0 / décoché)
        // Le champ hidden permet quand même d'envoyer la valeur
        const showUploaderInput = teamOptions.querySelector('#show_uploader');
        if (showUploaderInput !== null) {
            showUploaderInput.disabled = !hasTeam;
        }
    };

    teamSelect.addEventListener('change', toggle);
    toggle();
}

/**
 * Confirmation avant publication.
 *
 * Le bouton « Publier » ne soumet pas le formulaire directement : il ouvre un
 * dialog qui récapitule le titre, la catégorie et les attributs cochés. Le
 * membre confirme ou annule — un geste explicite qui évite les publications
 * involontaires et invite à relire les métadonnées détectées automatiquement.
 *
 * La pop-up ne s'affiche que si tous les champs requis sont remplis. Sinon,
 * les erreurs s'affichent en place dans le formulaire, sans rechargement.
 */
function initConfirmPublish() {
    const form = document.querySelector('.upload__form');
    const button = document.querySelector('[data-publish-button]');
    const dialog = document.querySelector('[data-confirm-publish]');
    const summary = document.querySelector('[data-confirm-summary]');
    const accept = document.querySelector('[data-confirm-accept]');
    const cancelButtons = document.querySelectorAll('[data-confirm-cancel]');

    if (form === null || button === null || dialog === null || summary === null) {
        return;
    }

    let confirmed = false;

    /**
     * Vérifie qu'au moins une pastille est cochée dans chaque groupe d'attributs
     * marqué requis (portant un span.field__required dans sa légende).
     *
     * HTML5 ne sait pas exprimer « au moins une case dans ce fieldset » : les
     * inputs n'ont pas `required` individuellement (on ne peut pas exiger les
     * deux cases d'un choix unique). Cette vérification vient en complément.
     *
     * @returns {string[]} Noms des groupes requis non remplis
     */
    const groupesRequisManquants = () => {
        const manquants = [];
        const panneau = document.querySelector('[data-attribute-panel]:not([hidden])');

        if (panneau === null) {
            return manquants;
        }

        const groups = panneau.querySelectorAll('fieldset.attrs__group');
        groups.forEach((group) => {
            const required = group.querySelector('.attrs__legend .field__required');
            if (required === null) return;

            const checked = group.querySelectorAll('input:checked');
            if (checked.length === 0) {
                const legend = group.querySelector('.attrs__legend');
                const name = legend?.textContent
                    .replace(/\s*\*\s*/, '')
                    .replace(/\s*(plusieurs choix|un seul choix)\s*/g, '')
                    .trim() ?? '';
                manquants.push(name);
            }
        });

        return manquants;
    };

    /**
     * Affiche une erreur sur un groupe d'attributs requis non rempli.
     */
    const afficherErreurGroupe = (groupName) => {
        const panneau = document.querySelector('[data-attribute-panel]:not([hidden])');
        if (panneau === null) return;

        const groups = panneau.querySelectorAll('fieldset.attrs__group');
        groups.forEach((group) => {
            const legend = group.querySelector('.attrs__legend');
            const name = legend?.textContent
                .replace(/\s*\*\s*/, '')
                .replace(/\s*(plusieurs choix|un seul choix)\s*/g, '')
                .trim() ?? '';
            if (name !== groupName) return;

            // Marque le groupe en erreur
            group.classList.add('attrs__group--invalid');

            // Ajoute un message d'erreur s'il n'y en a pas déjà
            let error = group.querySelector('.attrs__group-error');
            if (error === null) {
                error = document.createElement('p');
                error.className = 'attrs__group-error';
                error.textContent = 'Sélectionnez au moins une option.';
                group.append(error);
            }
        });
    };

    /**
     * Nettoie les erreurs des groupes d'attributs.
     */
    const nettoyerErreursGroupes = () => {
        form.querySelectorAll('.attrs__group--invalid').forEach((g) => {
            g.classList.remove('attrs__group--invalid');
            const error = g.querySelector('.attrs__group-error');
            if (error !== null) error.remove();
        });
    };

    /**
     * Valide tout le formulaire : champs natifs + groupes d'attributs requis.
     * @returns {boolean} true si tout est valide
     */
    const formulaireValide = () => {
        // 1. Validation native HTML5 (required, minlength, etc.)
        // checkValidity() ne déclenche pas l'UI native ; on appelle reportValidity()
        // pour afficher les messages du navigateur sur les champs invalides.
        const natif = form.checkValidity();

        // Nettoie les erreurs de groupes précédentes
        nettoyerErreursGroupes();

        // 2. Groupes d'attributs requis
        const manquants = groupesRequisManquants();
        manquants.forEach(afficherErreurGroupe);

        // 3. Valide chaque champ individuellement pour afficher les erreurs
        // (live-errors.js le fait sur submit, mais on l'appelle manuellement ici
        // car on intercepte le submit avant lui)
        if (!natif) {
            form.querySelectorAll('input, textarea, select').forEach((field) => {
                if (!field.validity.valid) {
                    const fieldDiv = field.closest('.field');
                    if (fieldDiv !== null) {
                        fieldDiv.classList.add('field--invalid');
                        let error = fieldDiv.querySelector(':scope > .field__error');
                        if (error === null) {
                            error = document.createElement('p');
                            error.className = 'field__error';
                            fieldDiv.append(error);
                        }
                        error.textContent = field.validationMessage;
                    }
                }
            });
        }

        return natif && manquants.length === 0;
    };

    /**
     * Construit le résumé des informations saisies pour la confirmation.
     */
    const construireResume = () => {
        const lignes = [];

        // Titre
        const titre = document.querySelector('#title');
        const titreVal = titre?.value.trim() ?? '';
        if (titreVal !== '') {
            lignes.push(['Titre', titreVal]);
        }

        // Catégorie
        const select = document.querySelector('[data-category-select]');
        if (select !== null && select.value !== '') {
            const catName = select.options[select.selectedIndex]?.textContent.trim() ?? '';
            lignes.push(['Catégorie', catName]);
        }

        // Team
        const team = document.querySelector('#team_id');
        if (team !== null && team.value !== '') {
            const teamName = team.options[team.selectedIndex]?.textContent.trim() ?? '';
            lignes.push(['Team', teamName]);
        }

        // Attributs cochés du panneau visible
        const panneau = document.querySelector('[data-attribute-panel]:not([hidden])');
        if (panneau !== null) {
            const groups = panneau.querySelectorAll('fieldset.attrs__group');
            groups.forEach((group) => {
                const legend = group.querySelector('.attrs__legend');
                const groupName = legend?.textContent.trim().replace(/\s*plusieurs choix\s*|\s*un seul choix\s*/g, '').trim() ?? '';
                const checked = Array.from(group.querySelectorAll('input:checked'));
                if (checked.length === 0) return;

                const pills = checked
                    .map((input) => input.closest('label')?.querySelector('.attrs__pill')?.textContent.trim() ?? '')
                    .filter((t) => t !== '');
                if (pills.length > 0) {
                    lignes.push([groupName, pills.join(', ')]);
                }
            });
        }

        // Description (aperçu)
        const desc = document.querySelector('[name="description"]');
        const descVal = desc?.value.trim() ?? '';
        if (descVal !== '') {
            const apercu = descVal.length > 150 ? descVal.substring(0, 150) + '…' : descVal;
            lignes.push(['Description', apercu]);
        }

        // Options
        const exclusive = document.querySelector('input[name="is_exclusive"]:checked');
        const freeleech = document.querySelector('input[name="is_freeleech"]:checked');
        const opts = [];
        if (exclusive) opts.push('Exclusivité Veldra');
        if (freeleech) opts.push('Freeleech');
        if (opts.length > 0) {
            lignes.push(['Options', opts.join(', ')]);
        }

        // Construit le DOM
        summary.textContent = '';

        if (lignes.length === 0) {
            const p = document.createElement('p');
            p.className = 'confirm-publish__empty';
            p.textContent = 'Aucune information à confirmer.';
            summary.append(p);
            return;
        }

        const dl = document.createElement('dl');
        dl.className = 'confirm-publish__list';

        for (const [label, value] of lignes) {
            const dt = document.createElement('dt');
            dt.className = 'confirm-publish__label';
            dt.textContent = label;

            const dd = document.createElement('dd');
            dd.className = 'confirm-publish__value';
            dd.textContent = value;

            dl.append(dt, dd);
        }

        summary.append(dl);
    };

    form.addEventListener('submit', (e) => {
        if (confirmed) {
            return; // Laisse passer — le membre a confirmé
        }

        e.preventDefault();

        // Valide le formulaire avant d'afficher la pop-up.
        // Si des champs requis sont vides, on affiche les erreurs en place
        // et on ne montre pas la pop-up.
        if (!formulaireValide()) {
            // Fait défroller jusqu'au premier champ en erreur
            const premierInvalid = form.querySelector('.field--invalid, .attrs__group--invalid');
            if (premierInvalid !== null) {
                premierInvalid.scrollIntoView({ block: 'center', behavior: 'smooth' });
                const input = premierInvalid.querySelector('input, textarea, select');
                if (input !== null) input.focus();
            }
            return;
        }

        // Tout est valide : construit le résumé puis ouvre le dialog
        construireResume();
        dialog.showModal();
    });

    // Nettoie les erreurs de groupe quand l'utilisateur coche une pastille
    form.addEventListener('change', (e) => {
        const input = e.target;
        if (input.type === 'checkbox' || input.type === 'radio') {
            const group = input.closest('fieldset.attrs__group');
            if (group !== null && group.classList.contains('attrs__group--invalid')) {
                group.classList.remove('attrs__group--invalid');
                const error = group.querySelector('.attrs__group-error');
                if (error !== null) error.remove();
            }
        }
    });

    // Confirmer : on lève le garde-fou et on resoumet le formulaire
    if (accept !== null) {
        accept.addEventListener('click', () => {
            confirmed = true;
            dialog.close();
            form.requestSubmit();
        });
    }

    // Annuler : ferme le dialog sans soumettre
    cancelButtons.forEach((btn) => {
        btn.addEventListener('click', () => {
            dialog.close();
        });
    });

    // Échap ferme aussi le dialog (comportement natif, mais on remet le focus)
    dialog.addEventListener('close', () => {
        if (!confirmed) {
            button.focus();
        }
    });
}

export function initUpload() {
    initFileFields();
    initAttributePanels();
    initTeamOptions();
    const suggestions = initSuggestions();
    initTorrentInspection(suggestions.chercher, suggestions.vider);
    initTmdbPicker(suggestions.chercher);
    initScreenshotPreviews();
    initConfirmPublish();
}
