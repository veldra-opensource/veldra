<?php

declare(strict_types=1);

/**
 * Filet de sécurité : aucun fichier PHP livré ne doit avoir d'erreur de syntaxe.
 *
 * Une vue n'est chargée que quand sa page s'affiche : une faute de frappe dans
 * un texte (une apostrophe dans une chaîne entre apostrophes, par exemple)
 * passe les autres tests et ne casse que la page en production.
 */
return static function (TestRunner $test): void {
    $test->suite('Syntaxe PHP de tous les fichiers livrés');

    $racine = dirname(__DIR__, 2);
    $fichiers = [];

    foreach (['views', 'app', 'routes', 'bin', 'database'] as $dossier) {
        $iterateur = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(
            $racine . '/' . $dossier,
            FilesystemIterator::SKIP_DOTS,
        ));

        foreach ($iterateur as $fichier) {
            if ($fichier->isFile() && $fichier->getExtension() === 'php') {
                $fichiers[] = $fichier->getPathname();
            }
        }
    }

    sort($fichiers);
    $erreurs = [];

    foreach ($fichiers as $chemin) {
        try {
            token_get_all((string) file_get_contents($chemin), TOKEN_PARSE);
        } catch (ParseError $e) {
            $erreurs[] = substr($chemin, strlen($racine) + 1) . ' ligne ' . $e->getLine() . ' : ' . $e->getMessage();
        }
    }

    $test->assert('des fichiers PHP sont trouvés', count($fichiers) > 100);
    $test->same('aucune erreur de syntaxe', [], $erreurs);
};
