<?php

declare(strict_types=1);

/**
 * Fiche d'une demande de contenu : œuvre (fiche TMDB si lue), qualité
 * souhaitée, état, et remplissage par le staff.
 *
 * @var AtlasTorrent\Core\View\View $view
 * @var array<string, mixed> $item
 * @var int $currentUserId
 * @var bool $isStaff
 * @var bool $hasVoted
 * @var array<int, array<string, mixed>> $comments
 * @var string $csrfToken
 */

$view->extend('layouts.app');
$view->start('content');

$fiche = is_array($item['sheet']) ? $item['sheet'] : null;
$filled = $item['status'] === 'filled';
$mine = (int) $item['user_id'] === $currentUserId;
$heading = $fiche !== null && ($fiche['title'] ?? '') !== '' ? (string) $fiche['title'] : (string) $item['title'];
?>
<header class="page__header page__header--wrap">
    <div>
        <h1 class="page__title"><?= e($heading) ?>
            <?php if ($item['year'] !== null) : ?>
                <span class="request__year">(<?= e((string) $item['year']) ?>)</span>
            <?php endif; ?>
        </h1>
        <p class="page__subtitle">
            <?= $view->include('requests.partials.author', ['item' => $item, 'currentUserId' => $currentUserId, 'isStaff' => $isStaff]) ?>
            · <?= e(relative_time($item['created_at'])) ?>
        </p>
    </div>

    <div class="request-sheet__actions">
        <?php if (!$mine) : ?>
            <form method="post" action="/demandes/<?= e($item['id']) ?>/vote">
                <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                <button class="button <?= $hasVoted ? 'button--primary' : 'button--ghost' ?>" type="submit"
                        <?= (!$hasVoted && $filled) ? 'disabled' : '' ?>>
                    <?= $hasVoted ? 'Vous voulez aussi cette demande' : 'Moi aussi' ?> · <?= e((string) (int) $item['vote_count']) ?>
                </button>
            </form>
        <?php else : ?>
            <span class="badge badge--neutral"><?= e((string) (int) $item['vote_count']) ?> « moi aussi »</span>
        <?php endif; ?>
        <a class="button button--ghost" href="/demandes">Toutes les demandes</a>
    </div>
</header>

<section class="card request-sheet">
    <?php if (($fiche['poster'] ?? null) !== null) : ?>
        <img class="request-sheet__poster" src="<?= e($fiche['poster']) ?>" alt="Affiche de <?= e($heading) ?>" loading="lazy">
    <?php endif; ?>

    <div class="request-sheet__body">
        <p class="request__tags">
            <span class="badge <?= $filled ? 'badge--success' : 'badge--warning' ?>"><?= $filled ? 'Remplie' : 'Ouverte' ?></span>
            <?php if ($item['category_name'] !== null) : ?>
                <span class="badge badge--info"><?= e($item['category_name']) ?></span>
            <?php endif; ?>
            <?php if ($item['resolution'] !== null) : ?>
                <span class="badge badge--accent">Qualité : <?= e($item['resolution']) ?></span>
            <?php endif; ?>
            <?php if ((int) $item['bounty'] > 0) : ?>
                <span class="badge badge--success"><?= e(number_format((int) $item['bounty'], 0, ',', ' ')) ?> pts de prime</span>
            <?php endif; ?>
            <?php foreach (($fiche['genres'] ?? []) as $genre) : ?>
                <span class="badge badge--neutral"><?= e((string) $genre) ?></span>
            <?php endforeach; ?>
        </p>

        <?php if (($fiche['original_title'] ?? null) !== null) : ?>
            <p class="request__meta">Titre original : <?= e((string) $fiche['original_title']) ?></p>
        <?php endif; ?>

        <?php if (($fiche['overview'] ?? '') !== '') : ?>
            <p class="request-sheet__overview"><?= e((string) $fiche['overview']) ?></p>
        <?php endif; ?>

        <?php if (!empty($fiche['crew'])) : ?>
            <p class="request__meta"><strong><?= e((string) ($fiche['crew_label'] ?? 'Équipe')) ?></strong> : <?= e(implode(', ', $fiche['crew'])) ?></p>
        <?php endif; ?>

        <?php if (!empty($fiche['cast'])) : ?>
            <p class="request__meta"><strong>Distribution</strong> : <?= e(implode(', ', $fiche['cast'])) ?></p>
        <?php endif; ?>

        <?php if ($item['description'] !== null) : ?>
            <h2 class="request-sheet__heading">Précisions du demandeur</h2>
            <p class="request__desc"><?= nl2br(e((string) $item['description'])) ?></p>
        <?php endif; ?>

        <?php if ($item['reference_url'] !== null) : ?>
            <p class="request__ref">
                <a href="<?= e($item['reference_url']) ?>" target="_blank" rel="noopener noreferrer"><?= e($item['reference_url']) ?></a>
            </p>
        <?php endif; ?>
    </div>
</section>

<?php if ($filled) : ?>
    <section class="card request-status">
        <p class="request__filled">
            Cette demande est remplie
            <?php if ($item['torrent_id'] !== null) : ?>
                par <a href="/torrents/<?= e($item['torrent_id']) ?>"><?= e($item['torrent_title']) ?></a>.
            <?php else : ?>
                .
            <?php endif; ?>
        </p>
    </section>
<?php else : ?>
    <?php if ($isStaff) : ?>
        <section class="card request-status">
            <h2 class="request-sheet__heading">Remplir la demande</h2>
            <form class="request-status__form" method="post" action="/demandes/<?= e($item['id']) ?>/remplir">
                <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                <?= $view->include('components.field', [
                    'name' => 'torrent_id',
                    'label' => 'Numéro du torrent',
                    'type' => 'number',
                    'hint' => 'Le numéro dans l\'adresse de la fiche (/torrents/1234). Le torrent doit être publié.',
                    'required' => true,
                    'attributes' => ['min' => '1'],
                ]) ?>
                <button class="button button--primary" type="submit">Marquer remplie</button>
            </form>
        </section>
    <?php endif; ?>

    <?php if ($mine && (int) $item['bounty'] === 0) : ?>
        <section class="card request-status">
            <h2 class="request-sheet__heading">Ajouter une prime</h2>
            <form class="request-status__form" method="post" action="/demandes/<?= e($item['id']) ?>/prime">
                <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                <div class="field">
                    <label class="field__label" for="champ-bounty">Points</label>
                    <input class="field__input" type="number" id="champ-bounty" name="bounty" min="1" required>
                    <p class="field__hint">Mis de côté tout de suite, versés à l'uploader, rendus si vous retirez la demande.</p>
                </div>
                <button class="button button--primary" type="submit">Poser la prime</button>
            </form>
        </section>
    <?php endif; ?>

<?php endif; ?>

<?php if ($mine || $isStaff) : ?>
        <section class="card request-status">
            <form method="post" action="/demandes/<?= e($item['id']) ?>/annuler" data-confirm="Retirer cette demande ?">
                <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                <button class="button button--ghost" type="submit"><?= $mine ? 'Retirer ma demande' : 'Supprimer la demande (staff)' ?></button>
            </form>
        </section>
<?php endif; ?>

<?= $view->include('requests.partials.comments', [
    'item' => $item,
    'comments' => $comments,
    'currentUserId' => $currentUserId,
    'isStaff' => $isStaff,
    'csrfToken' => $csrfToken,
]) ?>
<?php $view->stop(); ?>
