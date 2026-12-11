<?php

declare(strict_types=1);

use AtlasTorrent\Core\Config;
use AtlasTorrent\Core\Http\Request;
use AtlasTorrent\Core\Http\Response;
use AtlasTorrent\Middleware\SecurityHeaders;
use AtlasTorrent\Services\PublicUrl;

/**
 * Les en-têtes de sécurité, dont la consigne anti-indexation, sont appliqués
 * à chaque réponse à partir de la configuration réelle.
 */
return static function (TestRunner $test): void {
    $test->suite('En-têtes de sécurité');

    $config = new Config(dirname(__DIR__, 2) . '/config');
    $config->load();

    $middleware = new SecurityHeaders($config, new PublicUrl($config));
    $suivant = static fn (Request $request): Response => Response::html('<h1>ok</h1>');

    $reponse = $middleware->handle(Request::create('GET', '/'), $suivant);

    $test->same(
        'X-Robots-Tag : site non indexable',
        'noindex, nofollow, noarchive, noimageindex, max-image-preview:none',
        $reponse->headers()['x-robots-tag'] ?? null,
    );
    $test->same('X-Frame-Options conservé', 'DENY', $reponse->headers()['x-frame-options'] ?? null);
    $test->same('X-Content-Type-Options conservé', 'nosniff', $reponse->headers()['x-content-type-options'] ?? null);
    $test->same('Referrer-Policy conservé', 'no-referrer', $reponse->headers()['referrer-policy'] ?? null);
    $test->assert('CSP présente', isset($reponse->headers()['content-security-policy']));
    $test->assert('Strict-Transport-Security absent en clair', !isset($reponse->headers()['strict-transport-security']));

    // Ce qui décide de l'en-tête : l'adresse publique, pas APP_URL.
    // En production APP_URL contient une adresse IP ; PublicUrl l'écarte et
    // retombe sur le nom d'hôte servi aux membres, que seul le proxy fournit.
    $hoteInitial = $_SERVER['HTTP_HOST'] ?? null;
    $configIp = new Config(sys_get_temp_dir() . '/veldra-test-config-' . getmypid());
    @mkdir(sys_get_temp_dir() . '/veldra-test-config-' . getmypid(), 0777, true);
    file_put_contents(
        sys_get_temp_dir() . '/veldra-test-config-' . getmypid() . '/app.php',
        "<?php return ['url' => 'http://192.168.1.47'];",
    );
    $configIp->load();
    $publicIp = new PublicUrl($configIp);

    $_SERVER['HTTP_HOST'] = 'veldra.cc';
    $test->same('APP_URL en IP : l\'adresse publique reste le domaine', 'https://veldra.cc', $publicIp->base());

    $_SERVER['HTTP_HOST'] = '192.168.1.47';
    $test->same('appelé par l\'IP : on en reste à l\'adresse configurée, en clair', 'http://192.168.1.47', $publicIp->base());

    // En local, APP_URL nomme un hôte réel en clair : on respecte ce choix.
    $test->assert(
        'Strict-Transport-Security absent quand le site est configuré en clair',
        !isset($middleware->handle(Request::create('GET', '/'), $suivant)->headers()['strict-transport-security']),
    );

    if ($hoteInitial === null) {
        unset($_SERVER['HTTP_HOST']);
    } else {
        $_SERVER['HTTP_HOST'] = $hoteInitial;
    }
};
