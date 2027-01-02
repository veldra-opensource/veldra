<?php

declare(strict_types=1);

/**
 * File de validation des publications en attente.
 *
 * @var AtlasTorrent\Core\View\View $view
 * @var array<int, array<string, mixed>> $items
 * @var int $page
 * @var int $pages
 * @var int $total
 * @var array<int, array<string, mixed>> $recent
 * @var array<int, string> $seeds Statut de seed de l'auteur : seed, no_seed ou unknown.
 * @var array<int, string> $reminders Date de la dernière relance automatique, par publication.
 * @var string $authorFilter Pseudo dont on ne voit que les publications, vide pour tous.
 * @var list<array{username: string, total: int}> $authors Auteurs ayant des publications en attente.
 * @var string $csrfToken
 */

$view->extend('layouts.app');
$view->start('content');

// Preuve de seed : « soit tu seed, soit on valide pas ». Le badge rend la
// file lisible d'un coup d'œil ; le geste de validation est de toute façon
// refusé par le service sans preuve.
$SEED_LABELS = [
    'seed' => ['Seed confirmé — Prêt à examiner', 'badge--success'],
    'no_seed' => ['Non seedé — Validation bloquée', 'badge--warning'],
    'unknown' => ['Seed non vérifiable (tracker muet)', 'badge--neutral'],
];
?>
<header class="page__header">
    <div>
        <h1 class="page__title">Torrents en attente</h1>
        <p class="page__subtitle">
            <?= $total === 0
                ? 'Rien à relire pour le moment.'
                : e($total) . ' publication' . ($total > 1 ? 's' : '') . ' à relire : celles en seed d’abord, puis la plus ancienne en premier.' ?>
        </p>
    </div>
    <a class="button button--ghost button--small" href="/moderation/torrents/refuses">Torrents refusés</a>
</header>

<?php
$seedFilter ??= '';
$authorFilter ??= '';
$authors ??= [];
// Les liens des onglets gardent l'auteur choisi.
$lienFile = static function (string $seed) use ($authorFilter): string {
    $query = http_build_query(array_filter(['seed' => $seed, 'auteur' => $authorFilter], static fn (string $v): bool => $v !== ''));

    return '/moderation/torrents' . ($query === '' ? '' : '?' . $query);
};
?>
<?php if ((isset($seedCounts) && array_sum($seedCounts) > 0) || $authorFilter !== '') : ?>
    <section class="card">
        <form class="queue__author-filter" method="get" action="/moderation/torrents">
            <?php if ($seedFilter !== '') : ?>
                <input type="hidden" name="seed" value="<?= e($seedFilter) ?>">
            <?php endif; ?>
            <label class="queue__author-label" for="queue-author">Auteur</label>
            <input class="field__input queue__author-input" id="queue-author" type="text" name="auteur"
                   maxlength="50" list="queue-authors" autocomplete="off"
                   value="<?= e($authorFilter) ?>" placeholder="Voir un seul auteur">
            <datalist id="queue-authors">
                <?php foreach ($authors as $auteur) : ?>
                    <option value="<?= e($auteur['username']) ?>"><?= e($auteur['total']) ?> en attente</option>
                <?php endforeach; ?>
            </datalist>
            <button class="button button--ghost button--small" type="submit">Filtrer</button>
            <?php if ($authorFilter !== '') : ?>
                <a class="button button--ghost button--small"
                   href="<?= e('/moderation/torrents' . ($seedFilter === '' ? '' : '?seed=' . $seedFilter)) ?>">Tous les auteurs</a>
            <?php endif; ?>
        </form>
        <nav class="queue__seed-counts" aria-label="Filtrer les publications par état du seed">
            <?php foreach ([
                '' => ['Tous', array_sum($seedCounts) - ($seedCounts['correction'] ?? 0)],
                'seed' => ['Prêts à valider', $seedCounts['seed']],
                'no_seed' => ['Validation bloquée : sans seed', $seedCounts['no_seed']],
                'unknown' => ['Seed non vérifiable', $seedCounts['unknown']],
                'correction' => ['Correction demandée', $seedCounts['correction'] ?? 0],
            ] as $key => [$label, $count]) : ?>
                <a class="button button--small <?= $seedFilter === $key ? 'button--primary' : 'button--ghost' ?>"
                   href="<?= e($lienFile($key)) ?>"
                   <?= $seedFilter === $key ? 'aria-current="page"' : '' ?>>
                    <?= e($label) ?> (<?= e($count) ?>)
                </a>
            <?php endforeach; ?>
        </nav>
    </section>
<?php endif; ?>

