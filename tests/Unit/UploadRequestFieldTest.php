<?php

declare(strict_types=1);

use AtlasTorrent\Controllers\Torrent\UploadController;

/**
 * `request_id` doit survivre à la validation de l'envoi.
 *
 * Régression réelle : le champ avait été ajouté à la validation de la
 * modification d'un torrent au lieu de celle de l'envoi, donc ignoré à chaque
 * dépôt (site et API) sans qu'aucune erreur ne s'affiche.
 */
return static function (TestRunner $test): void {
    $test->suite('Envoi : le champ request_id est validé et transmis');

    $methode = new ReflectionMethod(UploadController::class, 'submit');
    $lignes = file((string) $methode->getFileName()) ?: [];
    $corps = implode('', array_slice($lignes, $methode->getStartLine() - 1, $methode->getEndLine() - $methode->getStartLine() + 1));

    $test->assert(
        'submit() valide request_id',
        str_contains($corps, "'request_id' => 'nullable|integer'"),
    );
    $test->assert(
        'submit() transmet request_id à la publication',
        str_contains($corps, "'request_id' => \$data['request_id'] ?? null"),
    );

    $modification = new ReflectionMethod(UploadController::class, 'update');
    $source = implode('', array_slice(
        $lignes,
        $modification->getStartLine() - 1,
        $modification->getEndLine() - $modification->getStartLine() + 1,
    ));
    $test->assert(
        'update() ne touche pas au lien de demande',
        !str_contains($source, 'request_id'),
    );
};
