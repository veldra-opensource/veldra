<?php

declare(strict_types=1);

/**
 * Détail d'un torrent : infos, description, fichiers, captures, commentaires.
 *
 * @var AtlasTorrent\Core\View\View $view
 * @var array<string, mixed> $torrent
 * @var list<array{id: int, name: string, slug: string}> $categoryChain
 * @var array<int, array<string, mixed>> $files
 * @var array<int, array<string, mixed>> $tags
 * @var array<int, array{group: string, slug: string, values: array<int, array{slug: string, name: string}>}> $attributes
 * @var array<int, array<string, mixed>> $screenshots
 * @var array<string, mixed> $comments
 * @var array<string, true> $commentVotes
 * @var AtlasTorrent\Models\User|null $currentUser
 */

$view->extend('layouts.app');
$view->start('content');

$isFreeleech = (int) $torrent['is_freeleech'] === 1;
$isFavorite = (bool) $torrent['is_favorite'];
?>
<nav class="breadcrumb" aria-label="Fil d'Ariane">
    <a class="breadcrumb__link" href="/torrents">Torrents</a>
    <?php $categoryChain = $categoryChain ?? []; ?>
    <?php foreach ($categoryChain as $index => $category) : ?>
        <span class="breadcrumb__sep" aria-hidden="true">›</span>
        <?php $isLeaf = $index === array_key_last($categoryChain); ?>
        <a class="breadcrumb__link"
           href="/torrents?categorie=<?= e($category['slug']) ?>"
           <?= $isLeaf ? 'aria-current="page"' : '' ?>>
            <?= e($category['name']) ?>
        </a>
    <?php endforeach; ?>
    <span class="breadcrumb__sep" aria-hidden="true">›</span>
    <span class="breadcrumb__current"><?= e($torrent['title']) ?></span>
</nav>

