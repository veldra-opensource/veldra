<?php

declare(strict_types=1);

/**
 * Wiki — Ratio et Hit & Run.
 *
 * Tous les chiffres viennent de la configuration : recopiés ici, ils
 * mentiraient au premier réglage changé.
 *
 * @var AtlasTorrent\Core\View\View $view
 * @var string $section
 * @var array<string, array{title: string, intro: string, icon: string}> $sections
 * @var string $heading
 * @var string $intro
 * @var array<string, int|float|bool|string> $facts
 */

$view->extend('layouts.app');
$view->start('content');

ob_start();
?>
<section class="card settings__card">
    <h3 class="settings__section">Le ratio en une phrase</h3>
    <p class="settings__note">
        Le ratio est votre solde de partage : chaque tranche de 10 Go envoyée
        ajoute 1, chaque tranche de 10 Go téléchargée retire 1. Partager 10 Go
        donne donc un ratio de 1 ; en télécharger ensuite 10 Go le ramène à 0.
        Le site n'exige pas 1 — il exige de ne pas prendre sans jamais rendre.
    </p>

    <dl class="wiki-facts">
        <div class="wiki-facts__row">
            <dt>Ratio minimum pour télécharger</dt>
            <dd>
                <?php if ($facts['min_ratio_download'] > 0) : ?>
                    <strong><?= e($facts['min_ratio_download']) ?></strong>
                <?php else : ?>
                    <strong>aucun</strong>
                <?php endif; ?>
            </dd>
        </div>
        <div class="wiki-facts__row">
            <dt>Ratio minimum pour publier</dt>
            <dd><strong>aucun</strong></dd>
        </div>
    </dl>

    <?php if ($facts['min_ratio_download'] > 0) : ?>
        <p class="settings__note">
            Sous le seuil, le téléchargement se coupe — le compte reste entier,
            le forum et la messagerie continuent de fonctionner. Remonter le
            ratio le rétablit, sans intervention du staff. Un compte qui n'a
            encore rien téléchargé n'a pas de ratio : le seuil ne lui est pas
            opposé.
        </p>
    <?php endif; ?>

    <p class="settings__note">
        <strong>Publier n'exige aucun ratio.</strong> Quelqu'un qui apporte du
        contenu au catalogue rend déjà service : lui fermer la porte au motif
        qu'il n'a pas assez seedé serait contre-productif.
    </p>
</section>

<section class="card settings__card">
    <h3 class="settings__section">Le Hit &amp; Run</h3>
    <p class="settings__note">
        Un « hit and run », c'est prendre un torrent puis disparaître aussitôt.
        Le site ne l'interdit pas par principe : il demande simplement de laisser
        le fichier disponible un moment, pour que le suivant le trouve.
    </p>

    <dl class="wiki-facts">
        <div class="wiki-facts__row">
            <dt>Seed exigé après un téléchargement</dt>
            <dd><strong><?= e($facts['seedtime_hours']) ?> heures</strong></dd>
        </div>
        <div class="wiki-facts__row">
            <dt>Délai pour l'atteindre</dt>
            <dd><strong><?= e($facts['grace_days']) ?> jours</strong></dd>
        </div>
        <div class="wiki-facts__row">
            <dt>Fréquence d'évaluation</dt>
            <dd>toutes les <?= e($facts['evaluate_hours']) ?> heures</dd>
        </div>
    </dl>

    <p class="settings__note">
        Les <?= e($facts['seedtime_hours']) ?> heures sont cumulées, pas
        consécutives : éteindre sa machine la nuit ne remet rien à zéro. Seul le
        temps réellement annoncé au tracker compte — un client fermé n'annonce
        plus, et ce temps-là ne compte pas.
    </p>
</section>

<?php if ($facts['skip_on_freeleech']) : ?>
    <section class="card settings__card settings__card--highlight">
        <h3 class="settings__section">Le freeleech n'engage à rien</h3>
        <p class="settings__note">
            Un téléchargement gratuit ne crée <strong>aucune obligation de
            seed</strong>. Que la gratuité vienne du torrent lui-même, d'un
            freeleech global ou de votre freeleech personnel, le résultat est le
            même : pas de Hit &amp; Run possible dessus.
        </p>
        <p class="settings__note">
            C'est délibéré : exiger du seed sur ce que le site offre serait un
            faux positif. Si votre ratio est fragile, guettez les périodes de
            freeleech — c'est le moyen le plus simple de télécharger sans risque.
        </p>
    </section>