<?php if ($items === []) : ?>
    <?= $view->include('components.empty', [
        'icon' => 'inbox',
        'title' => $authorFilter !== '' ? 'Rien en attente pour cet auteur' : ($seedFilter === '' ? 'La file est vide' : 'Aucune publication dans ce filtre'),
        'text' => $authorFilter !== ''
            ? 'Aucune publication de « ' . $authorFilter . ' » dans ce filtre. Choisissez « Tous les auteurs » pour revenir à la file complète.'
            : ($seedFilter === ''
            ? (($seedCounts['correction'] ?? 0) > 0
                ? 'Il ne reste que des publications en attente de correction : voir l’onglet « Correction demandée ».'
                : 'Toutes les publications ont été traitées.')
            : 'Choisissez Tous pour afficher les autres publications.'),
    ]) ?>
<?php else : ?>
    <form id="queue-bulk" method="post" action="/moderation/torrents/valider-masse" class="queue__bulk">
        <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
        <div class="queue__bulk-bar" data-queue-scope="<?= e($authorFilter) ?>">
            <label class="queue__select-all">
                <input type="checkbox" id="select-all" aria-label="Tout sélectionner">
                <span>Tout sélectionner</span>
            </label>
            <span class="queue__bulk-count" id="bulk-count">0 sélectionné(s)</span>
            <button class="button button--ghost button--small" type="button" id="bulk-clear-btn" hidden>
                Vider la sélection
            </button>
            <input class="field__input queue__bulk-intro" type="text" name="intro" maxlength="500"
                   placeholder="Mot pour l'auteur (facultatif, pour « Demander une correction »)"
                   aria-label="Mot d'introduction pour la demande de correction">
            <div class="queue__bulk-actions">
                <button class="button button--primary button--small" type="submit"
                        id="bulk-approve-btn" disabled>
                    Approuver la sélection
                </button>
                <button class="button button--ghost button--small" type="submit"
                        id="bulk-align-btn"
                        formaction="/moderation/torrents/aligner-source-masse"
                        title="Pour chaque publication cochée dont la source de fiche contredit le titre, met la fiche sur la source du titre">
                    Mettre les fiches sur les titres
                </button>
                <button class="button button--ghost button--small" type="submit"
                        id="bulk-correction-btn"
                        formaction="/moderation/torrents/demander-correction">
                    Demander une correction
                </button>
                <button class="button button--danger button--small" type="button"
                        id="bulk-reject-btn" disabled
                        data-confirm="Refuser tous les torrents sélectionnés ?">
                    Refuser la sélection
                </button>
            </div>
        </div>
    </form>

    <div class="queue">
        <?php foreach ($items as $item) : ?>
            <article class="card queue__item">
                <header class="queue__head">
                    <div class="queue__head-left">
                        <input type="checkbox" class="queue__checkbox" name="torrent_ids[]"
                               value="<?= e($item['id']) ?>" form="queue-bulk"
                               aria-label="Sélectionner <?= e($item['title']) ?>">
                        <div>
                            <h2 class="queue__title"><?= e($item['title']) ?></h2>
                            <?php if (($item['naming_suggestion'] ?? null) !== null) : ?>
                                <p class="queue__meta">
                                    <span class="badge badge--warning">Ordre à corriger</span>
                                    Titre conseillé : <code><?= e($item['naming_suggestion']) ?></code>
                                </p>
                                <form class="queue__title-fix" method="post"
                                      action="/moderation/torrents/<?= e($item['id']) ?>/titre">
                                    <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                                    <button class="button button--ghost button--small" type="submit">
                                        Appliquer ce titre
                                    </button>
                                </form>
                                <?php if (($seeds[(int) $item['id']] ?? '') === 'seed') : ?>
                                    <form class="queue__title-fix" method="post"
                                          action="/moderation/torrents/<?= e($item['id']) ?>/titre-et-valider">
                                        <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                                        <button class="button button--primary button--small" type="submit">
                                            Corriger et mettre en ligne
                                        </button>
                                    </form>
                                <?php endif; ?>
                            <?php endif; ?>
                            <form class="queue__rename" method="post"
                                  action="/moderation/torrents/<?= e($item['id']) ?>/renommer">
                                <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                                <input type="hidden" name="previous" value="<?= e($item['title']) ?>">
                                <input class="field__input queue__rename-input" type="text" name="title" maxlength="255"
                                       value="<?= e($item['title']) ?>" aria-label="Nouveau titre de <?= e($item['title']) ?>">
                                <button class="button button--ghost button--small" type="submit">Renommer</button>
                            </form>
                            <?php if (($item['correction_requested_at'] ?? null) !== null) : ?>
                                <p class="queue__meta">
                                    <span class="badge badge--neutral" title="Un message a été envoyé à l’auteur ; la publication reste en attente de sa réponse">
                                        Correction demandée — <?= e(relative_time((string) $item['correction_requested_at'])) ?>
                                    </span>
                                </p>
                            <?php endif; ?>
                            <?php foreach (($item['sheet_mismatch'] ?? []) as $divergence) : ?>
                                <p class="queue__meta">
                                    <span class="badge badge--danger" title="Le titre et la fiche cochée par l’auteur ne disent pas la même chose">
                                        Titre et fiche divergent — <?= e($divergence) ?>
                                    </span>
                                </p>
                            <?php endforeach; ?>
                            <?php if (($item['sheet_source_fix'] ?? null) !== null) : ?>
                                <form class="queue__title-fix" method="post"
                                      action="/moderation/torrents/<?= e($item['id']) ?>/aligner-source">
                                    <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                                    <button class="button button--ghost button--small" type="submit"
                                            title="Remplace la source de la fiche par celle du titre ; à utiliser si le titre est le bon">
                                        Mettre la fiche sur « <?= e($item['sheet_source_fix']) ?> »
                                    </button>
                                </form>
                            <?php endif; ?>
                            <?php if (($item['naming_missing'] ?? []) !== []) : ?>
                                <p class="queue__meta">
                                    <span class="badge badge--warning" title="Convention de nommage vidéo : voir le wiki, page Publier">
                                        Nommage incomplet : il manque <?= e(implode(', ', $item['naming_missing'])) ?>
                                    </span>
                                </p>
                            <?php endif; ?>
                            <?php if (($item['naming_site'] ?? null) !== null) : ?>
                                <p class="queue__meta">
                                    <span class="badge badge--warning" title="Un site n'est pas un groupe de publication">
                                        Nom de site à la place du groupe : <?= e($item['naming_site']) ?>
                                    </span>
                                </p>
                            <?php endif; ?>
                            <p class="queue__meta">
                                <?= e($item['category_name']) ?>
                                · <?= e(format_bytes((int) $item['size_bytes'])) ?>
                                · <?= e($item['file_count']) ?> fichier<?= (int) $item['file_count'] > 1 ? 's' : '' ?>
                                · par <?= e(
                                    ($item['uploader_retired_at'] ?? null) !== null
                                        ? 'Uploader retiré'
                                        : $item['uploader_name'],
                                    ) ?>
                                <?php if ($item['team_name'] !== null) : ?>
                                    pour <?= e($item['team_name']) ?>
                                <?php endif; ?>
                                · <?= e(relative_time((string) $item['created_at'])) ?>
                            </p>
                            <?php if (($item['sheet'] ?? []) !== []) : ?>
                                <dl class="queue-sheet" aria-label="Fiche renseignée par l’auteur">
                                    <?php foreach ($item['sheet'] as $groupe) : ?>
                                        <div class="queue-sheet__row">
                                            <dt class="queue-sheet__label"><?= e($groupe['group']) ?></dt>
                                            <dd class="queue-sheet__values"><?= e(implode(', ', $groupe['values'])) ?></dd>
                                        </div>
                                    <?php endforeach; ?>
                                </dl>
                            <?php else : ?>
                                <p class="queue__meta">
                                    <span class="badge badge--warning">Fiche vide : aucun attribut renseigné</span>
                                </p>
                            <?php endif; ?>
                            <?php if (($item['request_id'] ?? null) !== null) : ?>
                                <p class="queue__meta">
                                    Répond à la demande
                                    <a href="/demandes/<?= e($item['request_id']) ?>"><?= e($item['request_title']) ?></a>
                                    <?php if ($item['request_match'] === null) : ?>
                                        <span class="badge badge--warning">fiche non comparable : à confirmer</span>
                                    <?php elseif ((int) $item['request_match'] === 1) : ?>
                                        <span class="badge badge--success">même fiche TMDB</span>
                                    <?php else : ?>
                                        <span class="badge badge--danger">fiche TMDB différente : à confirmer</span>
                                    <?php endif; ?>
                                </p>
                            <?php endif; ?>
                        </div>
                    </div>

                    <?php if ((int) $item['is_exclusive'] === 1) : ?>
                        <span class="torrent__exclusive">Exclu revendiquée</span>
                    <?php endif; ?>

                    <?php
                    $seedStatus = $seeds[(int) $item['id']] ?? 'unknown';
                    $seed = $SEED_LABELS[$seedStatus] ?? $SEED_LABELS['unknown'];
                    ?>
                    <span class="badge <?= e($seed[1]) ?>" title="Preuve de seed exigée avant validation">
                        <?= e($seed[0]) ?>
                    </span>
                    <?php if ($seedStatus === 'no_seed' && isset($reminders[(int) $item['id']])) : ?>
                        <span class="queue__reminder" title="L’auteur a été prévenu automatiquement que sa publication n’est pas en seed">
                            Auteur relancé · <?= e(relative_time($reminders[(int) $item['id']])) ?>
                        </span>
                    <?php endif; ?>
                </header>

                <details class="queue__details">
                    <summary class="queue__summary">Lire la description</summary>
                    <div class="markdown"><?= $item['description_rendered'] ?></div>
                </details>

                <p class="queue__hash"><code><?= e($item['info_hash']) ?></code></p>

                <div class="queue__actions">
                    <form method="post" action="/moderation/torrents/<?= e($item['id']) ?>/valider">
                        <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                        <?php if ($seedStatus === 'seed') : ?>
                            <button class="button button--primary button--small" type="submit">Mettre en ligne</button>
                        <?php else : ?>
                            <button class="button button--small" type="submit" disabled
                                    title="<?= $seedStatus === 'no_seed'
                                        ? 'Aucun seed détecté pour l’auteur : il faut qu’il seede pour que la publication soit validée.'
                                        : 'Le tracker ne répond pas : vérifier la synchronisation avant de valider.' ?>">
                                Mettre en ligne
                            </button>
                        <?php endif; ?>
                    </form>

                    <form class="queue__reject" method="post"
                          action="/moderation/torrents/<?= e($item['id']) ?>/refuser">
                        <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                        <?php // Le motif part avec le refus : sans lui, l'auteur
                              // reçoit une décision qu'il ne peut pas corriger. ?>
                        <label class="sr-only" for="motif-<?= e($item['id']) ?>">Motif du refus</label>
                        <input class="field__input queue__reason" id="motif-<?= e($item['id']) ?>"
                               type="text" name="reason" maxlength="190"
                               placeholder="Motif transmis à l’auteur (facultatif)">
                        <button class="button button--danger button--small" type="submit"
                                data-confirm="Refuser cette publication ?">
                            Refuser
                        </button>
                    </form>
                </div>
            </article>
        <?php endforeach; ?>
    </div>

    <?= $view->include('components.pagination', [
        'url' => '/moderation/torrents',
        'query' => array_filter(['seed' => $seedFilter, 'auteur' => $authorFilter], static fn (string $v): bool => $v !== ''),
        'page' => $page,
        'pages' => $pages,
    ]) ?>
