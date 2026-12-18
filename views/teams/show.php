<?php

declare(strict_types=1);

/**
 * Fiche d'une team : présentation, membres et torrents publiés.
 *
 * @var AtlasTorrent\Core\View\View $view
 * @var array<string, mixed> $team
 * @var array<int, array<string, mixed>> $members
 * @var array<int, array<string, mixed>> $upcoming
 * @var bool $isMember
 * @var bool $isLeader
 * @var bool $hasRequested
 * @var array<int, array<string, mixed>> $joinRequests
 * @var array<string, mixed> $torrents
 * @var callable(string): bool $can
 * @var string $csrfToken
 */

$view->extend('layouts.app');
$view->start('content');

$items = $torrents['items'] ?? [];
$page = (int) ($torrents['page'] ?? 1);
$pages = (int) ($torrents['pages'] ?? 1);
$total = (int) ($torrents['total'] ?? 0);
$slug = (string) $team['slug'];
$markClass = (string) ($team['animation_class'] ?? '');
$hasRequested ??= false;
$joinRequests ??= [];
?>
<header class="page__header">
    <div class="team__head team__head--large">
        <span class="team__mark team__mark--large<?= e($markClass) ?>" data-badge-color="<?= e((string) $team['color']) ?>" aria-hidden="true"></span>
        <div>
            <h1 class="page__title"><?= e($team['name']) ?></h1>
            <?php if ($team['description'] !== null && $team['description'] !== '') : ?>
                <p class="page__subtitle"><?= e($team['description']) ?></p>
            <?php endif; ?>
        </div>
    </div>

    <div class="page__header-actions">
        <?php if ($isLeader) : ?>
            <a class="button button--ghost button--small" href="/teams/<?= e($slug) ?>/personnaliser">
                <?= $view->include('components.icon', ['name' => 'settings', 'class' => 'button__icon']) ?>
                Personnaliser
            </a>
        <?php endif; ?>

        <?php if ($isMember) : ?>
            <form method="post" action="/teams/<?= e($slug) ?>/quitter">
                <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                <button class="button button--ghost button--small" type="submit">Quitter la team</button>
            </form>
        <?php elseif ($hasRequested) : ?>
            <span class="badge badge--neutral">Demande envoyée au responsable</span>
            <form method="post" action="/teams/<?= e($slug) ?>/annuler-demande">
                <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                <button class="button button--ghost button--small" type="submit">Annuler ma demande</button>
            </form>
        <?php else : ?>
            <form method="post" action="/teams/<?= e($slug) ?>/rejoindre">
                <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                <button class="button button--primary button--small" type="submit">Demander à rejoindre</button>
            </form>
        <?php endif; ?>
    </div>
</header>

<section class="team-stats">
    <?= $view->include('components.stat-card', [
        'icon' => 'users',
        'label' => 'Membres',
        'value' => (string) count($members),
    ]) ?>
    <?= $view->include('components.stat-card', [
        'icon' => 'torrent',
        'label' => 'Torrents publiés',
        'value' => (string) $total,
    ]) ?>
    <?= $view->include('components.stat-card', [
        'icon' => 'clock',
        'label' => 'Créée le',
        'value' => short_date($team['created_at'] ?? null),
    ]) ?>
</section>

<?php if ($isLeader && $joinRequests !== []) : ?>
    <section class="card team-join-requests">
        <header class="card__header">
            <h2 class="card__title">Demandes d'adhésion</h2>
        </header>

        <ul class="member-list">
            <?php foreach ($joinRequests as $candidat) : ?>
                <li class="member">
                    <?= $view->include('components.avatar', [
                        'username' => (string) $candidat['username'],
                        'path' => $candidat['avatar_path'] !== null ? (string) $candidat['avatar_path'] : null,
                    ]) ?>
                    <div class="member__body">
                        <p class="member__name"><?= e($candidat['username']) ?></p>
                        <p class="member__meta">Demande du <?= e(short_date($candidat['created_at'] ?? null)) ?></p>
                    </div>
                    <div class="member__actions">
                        <form method="post" action="/teams/<?= e($slug) ?>/membres/<?= (int) $candidat['id'] ?>/accepter">
                            <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                            <button class="button button--primary button--small" type="submit">Accepter</button>
                        </form>
                        <form method="post" action="/teams/<?= e($slug) ?>/membres/<?= (int) $candidat['id'] ?>/refuser">
                            <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                            <button class="button button--ghost button--small" type="submit">Refuser</button>
                        </form>
                    </div>
                </li>
            <?php endforeach; ?>
        </ul>
    </section>
<?php endif; ?>