<?php endif; ?>

<?php if ((int) $facts['min_download_percent'] > 0): ?>
    <section class="card settings__card">
        <h3 class="settings__section">Récupérer un .torrent n'est pas télécharger</h3>
        <p class="settings__note">
            Le Hit &amp; Run ne compte que ce que vous avez <strong>réellement
            téléchargé</strong>, mesuré par le tracker. Si, à l'échéance, vous
            avez reçu moins de <strong><?= e($facts['min_download_percent']) ?> %</strong>
            du torrent, l'obligation est simplement annulée.
        </p>
        <p class="settings__note">
            Un .torrent récupéré par un outil de cross-seed ou par Sonarr/Radarr
            sans jamais être lancé, un cross-seed sur des fichiers que vous
            aviez déjà : aucun de ces cas ne peut vous valoir un Hit &amp; Run.
        </p>
    </section>
<?php endif; ?>

<section class="card settings__card">
    <h3 class="settings__section">Récupérer un .torrent n'est pas télécharger</h3>
    <p class="settings__note">
        Un outil de cross-seed ou un indexeur (Prowlarr) récupère le
        <code>.torrent</code> sans rien télécharger. Si, à l'échéance, le
        tracker n'a compté <strong>aucun octet téléchargé</strong> sur ce
        torrent, l'obligation est levée : ni dette, ni sanction.
    </p>
</section>

<section class="card settings__card">
    <h3 class="settings__section">Le sursis si vous avez vraiment seedé</h3>
    <p class="settings__note">
        Une connexion instable fait manquer des annonces au tracker, et votre
        temps réel se retrouve sous-évalué. Le site en tient compte : si vous
        avez atteint au moins <strong><?= e($facts['progress_percent']) ?> %</strong>
        du temps requis sans franchir le seuil à l'échéance, vous gagnez
        <strong><?= e($facts['progress_grace_days']) ?> jours supplémentaires</strong>
        avant toute sanction.
    </p>
    <p class="settings__note">
        Ce sursis est accordé <strong>une seule fois</strong> par obligation, et
        automatiquement — rien à demander.
    </p>
</section>

<section class="card settings__card">
    <h3 class="settings__section">Ce qui arrive en cas de manquement</h3>
    <p class="settings__note">
        L'escalade suit le nombre d'infractions, pas leur gravité. Aucune
        sanction n'est définitive.
    </p>

    <div class="wiki-table-wrap">
        <table class="wiki-table">
            <thead>
                <tr><th>Infraction</th><th>Conséquence</th></tr>
            </thead>
            <tbody>
                <tr><td>1<sup>re</sup></td><td>Rappel</td></tr>
                <tr><td>2<sup>e</sup></td><td>Avertissement</td></tr>
                <tr><td>3<sup>e</sup></td><td>Avertissement sévère</td></tr>
                <tr>
                    <td><?= e($facts['restriction_from']) ?><sup>e</sup> et suivantes</td>
                    <td>Restriction du compte (niveau 1, surveillance)</td>
                </tr>
            </tbody>
        </table>
    </div>

    <p class="settings__note">
        Les infractions <strong>s'effacent au bout de
        <?= e($facts['decay_days']) ?> jours</strong>. Un manquement isolé
        d'il y a longtemps ne pèse pas comme une récidive récente : un compte
        assaini depuis un an repart de zéro.
    </p>
</section>

<section class="card settings__card">
    <h3 class="settings__section">Les réflexes qui évitent tout ça</h3>
    <ul class="wiki-list">
        <li>Laisser le client torrent ouvert après un téléchargement — c'est tout ce qu'on vous demande.</li>
        <li>Privilégier le freeleech quand le ratio est fragile : aucune obligation à la clé.</li>
        <li>Suivre vos obligations en cours sur <a href="/parametres/hit-and-run">Réglages → Hit &amp; Run</a>.</li>
        <li>Seeder les torrents peu partagés : ils rapportent plus de points bonus, et remontent le ratio plus vite.</li>
        <li>Ne pas supprimer un torrent du client tant que l'obligation court.</li>
    </ul>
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
