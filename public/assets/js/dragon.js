/**
 * Dragon décoratif.
 *
 * Le dragon est une chaîne de segments (partials/dragon.php fournit les trois
 * motifs : tête, ailerons, épines). Chaque segment suit le précédent, et le
 * premier poursuit une cible qui décrit une figure de Lissajous : la course
 * ne se termine jamais et ne repasse jamais deux fois au même endroit.
 *
 * La simulation avance à pas fixe, indépendamment du taux de rafraîchissement
 * de l'écran : sans cela le dragon filerait deux fois trop vite sur un écran
 * 120 Hz, et chaque image manquée se verrait comme un à-coup.
 *
 * En mouvement réduit, la chaîne est déployée une seule fois puis laissée
 * immobile : le dessin reste, l'animation disparaît. La bascule « Réduire les
 * animations » (data-reduce-motion) est suivie à chaud : le dragon s'arrête
 * ou repart sans recharger la page.
 */
(function () {
    'use strict';

    const NS = 'http://www.w3.org/2000/svg';
    const XLINK = 'http://www.w3.org/1999/xlink';

    // Longueur du dragon, en segments. La tête occupe le premier, deux paires
    // d'ailerons ponctuent le corps, le reste est une succession d'épines.
    const SEGMENTS = 40;
    const HEAD = 1;
    const FINS = [8, 14];

    // Le pas de simulation : celui d'un écran 60 Hz, la cadence pour laquelle
    // les constantes du mouvement ont été réglées.
    const STEP_MS = 1000 / 60;

    // Au-delà, on renonce à rattraper le retard : mieux vaut un saut qu'une
    // avalanche de calculs qui aggraverait la saccade.
    const MAX_STEPS = 5;
    const MAX_BACKLOG = 100;

    const TO_DEGREES = 180 / Math.PI;

    // L'état du dragon est mémorisé par onglet : en naviguant, la page suivante
    // reprend la course là où elle s'était arrêtée, au lieu de repartir du
    // centre. La sauvegarde est espacée, pas à chaque image.
    const STORAGE_KEY = 'veldra.dragon.state';
    const SAVE_INTERVAL = 200;
    let lastSave = 0;

    const root = document.documentElement;
    const systemReduced = window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    const svg = document.querySelector('svg[data-dragon]');
    const screen = svg ? svg.querySelector('[data-dragon-screen]') : null;

    if (!svg || !screen) return;

    let width = 0;
    let height = 0;
    let maxRadius = 0;
    let radius = 0;
    let centerX = 0;
    let centerY = 0;
    let phase = Math.random();
    // La chaîne n'est déployée qu'une fois en mouvement réduit : il faut savoir
    // si elle l'a été pour la replacer quand la zone change de taille.
    let deployed = false;
    let rafId = 0;
    let running = false;
    let lastTime = 0;
    let backlog = 0;

    /** @type {{use: SVGUseElement|null, x: number, y: number, angle: number}[]} */
    const segments = [];

    // Les échelles ne changent jamais : autant les calculer une fois pour
    // toutes plutôt qu'à chaque image.
    const scales = [];

    measure();

    for (let i = 0; i < SEGMENTS; i += 1) {
        segments.push({ use: null, x: width / 2, y: height / 2, angle: 0 });
        scales.push((162 + 4 * (1 - i)) / 50);
    }

    for (let i = 1; i < SEGMENTS; i += 1) {
        const motif = i === HEAD
            ? 'dragon-head'
            : (FINS.includes(i) ? 'dragon-fins' : 'dragon-spine');
        const use = document.createElementNS(NS, 'use');

        use.setAttribute('href', `#${motif}`);
        // xlink:href reste posé pour les moteurs qui ignorent href sur <use>.
        use.setAttributeNS(XLINK, 'xlink:href', `#${motif}`);
        segments[i].use = use;

        // Insertion en tête : la tête, ajoutée la première, finit dessinée
        // par-dessus le reste du corps.
        screen.prepend(use);
    }

    window.addEventListener('resize', measure);

    // La barre latérale rétractée ou dépliée élargit la zone de contenu sans
    // redimensionner la fenêtre : le décor (calé sur cette zone) doit être
    // re-mesuré immédiatement.
    new ResizeObserver(measure).observe(svg);

    // La course reprend là où la page précédente l'avait laissée, si un état
    // a été mémorisé. Sans état, le dragon part du centre (positions initiales).
    const restored = loadState();

    if (restored) {
        render();
    }

    function measure() {
        // getBoundingClientRect plutôt que clientWidth : sur un <svg> sans
        // viewBox, ce dernier peut renvoyer 0.
        const rect = svg.getBoundingClientRect();

        const before = width + 'x' + height;

        width = rect.width || width;
        height = rect.height || height;
        maxRadius = Math.max(40, Math.min(width, height) / 2 - 20);

        // L'amplitude ne fait que croître pendant la course : sans ce plafond,
        // une zone devenue plus étroite (barre latérale dépliée, fenêtre
        // réduite) garderait celle de l'ancienne et le dragon sortirait du
        // décor, replié sur le bord.
        if (radius > maxRadius) radius = maxRadius;

        // Le décor est contenu dans la zone de contenu (app-backdrop calé sur
        // la barre latérale) : son centre est simplement celui du conteneur.
        centerX = width / 2;
        centerY = height / 2;

        // En mouvement réduit, la chaîne est posée en pixels une fois pour
        // toutes : rien ne la replacerait si la zone change de taille ensuite,
        // et elle resterait figée de travers. En course, la tête ramène
        // d'elle-même le corps vers le nouveau centre.
        if (deployed && !running && before !== width + 'x' + height) {
            deploy();
        }
    }

    /** Déploie la chaîne depuis le centre, pour la taille mesurée à l'instant. */
    function deploy() {
        for (let i = 0; i < SEGMENTS; i += 1) {
            segments[i].x = centerX;
            segments[i].y = centerY;
            segments[i].angle = 0;
        }

        radius = 0;

        // Le motif d'un segment est dessiné entre lui et le précédent : tant
        // que la chaîne n'est pas déployée, ces milieux se chevauchent et la
        // queue s'entasse en bouchon. Il faut bien plus que les deux cents
        // premiers pas pour que l'écart s'établisse jusqu'au dernier segment.
        for (let i = 0; i < 900; i += 1) {
            step();
        }

        render();
    }

    /**
     * Une image : on rattrape le temps écoulé par pas fixes, puis on dessine
     * une seule fois, quel que soit le nombre de pas effectués.
     */
    function loop(now) {
        if (!running) return;

        rafId = requestAnimationFrame(loop);

        const time = now === undefined ? performance.now() : now;

        if (!lastTime) lastTime = time;
        backlog += Math.min(time - lastTime, MAX_BACKLOG);
        lastTime = time;

        let steps = 0;

        while (backlog >= STEP_MS && steps < MAX_STEPS) {
            step();
            backlog -= STEP_MS;
            steps += 1;
        }

        if (steps > 0) {
            render();

            // L'état est mémorisé de temps en temps, pas à chaque image : la
            // navigation reprend la course là où elle s'était arrêtée.
            if (time - lastSave >= SAVE_INTERVAL) {
                lastSave = time;
                saveState();
            }
        }
    }

    function start() {
        if (running) return;

        running = true;
        lastTime = 0;
        backlog = 0;
        loop();
    }

    function stop() {
        running = false;

        if (rafId) {
            cancelAnimationFrame(rafId);
            rafId = 0;
        }
    }

    /**
     * Un pas de simulation : la tête rejoint sa cible, puis chaque segment
     * rattrape celui qui le précède en gardant sa distance.
     */
    function step() {
        const head = segments[0];

        // Cible de Lissajous : deux fréquences premières entre elles, donc une
        // trajectoire qui ne se referme pas.
        // L'amplitude est étirée vers le grand côté, puis ramenée dans le
        // décor : sans ce plafond, sur une colonne étroite la cible sortait
        // du cadre et la chaîne, trop longue pour la largeur, se repliait sur
        // elle-même.
        const spanX = Math.min((radius * width) / height, width / 2 - 20);
        const spanY = Math.min((radius * height) / width, height / 2 - 20);
        const ax = Math.cos(3 * phase) * spanX;
        const ay = Math.sin(4 * phase) * spanY;

        head.x += (centerX + ax - head.x) / 10;
        head.y += (centerY + ay - head.y) / 10;

        for (let i = 1; i < SEGMENTS; i += 1) {
            const segment = segments[i];
            const previous = segments[i - 1];
            const angle = Math.atan2(segment.y - previous.y, segment.x - previous.x);

            // Le segment est tiré vers son prédécesseur, mais repoussé le long
            // de l'axe : c'est ce qui donne au corps sa longueur et son onde.
            segment.x += (previous.x - segment.x + (Math.cos(angle) * (100 - i)) / 5) / 4;
            segment.y += (previous.y - segment.y + (Math.sin(angle) * (100 - i)) / 5) / 4;
            segment.angle = angle;
        }

        // L'amplitude s'ouvre au démarrage : le dragon entre en scène.
        if (radius < maxRadius) radius += 1;

        phase += 0.003;
    }

    /** Reporte les positions calculées sur les segments affichés. */
    function render() {
        for (let i = 1; i < SEGMENTS; i += 1) {
            const segment = segments[i];
            const previous = segments[i - 1];

            // Deux décimales suffisent à l'œil et raccourcissent d'autant la
            // valeur que le moteur doit analyser à chaque image.
            const x = Math.round((previous.x + segment.x) * 50) / 100;
            const y = Math.round((previous.y + segment.y) * 50) / 100;
            const rotation = Math.round(segment.angle * TO_DEGREES * 100) / 100;
            const scale = scales[i];

            segment.use.setAttribute(
                'transform',
                `translate(${x}, ${y}) rotate(${rotation}) scale(${scale}, ${scale})`,
            );
        }
    }

    /** Mémorise la course pour la page suivante. */
    function saveState() {
        try {
            sessionStorage.setItem(STORAGE_KEY, JSON.stringify({
                phase,
                radius,
                width: Math.round(width),
                height: Math.round(height),
                segments: segments.map((s) => [
                    Math.round(s.x * 100) / 100,
                    Math.round(s.y * 100) / 100,
                    Math.round(s.angle * 10000) / 10000,
                ]),
            }));
        } catch {
            // Stockage indisponible (navigation privée, quota) : le dragon
            // repartira simplement du centre à la page suivante.
        }
    }

    /** Restaure la course mémorisée ; false si aucun état exploitable. */
    function loadState() {
        try {
            const raw = sessionStorage.getItem(STORAGE_KEY);

            if (raw === null) return false;

            const state = JSON.parse(raw);

            if (
                typeof state !== 'object'
                || state === null
                || !Array.isArray(state.segments)
                || state.segments.length !== SEGMENTS
            ) {
                return false;
            }

            // Les positions sont en pixels : reprendre celles d'une zone bien
            // plus large poserait le dragon de travers, hors du décor.
            if (Math.abs((state.width || 0) - width) > 80 || Math.abs((state.height || 0) - height) > 80) {
                return false;
            }

            phase = typeof state.phase === 'number' ? state.phase : Math.random();
            radius = typeof state.radius === 'number' ? state.radius : 0;

            state.segments.forEach((segment, i) => {
                if (Array.isArray(segment) && segment.length === 3) {
                    segments[i].x = segment[0];
                    segments[i].y = segment[1];
                    segments[i].angle = segment[2];
                }
            });

            return true;
        } catch {
            return false;
        }
    }

    /**
     * Suit la préférence « réduire les animations » : le dragon s'arrête et
     * reste déployé, ou reprend sa course. La bascule se fait à chaud, sans
     * recharger la page.
     */
    function applyMotion() {
        const reduced = systemReduced || root.hasAttribute('data-reduce-motion');

        if (reduced) {
            stop();
            deployed = true;
            deploy();
        } else {
            // Partie du centre, la chaîne met une quinzaine de secondes à se
            // déployer : le dragon resterait en bouchon pendant toute la
            // première page. Elle entre donc déployée, sauf si la page
            // précédente a laissé une course à reprendre.
            if (!deployed) {
                deployed = true;

                if (!restored) deploy();
            }

            start();
        }
    }

    document.addEventListener('visibilitychange', () => {
        if (document.hidden) {
            stop();
        } else {
            applyMotion();
        }
    });

    // Dernière chance de mémoriser la course avant que la page ne disparaisse.
    window.addEventListener('pagehide', saveState);

    // La bascule « Réduire les animations » est posée à chaud par
    // display-prefs.js : le dragon doit la suivre sans rechargement.
    const observer = new MutationObserver(applyMotion);
    observer.observe(root, { attributes: true, attributeFilter: ['data-reduce-motion'] });

    applyMotion();
})();