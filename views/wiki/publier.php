<?php

declare(strict_types=1);

/**
 * Wiki — Publier un torrent.
 *
 * @var AtlasTorrent\Core\View\View $view
 * @var string $section
 * @var array<string, array{title: string, intro: string, icon: string}> $sections
 * @var string $heading
 * @var string $intro
 */

$view->extend('layouts.app');
$view->start('content');

ob_start();
?>
<section class="card settings__card">
    <h3 class="settings__section">Le parcours en cinq étapes</h3>
    <ol class="wiki-steps">
        <li>Créer le <code>.torrent</code> avec votre client, en le déclarant <strong>privé</strong>.</li>
        <li>Le déposer sur <a href="/upload">Uploader</a>, choisir une catégorie et décrire la release.</li>
        <li><strong>Remettre le fichier en seed</strong> depuis le <code>.torrent</code> que le site vous rend.</li>
        <li>Attendre le passage du staff : la publication reste en file de validation.</li>
        <li>Une fois validée, elle apparaît au catalogue et vos points commencent à courir.</li>
    </ol>
</section>

<section class="card settings__card settings__card--highlight">
    <h3 class="settings__section">L'étape que tout le monde rate</h3>
    <p class="settings__note">
        Le site <strong>vérifie que vous seedez</strong> avant de valider. Tant
        que le tracker ne voit pas votre client en seed sur cette release, la
        publication reste en attente — quelle que soit la qualité du reste.
    </p>
    <p class="settings__note">
        Le <code>.torrent</code> que vous avez créé et celui que le site vous
        rend ne sont pas identiques : le second porte votre passkey et les
        adresses d'announce. C'est <strong>celui-là</strong> qu'il faut charger
        dans le client, en pointant vers les fichiers déjà présents sur votre
        disque. Le client vérifie, trouve tout, et passe en seed sans rien
        retélécharger.
    </p>
</section>

<section class="card settings__card">
    <h3 class="settings__section">Plus simple : Veldra Upload</h3>
    <p class="settings__note">
        <strong>Veldra Upload</strong> est l'application officielle (Windows et
        Linux) qui prépare et publie vos torrents à votre place : lecture du
        dossier, titre, catégorie, fiche, création du <code>.torrent</code> et
        envoi au site. Elle ne vous pose que les questions auxquelles elle ne
        peut pas répondre seule. Le seed reste à votre charge, comme ci-dessus.
    </p>
    <ul class="wiki-list">
        <li>Téléchargez-la dans les <a href="https://github.com/veldra-opensource/veldra-upload/releases/latest" rel="noopener noreferrer" target="_blank">Releases</a> : <code>veldra-upload-windows-x86_64.exe</code> ou la version Linux, sans rien installer.</li>
        <li>Connectez-vous avec votre compte Veldra, choisissez le dossier à publier, puis relisez et validez.</li>
        <li>Première fois ? Suivez le <a href="/wiki/veldra-upload">tutoriel pas à pas</a>.</li>
    </ul>
</section>

<section class="card settings__card">
    <h3 class="settings__section">Ce que le formulaire exige</h3>

    <dl class="wiki-facts">
        <div class="wiki-facts__row">
            <dt>Titre</dt>
            <dd>obligatoire, 255 caractères au maximum</dd>
        </div>
        <div class="wiki-facts__row">
            <dt>Catégorie</dt>
            <dd>obligatoire</dd>
        </div>
        <div class="wiki-facts__row">
            <dt>Description</dt>
            <dd>obligatoire, entre 20 et 20 000 caractères</dd>
        </div>
        <div class="wiki-facts__row">
            <dt>Fichier</dt>
            <dd><code>.torrent</code>, marqué privé</dd>
        </div>
    </dl>

    <p class="settings__note">
        Un <code>.torrent</code> dont le hash existe déjà est refusé : le site
        détecte les doublons à la source, avant même la file de validation.
    </p>
</section>

