<?php

declare(strict_types=1);

/**
 * Aucun gestionnaire en ligne dans les vues.
 *
 * La CSP du site (`script-src 'self'`) bloque `onclick=`, `onsubmit=`,
 * `onchange=` et leurs semblables, sans message : une confirmation de
 * suppression écrite ainsi ne s'affiche jamais et l'action part tout de suite.
 * Le comportement se déclare par attribut de données (`data-confirm`,
 * `data-autosubmit`), branché par `public/assets/js/ui.js`.
 */
return static function (TestRunner $test): void {
    $test->suite('Vues : pas de gestionnaire d\'évènement en ligne');

    $racine = dirname(__DIR__, 2) . '/views';
    $fautes = [];

    $iterateur = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($racine, FilesystemIterator::SKIP_DOTS));

    foreach ($iterateur as $fichier) {
        if (!$fichier instanceof SplFileInfo || $fichier->getExtension() !== 'php') {
            continue;
        }

        $contenu = (string) file_get_contents($fichier->getPathname());

        // Pas de motif « dans une balise » : la fermeture d'un bloc PHP au milieu
        // de la balise la couperait et laisserait passer la faute.
        if (preg_match('/\son(?:click|dblclick|submit|change|input|keyup|keydown|keypress|load|error|focus|blur|toggle|mouse[a-z]+)\s*=\s*["\']/i', $contenu) === 1) {
            $fautes[] = substr($fichier->getPathname(), strlen($racine) + 1);
        }
    }

    $test->same('aucune vue ne porte d\'attribut onclick, onsubmit, onchange…', [], $fautes);
};
