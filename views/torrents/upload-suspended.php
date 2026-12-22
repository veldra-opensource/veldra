<?php

declare(strict_types=1);

/**
 * Page d'envoi d'un membre dont les envois sont suspendus par le staff.
 *
 * @var AtlasTorrent\Core\View\View $view
 */

$view->extend('layouts.app');
$view->start('content');
?>
<header class="page__header">
    <h1 class="page__title">Envois suspendus</h1>
</header>

<section class="card">
    <p>Le staff a suspendu tes envois de torrents. Tu peux toujours consulter le site, télécharger, et modifier tes torrents déjà publiés.</p>
    <p class="muted">Écris au staff si tu veux comprendre la raison ou discuter de la levée de la suspension.</p>
    <p><a class="button button--ghost" href="/messages">Écrire au staff</a></p>
</section>
<?php $view->stop(); ?>