<section class="card settings__card">
    <h3 class="settings__section">Convention de nommage vidéo</h3>
    <p class="settings__note">
        Le nom est ce qui rend une release trouvable — par les membres, et par
        Radarr ou Sonarr qui analysent le titre pour reconnaître un épisode.
        Un titre mal formé est une release invisible.
    </p>

    <?= $view->include('wiki.partials.code', [
        'code' => "Film — même codec audio sur les deux pistes\n  Titre.Original.2024.MULTi.2160p.BluRay.DDP5.1.HEVC-GROUPE\n\n"
            . "Film — codecs audio différents selon les pistes\n  Titre.Original.2024.MULTi.1080p.BluRay.x265-GROUPE\n\n"
            . "Série — un épisode\n  Titre.Serie.S02E05.MULTi.1080p.WEB-DL.x264-GROUPE\n\n"
            . "Série — un épisode d'une plateforme (ici Crunchyroll)\n  Titre.Serie.S01E12.VOSTFR.1080p.CR.WEB-DL.AAC.H264-GROUPE\n\n"
            . "Série — une saison complète\n  Titre.Serie.S02.MULTi.1080p.WEB-DL.x264-GROUPE",
        'language' => 'text',
        'label' => 'les exemples de nommage',
    ]) ?>

    <ul class="wiki-list">
        <li><strong>Saison et épisode au format <code>S02E05</code></strong> — c'est celui que reconnaissent les outils d'automatisation.</li>
        <li><strong>Année pour les films</strong> : elle départage les remakes et les titres homonymes.</li>
        <li><strong>Des points, pas des espaces</strong>, et pas de caractères accentués dans le nom de release.</li>
        <li><strong>Ordre des éléments</strong> — titre, année ou numéro de saison et d’épisode, langue, résolution, plateforme si connue, source, profondeur si indiquée, codec audio commun si connu, codec vidéo, puis groupe d’origine en suffixe si connu.</li>
        <li><strong>Plateforme</strong> — facultative, et seulement pour une source WEB (pas de plateforme sur un BluRay). Si vous la connaissez, mettez-la juste après la résolution et avant la source : <code>NF</code> (Netflix), <code>AMZN</code> (Amazon), <code>DSNP</code> (Disney+), <code>HMAX</code> (Max), <code>ATVP</code> (Apple TV+), <code>CR</code> (Crunchyroll). Le site ne peut pas la deviner : si vous l'omettez, personne ne la rajoutera à votre place.</li>
        <li><strong>Plusieurs langues</strong> — utilisez <code>MULTi</code> si les pistes sont dans plusieurs langues. Le choix de <code>MULTi</code> dépend des langues présentes.</li>
        <li><strong>Même codec audio sur toutes les pistes</strong> — indiquez-le une seule fois, avant le codec vidéo. Ajoutez la configuration des canaux lorsqu’elle est commune et vérifiée, comme <code>DDP5.1</code>.</li>
        <li><strong>Codecs audio différents selon les pistes</strong> — omettez la mention du codec audio dans le titre. Renseignez chaque codec dans les attributs et détaillez les pistes dans le NFO, le rapport technique ou la description.</li>
        <li><strong>Pack</strong> : <code>S02</code> pour une saison, <code>INTEGRALE</code> pour une série complète, à la place du numéro d'épisode.</li>
    </ul>
</section>

<section class="card settings__card">
    <h3 class="settings__section">Livres, BD et livres audio</h3>
    <p class="settings__note">
        Convention Veldra inspirée du nommage des releases, avec des points entre les
        informations et le groupe d'origine en suffixe lorsqu'il est connu.
        L'année est celle de l'édition publiée ; elle peut être omise si elle est inconnue.
    </p>
    <?= $view->include('wiki.partials.code', [
        'code' => "Livre numérique
  Auteur.Titre.2024.FRENCH.EPUB-GROUPE

"
            . "Bande dessinée
  Auteur.Serie.T03.2024.FRENCH.CBZ-GROUPE

"
            . "BD intégrale
  Auteur.Serie.Integrale.2024.FRENCH.PDF-GROUPE

"
            . "Livre audio
  Auteur.Titre.2024.FRENCH.AUDIOBOOK.M4B-GROUPE",
        'language' => 'text',
        'label' => 'les exemples de nommage des livres',
    ]) ?>
    <ul class="wiki-list">
        <li>Indiquez l'auteur, le titre, la langue et le format réel. Pour une BD, indiquez le tome ou l'intégrale si applicable.</li>
        <li>Pour un livre audio, précisez le narrateur et la durée dans la description si disponibles.</li>
        <li>Conservez le groupe original connu et omettez-le s'il est inconnu. Ne renseignez que les informations vérifiées.</li>
    </ul>
</section>

<section class="card settings__card">
    <h3 class="settings__section">Ce qui fait accepter une publication</h3>
    <ul class="wiki-list">
        <li><strong>Les identifiants externes</strong> — IMDB, TMDB ou TVDB. Sans eux, Radarr et Sonarr ne retrouvent la release que par son titre, ce qui est bien plus fragile.</li>
        <li><strong>Des captures</strong> — elles prouvent la qualité réelle mieux qu'une ligne de description. Elles sont converties en WebP et redimensionnées automatiquement.</li>
        <li><strong>Le NFO</strong>, s'il existe : il porte les informations techniques d'origine.</li>
        <li><strong>Les attributs</strong> — résolution, source, codec, langue. Ils alimentent les filtres du catalogue.</li>
        <li><strong>Une description utile</strong> : ce que contient la release, ce qui la distingue d'une autre déjà en ligne.</li>
    </ul>
</section>

<section class="card settings__card">
    <h3 class="settings__section">Après la mise en ligne</h3>
    <ul class="wiki-list">
        <li><strong>Restez en seed.</strong> Une release sans seeder meurt, et le site vous signale les essaims éteints.</li>
        <li>Vous pouvez publier <strong>au nom d'une team</strong>, et choisir d'afficher ou non votre pseudo.</li>
        <li>Une release marquée <strong>exclusive</strong> n'existe que sur ce site : ne cochez la case que si c'est vrai.</li>
        <li>Se désengager d'une publication est possible, mais retire alors le droit de la modifier ou de la retirer.</li>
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
