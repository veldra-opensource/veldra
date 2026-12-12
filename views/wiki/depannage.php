<?php

declare(strict_types=1);

/**
 * Wiki — Dépannage.
 *
 * Une page de symptômes, pas de fonctionnalités : c'est ainsi qu'on la
 * consulte. Chaque entrée va de la cause la plus fréquente à la plus rare, pour
 * qu'on s'arrête dès que c'est réglé.
 *
 * @var AtlasTorrent\Core\View\View $view
 * @var string $section
 * @var array<string, array{title: string, intro: string, icon: string}> $sections
 * @var string $heading
 * @var string $intro
 */

/**
 * Pannes courantes.
 *
 * Les causes portent un balisage volontaire (<code>, liens) : ce sont des
 * littéraux écrits ici, jamais une donnée reçue. Elles sont donc rendues
 * telles quelles, contrairement à tout ce qui vient de l'extérieur.
 *
 * @var list<array{titre: string, causes: list<string>}> $pannes
 */
$pannes = [
    [
        'titre' => 'Mon torrent ne démarre pas',
        'causes' => [
            'Le torrent n’a aucun seeder — la fiche l’indique. Signalez l’essaim éteint plutôt que d’attendre.',
            'Le <code>.torrent</code> a été téléchargé avant une régénération de passkey : reprenez-le depuis la fiche.',
            'Votre compte est sous restriction de téléchargement : vérifiez votre ratio.',
            'Le port de votre client est fermé. Sans redirection, vous ne recevez que des connexions sortantes, et l’essaim démarre plus lentement.',
            'Votre client bloque les trackers non chiffrés, ou l’inverse.',
        ],
    ],
    [
        'titre' => 'Sonarr ou Radarr ne trouve rien',
        'causes' => [
            'Les catégories ne sont pas cochées dans l’indexeur : 2000 pour les films, 5000 pour les séries.',
            'Le jeton d’API a été révoqué ou recopié incomplet. Testez l’indexeur, l’erreur est explicite.',
            'La recherche porte sur un titre que le catalogue n’a pas — essayez la même recherche sur le site.',
            'Le filtre adulte de votre compte masque la catégorie visée : il s’applique aussi à l’API.',
            'Pour un épisode précis, le nommage de la release doit contenir <code>S02E05</code> ; un titre exotique ne sera pas reconnu.',
        ],
    ],
    [
        'titre' => 'Mon ratio ne bouge pas',
        'causes' => [
            'Les compteurs viennent du tracker et se mettent à jour à chaque annonce, pas en temps réel. Comptez un moment.',
            'Votre client est en pause, ou a fini de vérifier sans repasser en seed.',
            'Vous seedez un torrent que personne ne télécharge : sans demande, il n’y a pas d’upload.',
            'Le téléchargement était en freeleech : il ne compte pas dans le download, c’est normal.',
            'Le <code>.torrent</code> chargé ne vient pas de ce site : il n’annonce pas à notre tracker.',
        ],
    ],
    [
        'titre' => 'On me signale un Hit & Run que je ne comprends pas',
        'causes' => [
            'Seul le temps annoncé au tracker compte. Un client fermé, en veille ou hors ligne n’annonce plus.',
            'Le temps est cumulé et non consécutif : consultez le décompte réel sur <a href="/parametres/hit-and-run">Réglages → Hit &amp; Run</a>.',
            'Vous avez supprimé le torrent du client avant la fin de l’obligation.',
            'Vous avez seulement récupéré le .torrent (cross-seed, Prowlarr) sans rien télécharger : à l’échéance, sans aucun octet téléchargé, l’obligation est levée.',
            'Un téléchargement freeleech n’engage rien : si l’obligation existe, c’est qu’il ne l’était pas au moment du téléchargement.',
        ],
    ],
    [
        'titre' => 'Je ne reçois pas mes notifications',
        'causes' => [
            'Le type concerné est décoché dans <a href="/parametres/notifications">Réglages → Notifications</a>.',
            'Pour les notifications push, le navigateur doit avoir accordé la permission — et le push doit être activé sur le site.',
            'Les notifications push n’existent pas sur iOS hors application installée depuis l’écran d’accueil.',
        ],
    ],
    [
        'titre' => 'Ma publication reste en attente',
        'causes' => [
            'Le site vérifie que vous seedez avant de valider : chargez le <code>.torrent</code> rendu par le site et laissez le client passer en seed.',
            'La description fait moins de 20 caractères, ou la catégorie est absente.',
            'Un torrent au même hash existe déjà.',
            'La file est simplement longue : le staff passe manuellement.',
        ],
    ],
    [
        'titre' => 'Je n’arrive plus à joindre le site',
        'causes' => [
            'Le résolveur DNS de votre fournisseur d’accès peut ne pas répondre correctement : voyez l’<a href="/wiki/dns">aide DNS</a>.',
            'Videz le cache DNS de votre machine après tout changement.',
            'Testez depuis un autre réseau — 4G plutôt que Wi-Fi — pour distinguer une panne du site d’un problème local.',
        ],
    ],
    [
        'titre' => 'Je suis bloqué sur l’écran de vérification du mot de passe',
        'causes' => [
            'Le mot de passe demandé est celui de votre compte, celui de la connexion.',
            'Après plusieurs erreurs, le compte est bloqué quelques minutes : patientez avant de réessayer.',
            'Si vous l’avez perdu, vos codes de récupération servent exactement à ce cas.',
        ],
    ],
];

$view->extend('layouts.app');
$view->start('content');

ob_start();
?>
<section class="card settings__card">
    <p class="settings__note">
        Chaque panne est listée de la cause la plus fréquente à la plus rare :
        parcourez dans l'ordre et arrêtez-vous dès que c'est réglé. Si rien ne
        correspond, écrivez au staff via
        <a href="/contacter-le-staff">Contacter le staff</a>.
    </p>
</section>

<?php foreach ($pannes as $panne) : ?>
    <section class="card settings__card">
        <h3 class="settings__section"><?= e($panne['titre']) ?></h3>
        <ol class="wiki-steps">
            <?php foreach ($panne['causes'] as $cause) : ?>
                <li><?= $cause ?></li>
            <?php endforeach; ?>
        </ol>
    </section>
<?php endforeach; ?>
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