<?php endif; ?>
<?php if ($recent !== []) : ?>
    <section class="card queue__recent">
        <h3 class="settings__section">Dernières décisions</h3>
        <ul class="hub__recent">
            <?php foreach ($recent as $entry) : ?>
                <li class="hub__recent-item">
                    <strong><?= $view->include('partials.moderation-action', ['action' => $entry['action']]) ?></strong>
                    <span class="muted">
                        <?= e(\AtlasTorrent\Support\ModerationActor::name($entry['staff_name'], (string) $entry['action'])) ?>
                        · <?= e(relative_time((string) $entry['created_at'])) ?>
                    </span>
                    <?php if ($entry['detail'] !== null && $entry['detail'] !== '') : ?>
                        <span class="hub__recent-detail"><?= e($entry['detail']) ?></span>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>

        <p class="form-actions">
            <a class="button button--small button--ghost" href="/moderation/journal">
                Voir tout le journal
            </a>
        </p>
    </section>
<?php endif; ?>

<form id="queue-bulk-reject" method="post" action="/moderation/torrents/refuser-masse" class="queue__bulk-reject-form" hidden>
    <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
    <input type="hidden" name="torrent_ids" id="bulk-reject-ids" value="">
    <label class="field__label" for="bulk-reject-reason">Motif transmis aux auteurs</label>
    <input class="field__input" type="text" id="bulk-reject-reason" name="reason" maxlength="190"
           placeholder="Ex. : description insuffisante, catégorie incorrecte…">
    <div class="form__actions">
        <button class="button button--danger button--small" type="submit"
                data-confirm="Confirmer le refus de la sélection ?">
            Confirmer le refus
        </button>
        <button class="button button--ghost button--small" type="button" id="bulk-reject-cancel">
            Annuler
        </button>
    </div>
</form>
<?php $view->stop(); ?>
<?php $view->start('scripts'); ?>
<script src="/assets/js/torrent-queue.js" defer></script>
<?php $view->stop(); ?>
