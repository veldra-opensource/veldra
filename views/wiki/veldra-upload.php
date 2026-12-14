<?php

declare(strict_types=1);

/**
 * Wiki — Tutoriel Veldra Upload.
 *
 * Un parcours complet, de l'installation au seed, pour un membre qui n'a
 * jamais publié. Les noms de boutons sont ceux de l'application ; en cas de
 * doute, la page « Releases » du dépôt fait foi pour la version courante.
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
    <h3 class="settings__section">En bref</h3>
    <p class="settings__note">
        <strong>Veldra Upload</strong> est l'application officielle (Windows et
        Linux) pour publier sur Veldra. Elle lit vos fichiers, propose le
        titre aux normes, crée le <code>.torrent</code>, cherche la fiche du
        film ou de la série, puis envoie le tout au site. Vous ne répondez
        qu'aux questions qu'elle ne peut pas trancher seule.
    </p>
    <p class="settings__note">
        Le <strong>mode guidé</strong> est fait pour commencer : l'écran
        d'accueil pose une seule question — quel dossier publier — et vous
        conduit ensuite pas à pas.
    </p>
</section>

<section class="card settings__card">
    <h3 class="settings__section">1. Installer</h3>
    <ol class="wiki-steps">
        <li>Ouvrez la page <a href="https://github.com/veldra-opensource/veldra-upload/releases/latest" rel="noopener noreferrer" target="_blank">Releases</a> et prenez la <strong>dernière version</strong>. Les anciennes n'ont pas toutes le mode guidé.</li>
        <li>Windows : téléchargez le ZIP, <strong>extrayez tout</strong>, puis lancez <code>veldra-upload.exe</code> depuis le dossier extrait. L'exécutable seul <code>veldra-upload-windows-x86_64.exe</code> fonctionne aussi.</li>
        <li>Linux : téléchargez <code>veldra-upload-linux-x86_64</code>, rendez-le exécutable (<code>chmod +x</code>) et lancez-le.</li>
        <li>Windows peut afficher « Windows a protégé votre ordinateur » : l'application n'est pas signée. Cliquez sur <strong>Informations complémentaires</strong>, puis <strong>Exécuter quand même</strong>.</li>
    </ol>
</section>

<section class="card settings__card">
    <h3 class="settings__section">2. Se connecter au site</h3>
    <ol class="wiki-steps">
        <li>Le site Veldra s'affiche dans l'application. Connectez-vous avec votre compte, comme sur le navigateur.</li>
        <li>L'application propose <strong>« Se connecter automatiquement ? »</strong>. Répondez oui : le site vous demande de confirmer la création d'un accès limité à la publication, et il arrive tout seul dans l'application.</li>
        <li>L'application ne lit jamais ce que vous tapez sur le site (mot de passe, code secret) ni ses cookies.</li>
        <li>Vous pouvez retirer cet accès à tout moment dans <a href="/parametres/acces">Paramètres › Accès et API</a>.</li>
    </ol>
    <p class="settings__note">
        Sans connexion, l'application <strong>simule</strong> et n'envoie
        rien. Un compte trop récent ne peut pas encore publier : l'application
        vous le dit avant de commencer.
    </p>
</section>

<section class="card settings__card">
    <h3 class="settings__section">3. Publier en mode guidé</h3>
    <ol class="wiki-steps">
        <li><strong>Choisissez le dossier</strong> à publier, sur votre PC ou sur votre seedbox. S'il ne contient qu'une vidéo, elle est présélectionnée.</li>
        <li>Si le dossier n'a pas encore de <code>.torrent</code>, l'application propose de le créer (torrent <strong>privé</strong>) et enchaîne sur l'analyse.</li>
        <li><strong>Analyse :</strong> codecs, langues, sous-titres, résolution, rapport technique (NFO). Le titre est proposé aux normes de la <a href="/wiki/publier">convention de nommage</a>.</li>
        <li><strong>Fiche TMDB :</strong> l'application cherche le film ou la série. Vérifiez que c'est le bon.</li>
        <li><strong>Versions déjà présentes :</strong> dès que la fiche est identifiée, la liste des versions déjà en ligne s'affiche, avec leurs codecs et langues. Si la vôtre est identique à une existante, l'application vous prévient. Rien n'est bloqué : le staff est simplement informé.</li>
        <li><strong>À corriger :</strong> l'écran sépare ce que l'application a fait seule de ce qu'elle n'a pas pu deviner. Ne remplissez que cette seconde liste, une question à la fois.</li>
        <li><strong>Publier :</strong> une confirmation indique combien de torrents partent, vers quel site et avec quel compte. Les lignes en erreur ne sont jamais publiées.</li>
    </ol>
</section>

<section class="card settings__card settings__card--highlight">
    <h3 class="settings__section">4. Le seed : l'étape à ne pas oublier</h3>
    <p class="settings__note">
        La publication reste en attente tant que le tracker ne vous voit pas
        en seed. Après l'envoi, remettez la release en seed avec le
        <code>.torrent</code> <strong>rendu par le site</strong>, en pointant
        vers vos fichiers déjà présents : le client vérifie et passe en seed
        sans rien retélécharger.
    </p>
    <p class="settings__note">
        Si votre seedbox est connectée (qBittorrent, ruTorrent…),
        l'application peut envoyer le torrent au client à votre place depuis
        l'écran de bilan. Ensuite, le staff valide et la release apparaît au
        catalogue.
    </p>
</section>

<section class="card settings__card">
    <h3 class="settings__section">Les erreurs courantes</h3>
    <ul class="wiki-list">
        <li><strong>« Titre non conforme »</strong> : acceptez la proposition de l'application, ou corrigez à la main selon la <a href="/wiki/publier">convention</a>. Un titre avec des parenthèses, des tirets ou des mots libres est refusé.</li>
        <li><strong>La fiche TMDB n'est pas trouvée</strong> : collez le lien de la page TMDB du film. Vous pouvez aussi la compléter ensuite dans <strong>Modifier</strong>, avec les boutons d'import (description, classement, images).</li>
        <li><strong>Un attribut manque</strong> (source, codec, langue) : choisissez-le dans la liste. Pour un REMUX Blu-ray, la source est « BluRay Remux ».</li>
        <li><strong>La publication ne quitte pas la file</strong> : vérifiez que vous êtes bien en seed depuis le <code>.torrent</code> du site, pas depuis celui que vous aviez créé.</li>
        <li><strong>L'application semble figée pendant la création du torrent</strong> : sur une grosse release, le calcul peut durer longtemps. Le temps écoulé s'affiche.</li>
    </ul>
    <p class="settings__note">
        Toujours bloqué ? Posez la question sur le <a href="/forum">forum</a>
        avec une capture d'écran de l'étape et le numéro de version de
        l'application.
    </p>
</section>

<section class="card settings__card">
    <h3 class="settings__section">Préférez-vous le formulaire du site ?</h3>
    <p class="settings__note">
        Le formulaire <a href="/upload">Uploader</a> reste disponible, sans
        rien installer. Les règles sont les mêmes : voir
        <a href="/wiki/publier">Publier un torrent</a>.
    </p>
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
