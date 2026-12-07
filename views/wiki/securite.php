<?php

declare(strict_types=1);

/**
 * Wiki — Sécurité du compte.
 *
 * @var AtlasTorrent\Core\View\View $view
 * @var string $section
 * @var array<string, array{title: string, intro: string, icon: string}> $sections
 * @var string $heading
 * @var string $intro
 * @var array<string, int> $facts
 */

$view->extend('layouts.app');
$view->start('content');

ob_start();
?>
<section class="card settings__card">
    <h3 class="settings__section">Les cinq secrets de votre compte</h3>
    <p class="settings__note">
        Ils ne servent pas à la même chose et ne se protègent pas de la même
        façon. Les confondre est la première cause de compte compromis.
    </p>

    <div class="wiki-table-wrap">
        <table class="wiki-table">
            <thead>
                <tr><th>Secret</th><th>À quoi il sert</th><th>Si quelqu'un l'obtient</th></tr>
            </thead>
            <tbody>
                <tr>
                    <td><strong>Mot de passe</strong></td>
                    <td>Se connecter</td>
                    <td>Il entre dans le compte : choisissez-le long et unique.</td>
                </tr>
                <tr>
                    <td><strong>Codes de récupération</strong></td>
                    <td>Reprendre la main si vous perdez votre mot de passe</td>
                    <td>Ils permettent de changer le mot de passe.</td>
                </tr>
                <tr>
                    <td><strong>Passkey</strong></td>
                    <td>Vous identifier auprès du tracker, dans chaque <code>.torrent</code></td>
                    <td>Tout ce qu'il télécharge compte sur <em>votre</em> ratio.</td>
                </tr>
                <tr>
                    <td><strong>Jeton d'API / clé RSS</strong></td>
                    <td>Brancher Radarr, Sonarr ou un client sur le catalogue</td>
                    <td>Il porte votre passkey : même conséquence.</td>
                </tr>
            </tbody>
        </table>
    </div>
</section>

<section class="card settings__card settings__card--highlight">
    <h3 class="settings__section">La règle qui résume tout</h3>
    <p class="settings__note">
        <strong>Un fichier <code>.torrent</code> pris sur ce site ne se partage
        pas.</strong> Il contient votre passkey. Le donner à quelqu'un, c'est lui
        prêter votre compte : son trafic devient le vôtre, ses Hit &amp; Run
        aussi. Il en va de même d'un jeton d'API et d'une clé RSS.
    </p>
</section>

<section class="card settings__card">
    <h3 class="settings__section">Codes de récupération</h3>
    <p class="settings__note">
        À l'inscription, le site vous remet
        <strong><?= e($facts['recovery_codes']) ?> codes à usage unique</strong>.
        Ils ne sont affichés <strong>qu'une seule fois</strong>. Ce sont eux qui
        vous sauvent si vous perdez votre mot de passe.
    </p>
    <ul class="wiki-list">
        <li>Rangez-les hors de votre navigateur — un gestionnaire de mots de passe, ou du papier.</li>
        <li>Chaque code ne sert qu'une fois ; il est consommé à l'usage.</li>
        <li>Vous pouvez les régénérer depuis <a href="/parametres/securite">Réglages → Sécurité</a> : les anciens deviennent alors caducs.</li>
    </ul>
    <p class="settings__note">
        Sans eux, il faut passer par le staff, qui vérifiera que le compte est
        bien le vôtre.
    </p>
</section>

<section class="card settings__card">
    <h3 class="settings__section">Jetons d'API</h3>
    <ul class="wiki-list">
        <li><strong>Un jeton par outil.</strong> C'est ce qui permet d'en révoquer un sans casser les autres.</li>
        <li><strong>Nommez-les d'après leur usage</strong> — « Radarr », « Sonarr », « script maison ».</li>
        <li>La valeur n'est affichée <strong>qu'à la création</strong>.</li>
        <li>Un jeton oublié se révoque : dans le doute, révoquez et recréez.</li>
    </ul>
    <p class="settings__note">
        Tout se passe sur <a href="/parametres/acces">Réglages → Accès et API</a>.
        Voir aussi l'<a href="/wiki/api">aide API</a> pour la mise en place.
    </p>
</section>

<section class="card settings__card">
    <h3 class="settings__section">Accès au staff</h3>
    <p class="settings__note">
        Si votre compte donne accès à l'administration, une session ne suffit
        pas : le mot de passe est redemandé, et cette vérification ne vaut que
        <strong><?= e($facts['two_factor_hours']) ?> heures</strong>. Passé ce
        délai, il faut le ressaisir.
    </p>
    <p class="settings__note">
        Ce n'est pas de la méfiance envers vous : c'est ce qui limite les dégâts
        si une session reste ouverte sur une machine partagée.
    </p>
</section>

<section class="card settings__card">
    <h3 class="settings__section">En cas de doute</h3>
    <ol class="wiki-steps">
        <li>Changez le mot de passe.</li>
        <li><strong>Régénérez la passkey</strong> — les anciens <code>.torrent</code> cessent alors de fonctionner, il faut les recharger.</li>
        <li>Révoquez tous les jetons d'API et régénérez la clé RSS.</li>
        <li>Régénérez les codes de récupération.</li>
        <li>Prévenez le staff : un trafic anormal sur votre compte s'explique mieux à chaud.</li>
    </ol>
</section>
<?php
$body = ob_get_clean();

echo $view->include('wiki.partials.layout', [
    'heading' => $heading,
    'intro' => $intro,
    'section' => $section,
    'sections' => $sections,
    'body' => $body,
]);

$view->stop();
