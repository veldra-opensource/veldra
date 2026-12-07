<?php

declare(strict_types=1);

/**
 * Demande d'aide au staff : dernier recours.
 *
 * @var AtlasTorrent\Core\View\View $view
 * @var string $csrfToken
 */

$view->extend('layouts.auth');
$view->start('content');
?>
<section class="auth-card auth-card--wide">
    <h1 class="auth-card__title">Contacter le staff</h1>
    <p class="auth-card__subtitle">
        À n’utiliser que si vous avez perdu à la fois votre mot de passe
        et vos codes de récupération.
    </p>

    <div class="alert alert--info" role="status">
        <span>
            Le staff ne rendra pas un compte sur simple demande. Il cherchera à
            vérifier qu’il est bien le vôtre à partir de ce qui est visible sur
            le site : ce que vous y avez publié, les sujets que vous avez
            ouverts, vos teams, depuis quand vous partagez. Vos messages privés
            ne sont consultables par personne, staff compris : inutile de les
            citer. Plus vous donnerez d’éléments vérifiables, plus ce sera
            rapide.
        </span>
    </div>

    <form class="form" method="post" action="/contacter-le-staff" autocomplete="off">
        <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">

        <?= $view->include('components.field', [
            'name' => 'username',
            'label' => 'Pseudo du compte',
            'required' => true,
            'autofocus' => true,
            'attributes' => ['maxlength' => 32, 'autocomplete' => 'username'],
        ]) ?>

        <?= $view->include('components.field', [
            'name' => 'contact_email',
            'label' => 'Adresse où vous joindre',
            'type' => 'email',
            'required' => true,
            'hint' => 'Utilisée uniquement pour répondre à cette demande, puis effacée à sa clôture. Elle n’est jamais rattachée au compte.',
            'attributes' => ['maxlength' => 190, 'autocomplete' => 'email'],
        ]) ?>

        <?= $view->include('components.field', [
            'name' => 'last_seen',
            'label' => 'Dernière connexion, approximativement',
            'hint' => 'Par exemple « début août 2026 » ou « il y a deux mois ».',
            'attributes' => ['maxlength' => 190],
        ]) ?>

        <div class="field">
            <label class="field__label" for="message">Ce qui peut vous identifier</label>
            <textarea class="field__input" id="message" name="message" rows="6" maxlength="2000"
                      placeholder="Torrents publiés, teams, sujets ouverts sur le forum, date d’inscription approximative…"></textarea>
            <p class="field__hint">Facultatif, mais c’est ce qui permettra de vous reconnaître.</p>
        </div>

        <div class="form-actions">
            <button class="button button--primary" type="submit">Envoyer la demande</button>
        </div>
    </form>

    <div class="auth-card__footer">
        <a href="/compte-inaccessible">Retour</a>
    </div>
</section>
<?php $view->stop(); ?>
