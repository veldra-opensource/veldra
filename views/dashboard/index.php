<?php

declare(strict_types=1);

/**
 * Tableau de bord.
 *
 * Chaque bloc est une carte composée à partir de la bibliothèque de composants :
 * aucune structure HTML n'est réécrite ici.
 *
 * @var AtlasTorrent\Core\View\View $view
 * @var AtlasTorrent\Models\User $user
 * @var array{label: string, color: string|null} $role
 * @var array{value: float|null, display: string, state: string, label: string, gauge: int} $ratio
 * @var array{current: int, experience: int, needed: int, percent: int, remaining: int} $level
 * @var array{since: string, days: int, label: string} $seniority
 * @var array<int, array<string, mixed>> $badges
 * @var array{seeding: int, leeching: int, active: int} $activity
 * @var array{pending: int, cleared: int, expired: int, waived: int, cancelled: int}|null $hitAndRun
 * @var array<int, mixed> $notifications
 * @var array<int, mixed> $torrents
 * @var array{items: array<int, array<string, mixed>>, reached: int} $goals
 * @var array<int, array{id: int, title: string, ends_at: string, ends_in: string}> $events
 * @var array<int, array{conversation_id: int, subject: string, last_content: ?string, unread: int, partners: string, url: string}> $messages
 */

$view->extend('layouts.app');
$view->start('content');
?>
<header class="page__header">
    <div>
        <h1 class="page__title">Bonjour, <?= e($user->username) ?></h1>
        <p class="page__subtitle">Voici l'état de votre compte.</p>
    </div>
</header>

<?php if (($ownPendingCount ?? 0) > 0) : ?>
    <div class="alert alert--warning" role="status">
        <div>
            <strong>Important — envoyer un torrent ne suffit pas.</strong>
            <p>Vous avez <?= e($ownPendingCount) ?> publication(s) en attente. Démarrez leur partage dans votre client BitTorrent avec le tracker Veldra : sans seed confirmé, la validation est bloquée.</p>
            <a href="/upload#mes-envois">Voir le statut de mes publications</a>
        </div>
    </div>
<?php endif; ?>

