<?php

declare(strict_types=1);

/**
 * Profil public d'un membre.
 *
 * @var AtlasTorrent\Core\View\View $view
 * @var AtlasTorrent\Models\User $user
 * @var array<string, mixed>|null $role
 * @var bool $isSelf
 * @var bool $showActivity
 * @var array<int, array<string, mixed>> $badges
 * @var array<int, array<string, mixed>> $teams
 * @var array{total: int, breakdown: array<int, array<string, mixed>>} $reputation
 * @var array<int, array<string, mixed>> $torrents
 * @var array<int, array<string, mixed>> $posts
 * @var array<int, string> $restrictionLevels
 * @var array{items: array<int, array<string, mixed>>, stats: array<string, int>, total: int}|null $hrHistory Réservé à la modération.
 */

$view->extend('layouts.app');
$view->start('content');

$couleurRole = isset($role['color']) && preg_match('/^#[0-9a-fA-F]{6}$/', (string) $role['color']) === 1
    ? (string) $role['color']
    : null;
?>
<article class="profile">
    <header class="profile__head<?= $user->bannerPath !== null ? ' profile__head--banner' : '' ?>">
        <?php if ($user->bannerPath !== null) : ?>
            <img class="profile__banner" src="<?= e($user->bannerPath) ?>" alt="" loading="lazy">
        <?php endif; ?>

        <div class="profile__identity">
            <?= $view->include('components.avatar', [
                'username' => $user->username,
                'path' => $user->avatarPath,
                'size' => 'lg',
            ]) ?>

            <div class="profile__names">
                <h1 class="profile__name"><?= e($user->username) ?></h1>

                <p class="profile__meta">
                    <?php if ($role !== null) : ?>
                        <span class="profile__role"
                              <?php if ($couleurRole !== null) : ?>data-badge-color="<?= e($couleurRole) ?>"<?php endif; ?>>
                            <?= e($role['display_name']) ?>
                        </span>
                    <?php endif; ?>

                    <span>Niveau <?= e($user->level) ?></span>
                    <span>·</span>
                    <span>Membre depuis <?= e(relative_time($user->createdAt)) ?></span>
                </p>
            </div>

            <?php if ($isSelf) : ?>
                <a class="button button--ghost button--small profile__edit" href="/parametres">
                    <?= $view->include('components.icon', ['name' => 'pencil', 'class' => 'button__icon']) ?>
                    Modifier
                </a>
            <?php endif; ?>
        </div>
    </header>

    <section class="profile__stats">
        <?= $view->include('components.stat-card', [
            'icon' => 'star',
            'label' => 'Réputation',
            'value' => (string) $reputation['total'],
            'hint' => 'Gagnée sur le forum',
        ]) ?>

        <?php if ($showActivity) : ?>
            <?= $view->include('components.stat-card', [
                'icon' => 'share',
                'label' => 'Partagé',
                'value' => format_bytes($user->effectiveUpload()),
                'hint' => 'Upload total, bonus compris',
            ]) ?>
            <?= $view->include('components.stat-card', [
                'icon' => 'download',
                'label' => 'Téléchargé',
                'value' => format_bytes($user->downloaded),
                'hint' => 'Ratio ' . ($user->ratio() === null ? '—' : number_format($user->ratio(), 2, ',', ' ')),
            ]) ?>
            <?= $view->include('components.stat-card', [
                'icon' => 'clock',
                'label' => 'Temps de seed',
                'value' => (string) intdiv($user->seedtimeSeconds, 3600) . ' h',
                'hint' => 'Cumulé depuis l’inscription',
            ]) ?>
        <?php endif; ?>
    </section>

    <?php if (!$showActivity) : ?>
        <p class="profile__private">
            Ce membre ne partage pas ses statistiques de partage.
        </p>
    <?php endif; ?>

    <div class="profile__grid">
        <div class="profile__column">
            <?php if ($user->signature !== null && trim($user->signature) !== '') : ?>
                <section class="card">
                    <header class="card__header"><h2 class="card__title">Signature</h2></header>
                    <p class="profile__signature"><?= e($user->signature) ?></p>
                </section>
            <?php endif; ?>

            <section class="card">
                <header class="card__header"><h2 class="card__title">Publications récentes</h2>
                    <?php if ($isSelf) : ?>
                        <a class="button button--ghost button--small" href="/mes-envois">Voir tous mes envois</a>
                    <?php endif; ?>
                </header>

                <?php if ($torrents === []) : ?>
                    <p class="empty__text">Aucune publication pour le moment.</p>
                <?php else : ?>
                    <ul class="profile__list">
                        <?php foreach ($torrents as $torrent) : ?>
                            <li class="profile__list-item">
                                <a class="profile__list-title" href="/torrents/<?= e($torrent['id']) ?>">
                                    <?= e($torrent['title']) ?>
                                </a>
                                <span class="profile__list-meta">
                                    <?= e($torrent['category_name']) ?>
                                    · <?= e(format_bytes((int) $torrent['size_bytes'])) ?>
                                    <?php if ($torrent['team_name'] !== null) : ?>
                                        · <?= e($torrent['team_name']) ?>
                                    <?php endif; ?>
                                    · <?= e(relative_time((string) $torrent['created_at'])) ?>
                                </span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </section>

            <section class="card">
                <header class="card__header"><h2 class="card__title">Sur le forum</h2></header>

                <?php if ($posts === []) : ?>
                    <p class="empty__text">Aucune intervention pour le moment.</p>
                <?php else : ?>
                    <ul class="profile__list">
                        <?php foreach ($posts as $post) : ?>
                            <li class="profile__list-item">
                                <a class="profile__list-title" href="/forum/sujets/<?= e($post['topic_id']) ?>">
                                    <?= e($post['topic_title']) ?>
                                </a>
                                <span class="profile__list-meta">
                                    <?= e($post['forum_name']) ?>
                                    · <?= e(relative_time((string) $post['created_at'])) ?>
                                </span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </section>

            <?php if (isset($hrHistory)) : ?>
                <?= $view->include('profile.hit-and-run-staff', ['user' => $user, 'hrHistory' => $hrHistory]) ?>
            <?php endif; ?>
        </div>

        <aside class="profile__column">
            <?php if ($badges !== []) : ?>
                <section class="card">
                    <header class="card__header"><h2 class="card__title">Badges</h2></header>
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
                </section>
            <?php endif; ?>

            <?php if ($teams !== []) : ?>
                <section class="card">
                    <header class="card__header"><h2 class="card__title">Teams</h2></header>
                    <ul class="profile__list">
                        <?php foreach ($teams as $team) : ?>
                            <li class="profile__list-item">
                                <a class="profile__list-title" href="/teams/<?= e($team['slug']) ?>">
                                    <?= e($team['name']) ?>
                                </a>
                                <span class="profile__list-meta">
                                    <?= $team['role'] === 'leader' ? 'Responsable' : 'Membre' ?>
                                </span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </section>
            <?php endif; ?>

            <?php // Chacun ne voit que ce que ses droits lui permettent : l'accès
                  // administration, l'avertissement, la restriction de compte. ?>
            <?php if (!$isSelf && ($can('admin.access') || $can('moderation.warn') || $can('user.restrict'))) : ?>
                <section class="card">
                    <header class="card__header"><h2 class="card__title">Modération</h2></header>

                    <div class="profile__moderation">
                        <?php if ($can('admin.access')) : ?>
                            <a class="button button--ghost button--small" href="/administration/utilisateurs/<?= e($user->id) ?>">
                                Dossier du membre
                            </a>
                        <?php endif; ?>

                        <?php if ($can('moderation.warn')) : ?>
                            <a class="button button--ghost button--small" href="/moderation/avertissements?pseudo=<?= e(rawurlencode($user->username)) ?>">
                                Avertir ce membre
                            </a>
                        <?php endif; ?>
                    </div>

                    <?php if ($can('user.restrict')) : ?>
                        <form class="form" method="post" action="/administration/utilisateurs/<?= e($user->id) ?>/restriction">
                            <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">

                            <div class="field">
                                <label class="field__label" for="profil-niveau">Niveau de restriction</label>
                                <select class="field__input" id="profil-niveau" name="level" required>
                                    <?php foreach ($restrictionLevels as $valeur => $libelle) : ?>
                                        <option value="<?= e($valeur) ?>"<?= $user->restrictionLevel === $valeur ? ' selected' : '' ?>>
                                            <?= e($libelle) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <?= $view->include('components.field', [
                                'name' => 'reason',
                                'label' => 'Motif (facultatif)',
                                'attributes' => ['maxlength' => 255],
                            ]) ?>

                            <div class="form__actions">
                                <button class="button button--primary button--small" type="submit">Appliquer</button>
                            </div>
                        </form>
                    <?php endif; ?>
                </section>
            <?php endif; ?>

            <?php if (!$isSelf) : ?>
                <section class="card">
                    <header class="card__header"><h2 class="card__title">Contact</h2></header>
                    <a class="button button--primary button--small" href="/messages/nouveau?destinataire=<?= e($user->username) ?>">
                        <?= $view->include('components.icon', ['name' => 'message', 'class' => 'button__icon']) ?>
                        Envoyer un message
                    </a>
                </section>
            <?php endif; ?>
        </aside>
    </div>
</article>
<?php $view->stop(); ?>
