<?php

declare(strict_types=1);

/**
 * Réglages — profil : identité, avatar, bannière, signature.
 *
 * @var AtlasTorrent\Core\View\View $view
 * @var AtlasTorrent\Models\User $user
 * @var array<int, array<string, mixed>> $badges
 * @var array{total: int, breakdown: array<int, array{reason: string, total: int, count: int}>} $reputation
 * @var string $section
 * @var string $csrfToken
 */

$view->extend('layouts.app');
$view->start('content');

// Libellés des motifs de réputation : la vue affiche, elle ne traduit pas de
// clé technique à l'écran.
$motifs = [
    'forum.reaction' => 'Réactions reçues sur le forum',
    'forum.solution' => 'Meilleures réponses',
];

ob_start();
?>
<section class="card settings__card">
    <h3 class="settings__section">Identité</h3>

    <dl class="settings__facts">
        <div class="settings__fact">
            <dt>Pseudo</dt>
            <dd><?= e($user->username) ?></dd>
        </div>
        <div class="settings__fact">
            <dt>Membre depuis</dt>
            <dd><?= e(relative_time($user->createdAt)) ?></dd>
        </div>
        <div class="settings__fact">
            <dt>Niveau</dt>
            <dd><?= e($user->level) ?></dd>
        </div>
        <div class="settings__fact">
            <dt>Réputation</dt>
            <dd><?= e($reputation['total']) ?> points</dd>
        </div>
    </dl>

    <form class="form" id="pseudo" method="post" action="/parametres/profil/pseudo">
        <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
        <div class="field">
            <label class="field__label" for="new-username">Nouveau pseudo</label>
            <input class="field__input" id="new-username" name="username" type="text"
                   autocomplete="off" minlength="3" maxlength="32" required>
        </div>
        <div class="field">
            <label class="field__label" for="username-password">Mot de passe actuel</label>
            <input class="field__input" id="username-password" name="current_password" type="password"
                   autocomplete="current-password" maxlength="255" required>
        </div>
        <div class="field">
            <label class="field__label" for="username-secret-code">Code secret</label>
            <input class="field__input" id="username-secret-code" name="secret_code" type="password"
                   inputmode="numeric" autocomplete="off" maxlength="9" required>
        </div>
        <div class="form-actions">
            <button class="button button--primary" type="submit">Changer mon pseudo</button>
        </div>
    </form>
</section>

<?php if ($reputation['breakdown'] !== []) : ?>
    <section class="card settings__card">
        <h3 class="settings__section">D’où vient votre réputation</h3>

        <ul class="settings__breakdown">
            <?php foreach ($reputation['breakdown'] as $ligne) : ?>
                <li>
                    <span><?= e($motifs[$ligne['reason']] ?? $ligne['reason']) ?></span>
                    <span class="settings__breakdown-value">
                        <?= e($ligne['total']) ?> pts
                        <span class="settings__breakdown-count">(<?= e($ligne['count']) ?>)</span>
                    </span>
                </li>
            <?php endforeach; ?>
        </ul>
    </section>
<?php endif; ?>

<?php if ($badges !== []) : ?>
    <section class="card settings__card">
        <h3 class="settings__section">Vos badges</h3>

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

<section class="card settings__card">
    <h3 class="settings__section">Avatar</h3>

    <form class="media-form" method="post" action="/parametres/profil/avatar" enctype="multipart/form-data"
          data-media-form>
        <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">

        <div class="media-form__preview media-form__preview--avatar">
            <?= $view->include('components.avatar', [
                'username' => $user->username,
                'path' => $user->avatarPath,
                'size' => 'lg',
            ]) ?>
            <img class="media-form__shot" alt="" hidden data-media-preview>
        </div>

        <label class="media-drop" data-media-drop>
            <input class="media-drop__input" type="file" name="avatar"
                   accept="image/jpeg,image/png,image/webp" required data-media-input>

            <?= $view->include('components.icon', ['name' => 'image', 'class' => 'media-drop__icon']) ?>

            <span class="media-drop__title" data-media-name>Déposez une image ou cliquez ici</span>
            <span class="media-drop__hint">JPEG, PNG ou WebP · 2 Mo maximum</span>
        </label>

        <div class="media-form__actions">
            <button class="button button--primary button--small" type="submit" disabled data-media-submit>
                Envoyer
            </button>

            <?php if ($user->avatarPath !== null) : ?>
                <button class="button button--ghost button--small" type="submit"
                        formaction="/parametres/profil/avatar/supprimer" formnovalidate>Retirer</button>
            <?php endif; ?>
        </div>
    </form>

    <p class="settings__note">
        L’image est réencodée en WebP et redimensionnée : le fichier envoyé
        n’est jamais servi tel quel. 2 Mo maximum.
    </p>
</section>

