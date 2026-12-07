<?php

declare(strict_types=1);

/**
 * Bouton « Switch » : comptes connectés dans ce navigateur.
 *
 * @var AtlasTorrent\Core\View\View $view
 * @var AtlasTorrent\Models\User $currentUser
 * @var list<AtlasTorrent\Models\User> $otherAccounts
 * @var bool $canAddAccount
 * @var int $maxAccounts
 * @var string $csrfToken
 */

$view->extend('layouts.app');
$view->start('content');
?>
<header class="page__header">
    <div>
        <h1 class="page__title">Changer de compte</h1>
        <p class="page__subtitle">
            Connectez jusqu’à <?= e($maxAccounts) ?> comptes dans ce navigateur et passez de l’un à l’autre sans retaper vos identifiants.
        </p>
    </div>
</header>

<section class="card accounts">
    <h2 class="accounts__title">Comptes connectés</h2>

    <ul class="accounts__list">
        <li class="accounts__item accounts__item--current">
            <?= $view->include('components.avatar', ['username' => $currentUser->username, 'path' => $currentUser->avatarPath]) ?>
            <span class="accounts__name"><?= e($currentUser->username) ?></span>
            <span class="accounts__badge">Compte actif</span>
        </li>

        <?php foreach ($otherAccounts as $account) : ?>
            <li class="accounts__item">
                <?= $view->include('components.avatar', ['username' => $account->username, 'path' => $account->avatarPath]) ?>
                <span class="accounts__name"><?= e($account->username) ?></span>

                <span class="accounts__actions">
                    <form method="post" action="/comptes/basculer">
                        <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                        <input type="hidden" name="account" value="<?= e($account->id) ?>">
                        <button class="button button--primary button--small" type="submit">Utiliser ce compte</button>
                    </form>

                    <form method="post" action="/comptes/retirer">
                        <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                        <input type="hidden" name="account" value="<?= e($account->id) ?>">
                        <button class="button button--ghost button--small" type="submit">Retirer</button>
                    </form>
                </span>
            </li>
        <?php endforeach; ?>
    </ul>

    <p class="accounts__note">
        « Déconnexion » ferme tous les comptes de ce navigateur. Un compte dont le mot de passe change doit être reconnecté.
    </p>
</section>

<section class="card accounts">
    <h2 class="accounts__title">Ajouter un compte</h2>

    <?php if ($canAddAccount) : ?>
        <form class="form" method="post" action="/comptes/ajouter" autocomplete="off">
            <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">

            <?= $view->include('components.field', [
                'name' => 'username',
                'label' => 'Pseudo',
                'required' => true,
                'attributes' => ['maxlength' => 32, 'autocomplete' => 'off'],
            ]) ?>

            <?= $view->include('components.field', [
                'name' => 'password',
                'label' => 'Mot de passe',
                'type' => 'password',
                'required' => true,
                'attributes' => ['autocomplete' => 'off'],
            ]) ?>

            <button class="button button--primary" type="submit">Connecter ce compte</button>
        </form>
    <?php else : ?>
        <p class="accounts__note">
            Vous avez atteint <?= e($maxAccounts) ?> comptes connectés. Retirez-en un pour en ajouter un autre.
        </p>
    <?php endif; ?>
</section>
<?php $view->stop(); ?>