<div class="team-layout">
    <section class="card">
        <header class="card__header">
            <h2 class="card__title">Membres</h2>
        </header>

        <?php if ($members === []) : ?>
            <p class="team-layout__empty">Aucun membre pour l'instant.</p>
        <?php else : ?>
            <ul class="member-list">
                <?php foreach ($members as $member) : ?>
                    <li class="member">
                        <?= $view->include('components.avatar', [
                            'username' => (string) $member['username'],
                            'path' => $member['avatar_path'] !== null ? (string) $member['avatar_path'] : null,
                        ]) ?>
                        <div class="member__body">
                            <p class="member__name">
                                <?= member_link((string) $member['username']) ?>
                                <?php if ($member['role'] === 'leader') : ?>
                                    <span class="badge badge--role">Responsable</span>
                                <?php endif; ?>
                            </p>
                            <p class="member__meta">Membre depuis le <?= e(short_date($member['joined_at'] ?? null)) ?></p>
                        </div>
                        <?php if ($isLeader && $member['role'] !== 'leader') : ?>
                            <div class="member__actions">
                                <form method="post" action="/teams/<?= e($slug) ?>/membres/<?= (int) $member['id'] ?>/responsable">
                                    <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                                    <button class="button button--ghost button--small" type="submit"
                                            data-confirm="Confier la team à <?= e($member['username']) ?> ? Vous redeviendrez simple membre.">Nommer responsable</button>
                                </form>
                                <form method="post" action="/teams/<?= e($slug) ?>/membres/<?= (int) $member['id'] ?>/retirer">
                                    <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                                    <button class="button button--danger button--small" type="submit"
                                            data-confirm="Retirer <?= e($member['username']) ?> de la team ?">Retirer</button>
                                </form>
                            </div>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>

    <section class="card team-upcoming">
        <header class="card__header">
            <h2 class="card__title">Prochaines sorties</h2>
        </header>

        <?php if ($upcoming === [] && !$isMember) : ?>
            <p class="team-layout__empty">Cette team n'a rien annoncé pour le moment.</p>
        <?php endif; ?>

        <?php if ($upcoming !== []) : ?>
            <ul class="team-upcoming__list">
                <?php foreach ($upcoming as $sortie) : ?>
                    <li class="team-upcoming__item">
                        <div>
                            <p class="team-upcoming__title"><?= e($sortie['title']) ?></p>
                            <?php if (($sortie['note'] ?? null) !== null && $sortie['note'] !== '') : ?>
                                <p class="team-upcoming__note"><?= e($sortie['note']) ?></p>
                            <?php endif; ?>
                            <p class="team-upcoming__meta">
                                <?php if (($sortie['planned_for'] ?? null) !== null) : ?>
                                    Prévue le <?= e(date('d/m/Y', (int) strtotime((string) $sortie['planned_for']))) ?>
                                <?php else : ?>
                                    Sans date annoncée
                                <?php endif; ?>
                                <?php if (($sortie['author_name'] ?? null) !== null) : ?>
                                    · annoncée par <?= member_link((string) $sortie['author_name']) ?>
                                <?php endif; ?>
                            </p>
                        </div>

                        <?php if ($isMember) : ?>
                            <form method="post" action="/teams/<?= e($slug) ?>/sorties/<?= (int) $sortie['id'] ?>/retirer">
                                <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                                <button class="button button--ghost button--small" type="submit">Retirer</button>
                            </form>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>

        <?php if ($isMember) : ?>
            <form method="post" action="/teams/<?= e($slug) ?>/sorties" class="team-upcoming__form">
                <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                <?= $view->include('components.field', [
                    'name' => 'title',
                    'label' => 'Ce que la team prépare',
                    'required' => true,
                    'attributes' => ['maxlength' => '190', 'placeholder' => 'Titre, saison, édition…'],
                    'errors' => $errors ?? [],
                    'old' => $old ?? [],
                ]) ?>
                <?= $view->include('components.field', [
                    'name' => 'note',
                    'label' => 'Précision (facultatif)',
                    'attributes' => ['maxlength' => '500', 'placeholder' => 'Qualité, langues, avancement…'],
                    'errors' => $errors ?? [],
                    'old' => $old ?? [],
                ]) ?>
                <?= $view->include('components.field', [
                    'name' => 'planned_for',
                    'label' => 'Date prévue (facultatif)',
                    'type' => 'date',
                    'hint' => 'Sans date, l\'annonce reste visible deux mois.',
                    'errors' => $errors ?? [],
                    'old' => $old ?? [],
                ]) ?>
                <button class="button button--primary" type="submit">Annoncer</button>
            </form>
        <?php endif; ?>
    </section>

    <section class="card">
        <header class="card__header">
            <h2 class="card__title">Torrents de la team</h2>
        </header>

        <?php if ($items === []) : ?>
            <p class="team-layout__empty">Cette team n'a pas encore publié de torrent.</p>
        <?php else : ?>
            <div class="torrents">
                <?php foreach ($items as $torrent) : ?>
                    <?= $view->include('partials.torrent-item', ['torrent' => $torrent]) ?>
                <?php endforeach; ?>
            </div>

            <?= $view->include('components.pagination', [
                'url' => '/teams/' . $slug,
                'page' => $page,
                'pages' => $pages,
            ]) ?>
        <?php endif; ?>
    </section>
</div>
<?php $view->stop(); ?>
