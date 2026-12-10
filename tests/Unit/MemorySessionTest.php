<?php

declare(strict_types=1);

use AtlasTorrent\Core\Session\MemorySession;

/**
 * Session en mémoire du cron : un contrat rempli sans persistance.
 *
 * Son absence faisait écarter la tâche de rattrapage TMDB à chaque exécution,
 * faute de pouvoir construire le téléchargeur d'affiches.
 */
return static function (TestRunner $test): void {
    $test->suite('Session en mémoire');

    $session = new MemorySession();
    $session->start();

    $test->same('valeur absente → défaut', 'rien', $session->get('quota.used', 'rien'));

    $session->put('quota.used', 3);
    $test->same('valeur relue', 3, $session->get('quota.used'));
    $test->assert('présence détectée', $session->has('quota.used'));

    $test->same('pull rend la valeur', 3, $session->pull('quota.used'));
    $test->assert('pull a retiré la valeur', !$session->has('quota.used'));

    $session->flash('message', 'ok');
    $test->same('flash relu', 'ok', $session->getFlash('message'));

    $session->put('a', 1);
    $session->flush();
    $test->assert('flush vide tout', !$session->has('a') && !$session->hasFlash('message'));
    $test->same('identifiant stable', 'cli', $session->id());
};
