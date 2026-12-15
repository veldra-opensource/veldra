<?php

declare(strict_types=1);

/**
 * Le guide Jackett du wiki renvoie vers `/wiki/jackett.yml` : cette adresse doit exister.
 *
 * Sans route dédiée, `/wiki/{section}` la lisait comme une page du wiki et
 * répondait « page introuvable », donc le fichier n'était jamais téléchargeable.
 */
return static function (TestRunner $test): void {
    $test->suite('Wiki : téléchargement de la définition Jackett');

    $code = (string) file_get_contents(dirname(__DIR__, 2) . '/routes/web.php');
    $handler = preg_quote("[WikiController::class, 'jackettDefinition']", '/');

    $test->same(
        'route GET /wiki/jackett.yml',
        1,
        preg_match("/->get\('\\/wiki\\/jackett\\.yml', " . $handler . '\)/', $code),
    );

    $position = static fn (string $chemin): int|false => strpos($code, "->get('" . $chemin . "'");
    $test->assert(
        'déclarée avant /wiki/{section}',
        $position('/wiki/jackett.yml') !== false
            && $position('/wiki/jackett.yml') < (int) $position('/wiki/{section}'),
    );

    $catalogue = (string) file_get_contents(dirname(__DIR__, 2) . '/app/Services/Wiki/ApiClientCatalog.php');
    $test->same("le guide pointe vers cette adresse", 1, preg_match("#'url' => '/wiki/jackett\\.yml'#", $catalogue));

    $yaml = \AtlasTorrent\Services\Wiki\JackettDefinition::render('https://exemple.test');
    $test->assert('la définition mentionne le site fourni', str_contains($yaml, 'https://exemple.test'));
};