<section class="card settings__card">
    <h3 class="settings__section">Bannière</h3>

    <form class="media-form media-form--wide" method="post" action="/parametres/profil/banniere"
          enctype="multipart/form-data" data-media-form>
        <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">

        <div class="media-form__preview media-form__preview--banner">
            <?php if ($user->bannerPath !== null) : ?>
                <img class="settings__banner" src="<?= e($user->bannerPath) ?>" alt="Votre bannière">
            <?php else : ?>
                <span class="media-form__empty">Aucune bannière</span>
            <?php endif; ?>
            <img class="media-form__shot" alt="" hidden data-media-preview>
        </div>

        <label class="media-drop" data-media-drop>
            <input class="media-drop__input" type="file" name="banner"
                   accept="image/jpeg,image/png,image/webp" required data-media-input>

            <?= $view->include('components.icon', ['name' => 'image', 'class' => 'media-drop__icon']) ?>

            <span class="media-drop__title" data-media-name>Déposez une image ou cliquez ici</span>
            <span class="media-drop__hint">Format large conseillé · JPEG, PNG ou WebP</span>
        </label>

        <div class="media-form__actions">
            <button class="button button--primary button--small" type="submit" disabled data-media-submit>
                Envoyer
            </button>

            <?php if ($user->bannerPath !== null) : ?>
                <button class="button button--ghost button--small" type="submit"
                        formaction="/parametres/profil/banniere/supprimer" formnovalidate>Retirer</button>
            <?php endif; ?>
        </div>
    </form>

    <p class="settings__note">
        Elle habille le haut de votre profil. L’image est réencodée en WebP :
        le fichier envoyé n’est jamais servi tel quel.
    </p>
</section>

<section class="card settings__card">
    <h3 class="settings__section">Signature</h3>

    <form class="form" method="post" action="/parametres/profil/modifier">
        <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">

        <div class="field">
            <label class="field__label" for="signature">Ajoutée sous vos messages du forum</label>
            <textarea class="field__input" id="signature" name="signature" rows="3"
                      maxlength="500"><?= e($user->signature) ?></textarea>
            <p class="field__hint">500 caractères maximum. Markdown accepté.</p>
        </div>

        <div class="form-actions">
            <button class="button button--primary" type="submit">Enregistrer</button>
        </div>
    </form>
</section>
<?php
// --- Suppression du compte, tout en bas ------------------------------------------
// Repliée par défaut : elle doit être trouvable sans être à portée de clic
// distrait.
?>
<section class="card settings__card danger-zone" id="suppression">
    <h3 class="settings__section danger-zone__title">
        <?= $view->include('components.icon', ['name' => 'user-minus', 'class' => 'danger-zone__icon']) ?>
        Supprimer mon compte
    </h3>

    <p class="settings__note">
        Cette action est <strong>définitive</strong>. Aucun retour en arrière
        n’est possible, et le staff ne peut rien restaurer.
    </p>

    <div class="danger-zone__facts">
        <div>
            <p class="danger-zone__label">Ce qui disparaît</p>
            <ul class="settings__list">
                <li>Le compte lui-même : pseudo, mot de passe, code secret, clé d’announce</li>
                <li>Vos sujets et vos messages du forum, avec leurs pièces jointes</li>
                <li>Vos messages privés et vos conversations</li>
                <li>Vos commentaires, réactions et signalements</li>
                <li>Votre réputation, vos badges, vos favoris et vos préférences</li>
                <li>Votre avatar, votre bannière et votre signature</li>
            </ul>
            <p class="settings__note">
                Un sujet que vous avez ouvert part entier, réponses comprises.
            </p>
        </div>

        <div>
            <p class="danger-zone__label">La seule exception : vos torrents</p>
            <ul class="settings__list">
                <li>Ils restent en ligne, sous « compte supprimé »</li>
                <li>Plus rien ne les relie à vous</li>
            </ul>
            <p class="settings__note">
                Les retirer couperait le partage en cours pour tous ceux qui les
                téléchargent : le préjudice serait pour eux, pas pour vous.
            </p>
        </div>
    </div>

    <details class="danger-zone__details">
        <summary class="button button--danger">Je veux supprimer mon compte</summary>

        <form class="form danger-zone__form" method="post" action="/parametres/supprimer" autocomplete="off">
            <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">

            <div class="alert alert--danger" role="alert">
                <?php // Un seul enfant : l'alerte répartit ses éléments, et la
                      // phrase doit rester d'un bloc. ?>
                <span>
                    Vous êtes sur le point de supprimer définitivement le compte
                    <strong><?= e($user->username) ?></strong>.
                </span>
            </div>

            <?= $view->include('components.field', [
                'name' => 'password',
                'label' => 'Mot de passe',
                'type' => 'password',
                'required' => true,
                'attributes' => ['autocomplete' => 'current-password'],
            ]) ?>

            <?= $view->include('components.field', [
                'name' => 'secret_code',
                'label' => 'Code secret',
                'type' => 'password',
                'required' => true,
                'hint' => 'Les deux vous sont demandés : c’est irréversible.',
                'attributes' => ['inputmode' => 'numeric', 'maxlength' => 9, 'autocomplete' => 'off'],
            ]) ?>

            <?= $view->include('components.field', [
                'name' => 'confirmation',
                'label' => 'Recopiez votre pseudo pour confirmer',
                'required' => true,
                'hint' => 'Saisissez exactement : ' . $user->username,
                'attributes' => ['maxlength' => 32, 'autocomplete' => 'off'],
            ]) ?>

            <div class="form-actions">
                <button class="button button--danger" type="submit"
                        data-confirm="Dernière confirmation : supprimer définitivement votre compte ?">
                    Supprimer définitivement mon compte
                </button>
            </div>
        </form>
    </details>
</section>
<?php
echo $view->include('settings.partials.layout', [
    'heading' => 'Profil',
    'intro' => 'Ce que les autres membres voient de vous.',
    'section' => $section,
    'body' => ob_get_clean(),
]);

$view->stop();