<div class="dash">
    <?php
    // --- Identité --------------------------------------------------------
    ob_start(); ?>
    <div class="identity">
        <?= $view->include('components.avatar', [
            'username' => $user->username,
            'path' => $user->avatarPath,
            'size' => 'lg',
        ]) ?>

        <div>
            <p class="identity__name"><?= e($user->username) ?></p>

            <div class="identity__meta">
                <?= $view->include('components.badge', [
                    'label' => $role['label'],
                    'color' => $role['color'],
                ]) ?>
                <?= $view->include('components.badge', [
                    'label' => 'Niveau ' . $level['current'],
                    'tone' => 'info',
                ]) ?>
            </div>

            <p class="identity__since">
                Membre depuis <?= e($seniority['since']) ?>
            </p>

            <?php if ($badges !== []) : ?>
                <ul class="badge-list">
                    <?php foreach ($badges as $badge) : ?>
                        <li class="badge-list__item" title="<?= e($badge['description']) ?>">
                            <?= $view->include('components.icon', [
                                'name' => (string) $badge['icon'],
                                'class' => 'badge-list__icon',
                            ]) ?>
                            <?= e($badge['name']) ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </div>
    </div>
    <?php
    echo $view->include('components.card', [
        'body' => ob_get_clean(),
        'title' => 'Votre compte',
        'modifier' => 'featured',
        'class' => 'dash__identity animate-rise',
    ]);

    // --- Ratio -----------------------------------------------------------
    ob_start(); ?>
    <div class="ratio">
        <div class="ratio__gauge">
            <div class="gauge" data-gauge="<?= e($ratio['gauge']) ?>" data-state="<?= e($ratio['state']) ?>">
                <p class="gauge__content">
                    <span class="gauge__value"<?php if ($ratio['display'] !== '∞') : ?> data-counter="<?= e($ratio['value'] ?? 0) ?>" data-decimals="2"<?php endif; ?>>
                        <?= e($ratio['display']) ?>
                    </span>
                    <span class="gauge__label">Ratio</span>
                </p>
            </div>

            <p class="ratio__state ratio__state--<?= e($ratio['state']) ?>"><?= e($ratio['label']) ?></p>
        </div>

        <dl class="ratio__detail">
            <div class="ratio__line">
                <dt>Envoyé</dt>
                <dd><?= e(format_bytes($user->uploaded)) ?></dd>
            </div>
            <div class="ratio__line">
                <dt>Reçu</dt>
                <dd><?= e(format_bytes($user->downloaded)) ?></dd>
            </div>
            <div class="ratio__line">
                <dt>Temps de seed</dt>
                <dd><?= e(format_duration($user->seedtimeSeconds)) ?></dd>
            </div>
        </dl>
    </div>
    <?php
    echo $view->include('components.card', [
        'body' => ob_get_clean(),
        'title' => 'Ratio de partage',
        'action' => '<a class="button button--ghost button--small" href="/ratio">Détail</a>',
        'class' => 'dash__ratio animate-rise',
    ]);

    // --- Hit & Run -------------------------------------------------------
    ob_start(); ?>
    <div class="ratio">
        <dl class="ratio__detail">
            <div class="ratio__line">
                <dt>En cours</dt>
                <dd><?= e((string) ($hitAndRun['pending'] ?? 0)) ?></dd>
            </div>
            <div class="ratio__line">
                <dt>Expirés</dt>
                <dd><?= e((string) ($hitAndRun['expired'] ?? 0)) ?></dd>
            </div>
            <div class="ratio__line">
                <dt>Levés</dt>
                <dd><?= e((string) ($hitAndRun['waived'] ?? 0)) ?></dd>
            </div>
        </dl>
    </div>
    <?php
    echo $view->include('components.card', [
        'body' => ob_get_clean(),
        'title' => 'Hit & Run',
        'action' => '<a class="button button--ghost button--small" href="/parametres/hit-and-run">Détail</a>',
        'class' => 'dash__hr animate-rise',
    ]);

    // --- Progression -----------------------------------------------------
    ob_start(); ?>
    <div class="level">
        <p class="level__number"><?= e($level['current']) ?></p>

        <?= $view->include('components.progress', [
            'percent' => $level['percent'],
            'label' => 'Expérience',
            'value' => number_format($level['experience'], 0, ',', ' ') . ' / '
                . number_format($level['needed'], 0, ',', ' '),
        ]) ?>

        <p class="level__next">
            Encore <?= e(number_format($level['remaining'], 0, ',', ' ')) ?> XP
            avant le niveau <?= e($level['current'] + 1) ?>.
        </p>
    </div>
    <?php
    echo $view->include('components.card', [
        'body' => ob_get_clean(),
        'title' => 'Progression',
        'class' => 'dash__level animate-rise',
    ]);

    // --- Indicateurs -----------------------------------------------------
    // Volontairement différents de la carte Ratio, qui porte déjà les volumes
    // échangés et le temps de seed : répéter la même donnée à deux endroits
    // encombrerait la page sans rien apprendre.
    $indicateurs = [
        [
            'label' => 'Points bonus',
            'value' => number_format($user->bonusPoints, 0, ',', ' '),
            'icon' => 'coins',
            'tone' => 'accent',
            'hint' => 'Gagnés en seedant, échangeables en boutique',
            // Le bouton vit dans l'en-tête de la carte, à droite, comme celui
            // du ratio : sous le chiffre, il repoussait la carte plus bas que
            // ses voisines de la même rangée.
            'card_action' => '<a class="button button--ghost button--small" href="/boutique">Boutique</a>',
        ],
        [
            'label' => 'Réputation',
            'value' => number_format($user->reputation, 0, ',', ' '),
            'icon' => 'star',
            'tone' => 'warning',
            'hint' => 'Gagnée sur le forum',
            'link' => '/recompenses',
        ],
        [
            'label' => 'Ancienneté',
            'value' => $seniority['label'],
            'icon' => 'clock',
            'tone' => 'info',
            'hint' => 'Depuis ' . $seniority['since'],
        ],
    ];

    foreach ($indicateurs as $indicateur) {
        $actionCarte = $indicateur['card_action'] ?? null;
        unset($indicateur['card_action']);

        // Le libellé monte dans l'en-tête de la carte : il se lit alors au même
        // endroit que sur toutes les autres cartes du tableau de bord, en haut
        // à gauche, au lieu d'être posé à côté de l'icône au milieu du corps.
        $titre = $indicateur['label'];
        $indicateur['label'] = null;

        echo $view->include('components.card', [
            'body' => $view->include('components.stat-card', $indicateur),
            'title' => $titre,
            'action' => $actionCarte,
            'class' => 'dash__stat animate-rise',
        ]);
    }

    // --- Activité --------------------------------------------------------
    ob_start();

    if ($activity['active'] === 0) {
        echo $view->include('components.empty', [
            'icon' => 'share',
            'title' => 'Aucun transfert en cours',
            'text' => 'Lancez un torrent depuis le catalogue : il apparaîtra ici dès sa première annonce.',
        ]);
    } else { ?>
        <div class="activity">
            <div class="activity__cell">
                <p class="activity__value activity__value--seed"><?= e($activity['seeding']) ?></p>
                <p class="activity__label">En seed</p>
            </div>
            <div class="activity__cell">
                <p class="activity__value activity__value--leech"><?= e($activity['leeching']) ?></p>
                <p class="activity__label">En leech</p>
            </div>
            <div class="activity__cell">
                <p class="activity__value"><?= e($activity['active']) ?></p>
                <p class="activity__label">Actifs</p>
            </div>
        </div>
    <?php }

    echo $view->include('components.card', [
        'body' => ob_get_clean(),
        'title' => 'Activité de partage',
        'class' => 'dash__activity animate-rise',
    ]);

    // --- Fil d'activité --------------------------------------------------
    ob_start();

    if ($notifications === []) {
        echo $view->include('components.empty', [
            'icon' => 'inbox',
            'title' => 'Rien à signaler',
            'text' => 'Vos réponses de forum, torrents validés et récompenses apparaîtront ici.',
        ]);
    } else { ?>
        <div class="feed">
            <?php foreach ($notifications as $item) : ?>
                <div class="feed__item<?= !empty($item['read']) ? '' : ' feed__item--unread' ?>">
                    <span class="feed__dot" aria-hidden="true"></span>
                    <div>
                        <?php if (!empty($item['url'])) : ?>
                            <a class="feed__text feed__text--link" href="/notifications/<?= e($item['id']) ?>/lire">
                                <?= e($item['text']) ?>
                            </a>
                        <?php else : ?>
                            <p class="feed__text"><?= e($item['text']) ?></p>
                        <?php endif; ?>
                        <p class="feed__time"><?= e($item['time']) ?></p>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php }

    echo $view->include('components.card', [
        'body' => ob_get_clean(),
        'title' => 'Dernières activités',
        'class' => 'dash__feed animate-rise',
    ]);

    // --- Torrents --------------------------------------------------------
    ob_start();

    if ($torrents === []) {
        echo $view->include('components.empty', [
            'icon' => 'torrent',
            'title' => 'Rien à suggérer pour l’instant',
            'text' => 'Mettez des torrents en favori : les suggestions suivront vos goûts.',
        ]);
    } else { ?>
        <div class="torrents">
            <?php foreach ($torrents as $torrent) : ?>
                <?= $view->include('components.torrent-card', ['torrent' => $torrent]) ?>
            <?php endforeach; ?>
        </div>
    <?php }

    echo $view->include('components.card', [
        'body' => ob_get_clean(),
        'title' => 'Recommandé pour vous',
        'class' => 'dash__torrents animate-rise',
    ]);

    // --- Concours en cours ------------------------------------------------
    ob_start();

    if ($events === []) {
        echo $view->include('components.empty', [
            'icon' => 'trophy',
            'title' => 'Aucun concours en cours',
            'text' => 'Publiez, commentez ou gagnez des points bonus : le staff ouvre ses concours sur la page Événements.',
        ]);
    } else { ?>
        <ul class="mini-list">
            <?php foreach ($events as $event) : ?>
                <li class="mini-list__item">
                    <div>
                        <p class="mini-list__title"><?= e($event['title']) ?></p>
                        <p class="mini-list__meta">Fini <?= e($event['ends_in']) ?></p>
                    </div>
                    <a class="button button--ghost button--small" href="/evenements">Détail</a>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php }

    echo $view->include('components.card', [
        'body' => ob_get_clean(),
        'title' => 'Concours en cours',
        'class' => 'dash__events animate-rise',
    ]);

    // --- Derniers messages --------------------------------------------------
    ob_start();

    if ($messages === []) {
        echo $view->include('components.empty', [
            'icon' => 'inbox',
            'title' => 'Aucun message privé',
            'text' => 'Écrivez à un membre depuis son profil : la conversation s\'affichera ici.',
        ]);
    } else { ?>
        <ul class="mini-list">
            <?php foreach ($messages as $message) : ?>
                <li class="mini-list__item">
                    <div>
                        <p class="mini-list__title">
                            <?= e($message['subject']) ?>
                            <?php if ($message['unread'] > 0) : ?>
                                <span class="badge badge--info"><?= e((string) $message['unread']) ?></span>
                            <?php endif; ?>
                        </p>
                        <p class="mini-list__meta"><?= e($message['partners']) ?></p>
                    </div>
                    <a class="button button--ghost button--small" href="<?= e($message['url']) ?>">Ouvrir</a>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php }

    echo $view->include('components.card', [
        'body' => ob_get_clean(),
        'title' => 'Messages privés',
        'class' => 'dash__messages animate-rise',
    ]);

    // --- Objectifs ----------------------------------------------------------
    ob_start();

    if ($goals['items'] === []) {
        echo $view->include('components.empty', [
            'icon' => 'target',
            'title' => 'Aucun objectif pour le moment',
            'text' => 'Le staff définit ses objectifs communautaires dans la modération : ils apparaîtront ici.',
        ]);
    } else { ?>
        <div class="goals">
            <?php foreach ($goals['items'] as $goal) : ?>
                <div class="goals__item">
                    <div class="goals__head">
                        <p class="goals__title"><?= e($goal['title']) ?></p>
                        <?php if ($goal['reached']) : ?>
                            <span class="badge badge--success">Atteint</span>
                        <?php endif; ?>
                    </div>
                    <?php if ($goal['description'] !== null) : ?>
                        <p class="goals__desc"><?= e($goal['description']) ?></p>
                    <?php endif; ?>
                    <?= $view->include('components.progress', [
                        'percent' => $goal['percent'],
                        'label' => $goal['display'] . ' / ' . $goal['target_display'],
                        'value' => $goal['percent'] . ' %',
                    ]) ?>
                </div>
            <?php endforeach; ?>
        </div>
    <?php }

    echo $view->include('components.card', [
        'body' => ob_get_clean(),
        'title' => $goals['reached'] > 0
            ? 'Objectifs — ' . $goals['reached'] . ' atteint' . ($goals['reached'] > 1 ? 's' : '')
            : 'Objectifs',
        'class' => 'dash__goals animate-rise',
    ]);

    // --- Accès rapides ------------------------------------------------------
    ob_start(); ?>
    <div class="quick-actions">
        <?php
        $actions = [
            ['href' => '/catalogue', 'shortcut' => 't', 'label' => 'Catalogue', 'icon' => 'torrent'],
            ['href' => '/forum', 'shortcut' => 'f', 'label' => 'Forum', 'icon' => 'forum'],
            ['href' => '/messages', 'shortcut' => 'm', 'label' => 'Messages', 'icon' => 'message'],
            ['href' => '/jeux', 'shortcut' => 'j', 'label' => 'Jeux', 'icon' => 'gamepad'],
            ['href' => '/boutique', 'shortcut' => 'b', 'label' => 'Boutique', 'icon' => 'coins'],
            ['href' => '/classements', 'shortcut' => 'r', 'label' => 'Classements', 'icon' => 'star'],
        ];
        foreach ($actions as $action) : ?>
            <?php
            // Le raccourci reste actif par `data-shortcut` : seule son
            // étiquette disparaît. Les touches sont rappelées dans la fenêtre
            // « Touches utiles », qui est l'endroit où on les cherche.
            ?>
            <a class="quick-actions__item" href="<?= e($action['href']) ?>" data-shortcut="<?= e($action['shortcut']) ?>">
                <?= $view->include('components.icon', ['name' => $action['icon'], 'class' => 'quick-actions__icon']) ?>
                <span><?= e($action['label']) ?></span>
            </a>
        <?php endforeach; ?>
        <button class="quick-actions__item quick-actions__item--help" type="button" data-quick-help>
            <?= $view->include('components.icon', ['name' => 'help', 'class' => 'quick-actions__icon']) ?>
            <span>Touches utiles</span>
        </button>
    </div>
    <?php
    echo $view->include('components.card', [
        'body' => ob_get_clean(),
        'title' => 'Accès rapides',
        'action' => '<button class="button button--ghost button--small" type="button" data-quick-help>Touches (?)</button>',
        'class' => 'dash__actions animate-rise',
    ]);
    ?>