<article class="torrent-detail">
    <header class="torrent-detail__header">
        <div class="torrent-detail__titles">
            <?php
            // La team qui publie précède le titre : c'est elle qui porte la
            // confiance dans la release.
            $teamName = $torrent['team_name'] !== null ? (string) $torrent['team_name'] : null;
            $teamColor = isset($torrent['team_color'])
                && preg_match('/^#[0-9a-fA-F]{3,8}$/', (string) $torrent['team_color']) === 1
                    ? (string) $torrent['team_color']
                    : null;

            // Un uploader désengagé a laissé sa release au catalogue : plus
            // de pseudo affiché comme responsable.
            $uploaderRetire = ($torrent['uploader_retired_at'] ?? null) !== null;

            // show_uploader = false + team = anonyme : le pseudo ne s'affiche pas.
            $showUploader = (int) ($torrent['show_uploader'] ?? 1) === 1;
            $afficherUploader = $teamName === null || $showUploader;
            ?>

            <?php if ($teamName !== null) : ?>
                <a class="team-tag team-tag--large" href="/teams/<?= e($torrent['team_slug']) ?>"
                   <?php if ($teamColor !== null) : ?>data-team-color="<?= e($teamColor) ?>"<?php endif; ?>>
                    <?= $view->include('components.icon', ['name' => 'users', 'class' => 'team-tag__icon']) ?>
                    <span class="team-tag__name"><?= e($teamName) ?></span>
                    <?php if ($afficherUploader && !$uploaderRetire) : ?>
                        <span class="team-tag__suffix">release · par <?= e($torrent['uploader_name']) ?></span>
                    <?php else : ?>
                        <span class="team-tag__suffix">release</span>
                    <?php endif; ?>
                </a>
            <?php else : ?>
                <span class="team-tag team-tag--large team-tag--solo">
                    <?= $view->include('components.icon', ['name' => 'user', 'class' => 'team-tag__icon']) ?>
                    <?php if ($uploaderRetire) : ?>
                        <span class="team-tag__name">Uploader retiré</span>
                        <span class="team-tag__suffix">conservée par la communauté</span>
                    <?php else : ?>
                        <span class="team-tag__name"><?= member_link((string) $torrent['uploader_name']) ?></span>
                        <span class="team-tag__suffix">publication individuelle</span>
                    <?php endif; ?>
                </span>
            <?php endif; ?>

            <h1 class="page__title"><?= e($torrent['title']) ?></h1>

            <div class="torrent-detail__tags">
                <?php if ($isFreeleech) : ?>
                    <span class="badge badge--success">Freeleech</span>
                <?php endif; ?>

                <?php foreach ($tags as $tag) : ?>
                    <a class="badge badge--info" href="/recherche/avancee?tags[]=<?= e(urlencode((string) $tag['slug'])) ?>"><?= e($tag['name']) ?></a>
                <?php endforeach; ?>
            </div>
        </div>

        <div class="torrent-detail__actions">
            <form method="post" action="/torrents/<?= e($torrent['id']) ?>/favori">
                <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                <button class="button button--ghost <?= $isFavorite ? 'button--active' : '' ?>" type="submit"
                        aria-pressed="<?= $isFavorite ? 'true' : 'false' ?>">
                    <?= $view->include('components.icon', ['name' => 'star', 'class' => 'button__icon']) ?>
                    <?= $isFavorite ? 'Favori' : 'Ajouter aux favoris' ?>
                </button>
            </form>

            <?php
            // Le lien n'apparaît qu'à qui peut réellement modifier : l'auteur
            // avec `torrent.edit_own` (tant qu'il n'est pas désengagé), le
            // staff avec `torrent.edit_any`. Le service revérifie de toute
            // façon.
            $sien = (int) $torrent['uploader_id'] === (int) ($currentUser?->id ?? 0);
            $desengage = $sien && $uploaderRetire;
            $peutModifier = ($sien && !$desengage && $can('torrent.edit_own'))
                || $can('torrent.edit_any');
            ?>
            <?php if ($peutModifier) : ?>
                <a class="button button--ghost" href="/torrents/<?= e($torrent['id']) ?>/modifier">
                    <?= $view->include('components.icon', ['name' => 'pencil', 'class' => 'button__icon']) ?>
                    Modifier
                </a>
            <?php endif; ?>

            <a class="button button--primary" href="/torrents/<?= e($torrent['id']) ?>/telecharger">
                <?= $view->include('components.icon', ['name' => 'download', 'class' => 'button__icon']) ?>
                Télécharger
            </a>
        </div>
    </header>

    <div class="torrent-detail__grid">
        <div class="torrent-detail__main">
            <?php if (($attributes ?? []) !== []) : ?>
                <?php // Avant la description : ce sont les critères qu'on vient
                      // vérifier — résolution, source, langue — et ils doivent
                      // être lisibles sans lire un paragraphe. ?>
                <section class="card torrent-detail__block--specs">
                    <h2 class="card__title">Caractéristiques</h2>

                    <div class="torrent-attrs">
                        <?php foreach ($attributes as $groupe) : ?>
                            <div class="torrent-attrs__group">
                                <p class="torrent-attrs__label"><?= e($groupe['group']) ?></p>
                                <p class="torrent-attrs__values">
                                    <?php foreach ($groupe['values'] as $valeur) : ?>
                                        <?php // Chaque valeur mène au catalogue filtré : c'est
                                              // la façon la plus directe de trouver « la même
                                              // chose, mais en 4K ». ?>
                                        <a class="torrent-attrs__value"
                                           href="/torrents?<?= e(http_build_query([
                                               'categorie' => $torrent['category_slug'],
                                               'attr' => [$groupe['slug'] => [$valeur['slug']]],
                                           ])) ?>">
                                            <?= e($valeur['name']) ?>
                                        </a>
                                    <?php endforeach; ?>
                                </p>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </section>
            <?php endif; ?>

            <section class="card torrent-detail__block--description">
                <h2 class="card__title">Description</h2>
                <div class="markdown"><?= $torrent['description_rendered'] ?></div>
            </section>

            <?php if (($torrent['nfo'] ?? null) !== null && trim((string) $torrent['nfo']) !== '') : ?>
                <section class="card torrent-detail__block--nfo">
                    <h2 class="card__title">
                        Fiche technique
                        <?php if (($torrent['nfo_source'] ?? '') === 'generated') : ?>
                            <?php // Dire d'où vient la fiche : une reconstitution
                                  // automatique n'engage pas un groupe de release. ?>
                            <span class="nfo__badge">reconstituée</span>
                        <?php endif; ?>
                    </h2>

                    <pre class="nfo"><?= e($torrent['nfo']) ?></pre>
                </section>
            <?php endif; ?>

            <?php if ($screenshots !== []) : ?>
                <section class="card torrent-detail__block--captures">
                    <h2 class="card__title">Captures d'écran</h2>
                    <div class="torrent-screenshots">
                        <?php foreach ($screenshots as $screenshot) : ?>
                            <a class="torrent-screenshots__item" href="/captures/<?= e($screenshot['filename']) ?>"
                               data-lightbox data-caption="<?= e($torrent['title']) ?>">
                                <img class="torrent-screenshots__image" src="/captures/<?= e($screenshot['filename']) ?>"
                                     alt="Capture d'écran de <?= e($torrent['title']) ?>" loading="lazy">
                            </a>
                        <?php endforeach; ?>
                    </div>
                </section>
            <?php endif; ?>

            <?php if ($files !== []) : ?>
                <section class="card torrent-detail__block--files">
                    <h2 class="card__title">Fichiers</h2>
                    <ul class="torrent-files">
                        <?php foreach ($files as $file) : ?>
                            <li class="torrent-files__item">
                                <span class="torrent-files__name"><?= e($file['path']) ?></span>
                                <span class="torrent-files__size"><?= e(format_bytes((int) $file['size_bytes'])) ?></span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </section>
            <?php endif; ?>

            <section class="card torrent-detail__block--comments">
                <h2 class="card__title">Commentaires (<?= e($comments['total']) ?>)</h2>

                <?php if ($can('torrent.comment')) : ?>
                <form class="comment-form" method="post" action="/torrents/<?= e($torrent['id']) ?>/commentaire">
                    <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                    <label class="sr-only" for="comment-content">Votre commentaire</label>
                    <textarea class="field__input comment-form__input" id="comment-content" name="content"
                              rows="3" maxlength="20000" placeholder="Partagez votre avis sur cette release…" required></textarea>
                    <button class="button button--primary button--small" type="submit">Commenter</button>
                </form>
                <?php endif; ?>

                <?php if ($comments['items'] === []) : ?>
                    <p class="torrent-detail__muted">Aucun commentaire pour le moment.</p>
                <?php else : ?>
                    <?php
                    // Le fil est plat dans les données : on le regroupe ici,
                    // chaque racine suivie de ses réponses.
                    $threads = [];

                    foreach ($comments['items'] as $comment) {
                        if (($comment['parent_id'] ?? null) === null) {
                            $threads[] = ['root' => $comment, 'replies' => []];
                        } elseif ($threads !== []) {
                            $threads[array_key_last($threads)]['replies'][] = $comment;
                        }
                    }

                    $renderFooter = static function (array $comment) use (
                        $view, $csrfToken, $commentVotes, $currentUser, $torrent, $can
                    ): void {
                        $isOwn = (int) $comment['user_id'] === (int) ($currentUser?->id ?? 0);
                        $hasVoted = isset($commentVotes[(string) $comment['id']]);
                        ?>
                        <div class="comment__footer">
                            <?php if ($can('torrent.comment') && !$isOwn) : ?>
                                <form class="comment-vote" method="post" data-vote-form
                                      action="/torrents/<?= e($torrent['id']) ?>/commentaires/<?= e($comment['id']) ?>/vote">
                                    <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                                    <button class="comment-vote__button <?= $hasVoted ? 'comment-vote__button--active' : '' ?>"
                                            type="submit"
                                            data-vote
                                            data-count="<?= e((int) $comment['vote_count']) ?>"
                                            aria-pressed="<?= $hasVoted ? 'true' : 'false' ?>">
                                        <?= $view->include('components.icon', ['name' => 'thumbs-up', 'class' => 'comment-vote__icon']) ?>
                                        <span class="comment-vote__count" data-vote-count><?= e((int) $comment['vote_count']) ?></span>
                                        <span class="comment-vote__label">Utile</span>
                                    </button>
                                </form>
                            <?php else : ?>
                                <span class="comment__own-note">
                                    <?= e((int) $comment['vote_count']) ?> vote<?= (int) $comment['vote_count'] > 1 ? 's' : '' ?>
                                </span>
                            <?php endif; ?>

                            <a class="comment-report" href="/signaler?type=torrent_comment&amp;id=<?= e($comment['id']) ?>">
                                <?= $view->include('components.icon', ['name' => 'flag', 'class' => 'comment-report__icon']) ?>
                                Signaler
                            </a>
                        </div>
                        <?php
                    };

                    $renderComment = static function (array $comment, bool $isReply) use ($renderFooter): void {
                        ?>
                        <article class="comment<?= $isReply ? ' comment--reply' : '' ?>" id="comment-<?= e($comment['id']) ?>">
                            <div class="comment__head">
                                <strong class="comment__author"><?= member_link((string) $comment['username']) ?></strong>
                                <time class="comment__time" datetime="<?= e($comment['created_at']) ?>">
                                    <?= e(relative_time((string) $comment['created_at'])) ?>
                                </time>
                            </div>
                            <div class="comment__body markdown"><?= $comment['content_rendered'] ?></div>
                            <?php $renderFooter($comment); ?>
                        </article>
                        <?php
                    };
                    ?>

                    <div class="comment-list">
                        <?php foreach ($threads as $thread) : ?>
                            <?php $renderComment($thread['root'], false); ?>

                            <?php if ($can('torrent.comment')) : ?>
                                <details class="comment__reply-form">
                                    <summary class="comment__reply-toggle">
                                        Répondre<?php if ((int) $thread['root']['reply_count'] > 0) : ?>
                                            (<?= e($thread['root']['reply_count']) ?>)
                                        <?php endif; ?>
                                    </summary>
                                    <form method="post"
                                          action="/torrents/<?= e($torrent['id']) ?>/commentaires/<?= e($thread['root']['id']) ?>/reponse">
                                        <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                                        <label class="sr-only" for="reply-content-<?= e($thread['root']['id']) ?>">Votre réponse</label>
                                        <textarea class="field__input comment-form__input"
                                                  id="reply-content-<?= e($thread['root']['id']) ?>" name="content"
                                                  rows="2" maxlength="20000"
                                                  placeholder="Répondre à <?= e($thread['root']['username']) ?>…" required></textarea>
                                        <button class="button button--primary button--small" type="submit">Répondre</button>
                                    </form>
                                </details>
                            <?php endif; ?>

                            <?php if ($thread['replies'] !== []) : ?>
                                <div class="comment__replies">
                                    <?php foreach ($thread['replies'] as $reply) : ?>
                                        <?php $renderComment($reply, true); ?>
                                    <?php endforeach; ?>
                                </div>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </div>

                    <?= $view->include('components.pagination', [
                        'url' => '/torrents/' . (int) $torrent['id'],
                        'page' => (int) $comments['page'],
                        'pages' => (int) $comments['pages'],
                    ]) ?>
                <?php endif; ?>
            </section>
        </div>

        <aside class="torrent-detail__aside">
            <section class="card torrent-detail__block--info">
                <h2 class="card__title">Informations</h2>
                <dl class="torrent-info">
                    <dt class="torrent-info__term">Taille</dt>
                    <dd class="torrent-info__desc"><?= e(format_bytes((int) $torrent['size_bytes'])) ?></dd>

                    <dt class="torrent-info__term">Fichiers</dt>
                    <dd class="torrent-info__desc"><?= e($torrent['file_count']) ?></dd>

                    <dt class="torrent-info__term">Seeders</dt>
                    <dd class="torrent-info__desc torrent__seed">▲ <?= e($torrent['seeders']) ?></dd>

                    <dt class="torrent-info__term">Leechers</dt>
                    <dd class="torrent-info__desc torrent__leech">▼ <?= e($torrent['leechers']) ?></dd>

                    <dt class="torrent-info__term">Complets</dt>
                    <dd class="torrent-info__desc"><?= e($torrent['times_completed']) ?></dd>

                    <?php if ($teamName !== null) : ?>
                        <dt class="torrent-info__term">Team</dt>
                        <dd class="torrent-info__desc">
                            <a href="/teams/<?= e($torrent['team_slug']) ?>"><?= e($teamName) ?></a>
                        </dd>
                    <?php endif; ?>

                    <?php if ($afficherUploader || $teamName === null) : ?>
                        <dt class="torrent-info__term">Uploadé par</dt>
                        <dd class="torrent-info__desc">
                            <?php if ($uploaderRetire) : ?>
                                <span class="torrent-info__muted">Uploader retiré</span>
                            <?php else : ?>
                                <?= member_link((string) $torrent['uploader_name']) ?>
                            <?php endif; ?>
                        </dd>
                    <?php endif; ?>

                    <dt class="torrent-info__term">Ajouté le</dt>
                    <dd class="torrent-info__desc"><?= e(relative_time((string) $torrent['created_at'])) ?></dd>

                    <dt class="torrent-info__term">Hash</dt>
                    <dd class="torrent-info__desc torrent-info__hash"><?= e($torrent['info_hash']) ?></dd>
                </dl>
            </section>

            <?php
            // Fiches publiques de l'œuvre. Le service ne fournit un lien que
            // lorsqu'il est certain : si la liste est vide, la section ne
            // s'affiche pas plutôt que d'envoyer vers une œuvre au hasard.
            $externalLinks = $externalLinks ?? [];
            ?>
            <?php if ($externalLinks !== []) : ?>
                <section class="card torrent-detail__block--sources">
                    <h2 class="card__title">Fiche de l'œuvre</h2>
                    <p class="torrent-sources__hint">Vérifiez que la correspondance est la bonne.</p>
                    <ul class="torrent-sources">
                        <?php foreach ($externalLinks as $lien) : ?>
                            <li class="torrent-sources__item">
                                <a class="torrent-sources__link torrent-sources__link--<?= e($lien['source']) ?>"
                                   href="<?= e($lien['url']) ?>"
                                   target="_blank" rel="noopener noreferrer nofollow">
                                    <?= $view->include('components.icon', [
                                        'name' => 'external',
                                        'class' => 'torrent-sources__icon',
                                    ]) ?>
                                    <?= e($lien['label']) ?>
                                </a>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </section>
            <?php endif; ?>

            <?php
            // Graphique de population de l'essaim : 30 jours de seeders et
            // leechers. Les jours sans relevé sont restitués par le repository
            // (releve: false) — le JS les interprète comme des interruptions.
            $swarmHistory = $swarmHistory ?? null;
            $hasSwarmData = $swarmHistory !== null;

            if ($hasSwarmData) {
                $hasSwarmData = false;

                foreach ($swarmHistory as $releve) {
                    if ($releve['releve']) {
                        $hasSwarmData = true;
                        break;
                    }
                }
            }
            ?>
            <?php if ($hasSwarmData) : ?>
                <section class="card torrent-detail__block--swarm swarm-chart">
                    <h2 class="card__title">Activité de l'essaim</h2>
                    <p class="swarm-chart__hint">30 derniers jours</p>
                    <canvas class="swarm-chart__canvas" data-swarm-chart
                            data-seeders="<?= e(json_encode(array_map(static fn (array $r): int => $r['seeders'], $swarmHistory))) ?>"
                            data-leechers="<?= e(json_encode(array_map(static fn (array $r): int => $r['leechers'], $swarmHistory))) ?>"
                            data-releve="<?= e(json_encode(array_map(static fn (array $r): bool => $r['releve'], $swarmHistory))) ?>"
                            width="280" height="140"></canvas>
                    <div class="swarm-chart__legend">
                        <span class="swarm-chart__legend-item">
                            <span class="swarm-chart__dot swarm-chart__dot--seeders"></span>
                            Seeders
                        </span>
                        <span class="swarm-chart__legend-item">
                            <span class="swarm-chart__dot swarm-chart__dot--leechers"></span>
                            Leechers
                        </span>
                    </div>
                </section>
            <?php endif; ?>
        </aside>
    </div>
</article>
<?php $view->stop(); ?>

<?php $view->start('scripts'); ?>
<?php if ($hasSwarmData) : ?>
    <script src="/assets/js/swarm-chart.js" type="module"></script>
<?php endif; ?>
<?php $view->stop(); ?>