</div>

<dialog class="help-modal" data-quick-help>
    <div class="help-modal__header">
        <h2 class="help-modal__title">Raccourcis clavier</h2>
        <button class="help-modal__close" type="button" data-quick-help-close aria-label="Fermer">
            <?= $view->include('components.icon', ['name' => 'close']) ?>
        </button>
    </div>
    <p class="help-modal__text">
        Appuyez sur une touche hors d'un champ de saisie pour rejoindre la page.
        <kbd>Ctrl</kbd> + <kbd>K</kbd> place le curseur dans la recherche.
    </p>
    <div class="table">
        <table>
            <tbody>
                <tr><td><kbd>t</kbd></td><td>Catalogue</td></tr>
                <tr><td><kbd>f</kbd></td><td>Forum</td></tr>
                <tr><td><kbd>m</kbd></td><td>Messages privés</td></tr>
                <tr><td><kbd>j</kbd></td><td>Jeux</td></tr>
                <tr><td><kbd>b</kbd></td><td>Boutique</td></tr>
                <tr><td><kbd>r</kbd></td><td>Classements</td></tr>
                <tr><td><kbd>?</kbd></td><td>Cette fenêtre</td></tr>
                <tr><td><kbd>Ctrl</kbd> + <kbd>K</kbd></td><td>Recherche</td></tr>
            </tbody>
        </table>
    </div>
    <div class="help-modal__footer">
        <button class="button button--primary" type="button" data-quick-help-close>Fermer</button>
    </div>
</dialog>
<?php $view->stop(); ?>
