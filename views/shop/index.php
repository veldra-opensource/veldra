<?php

declare(strict_types=1);

/**
 * Boutique : ce que les points bonus permettent d'obtenir.
 *
 * @var AtlasTorrent\Core\View\View $view
 * @var bool $ouverte
 * @var float $solde
 * @var array<int, array{id: string, name: string, description: string, cost: int, unit: string}> $rayons
 * @var string|null $freeleechJusqua
 * @var int $invitations
 * @var int $invitationsMax
 * @var int $creditedUpload
 * @var bool $donActif
 * @var int $donMinimum
 * @var int $donRetenue
 * @var array<int, array<string, mixed>> $hitAndRuns H&R expirés du membre
 * @var int $hitAndRunCost
 * @var string|null $inviteIndisponible
 * @var string $csrfToken
 */

$view->extend('layouts.app');
$view->start('content');

$pointsParGo = 0;

foreach ($rayons as $rayon) {
    if ($rayon['id'] === 'upload') {
        $pointsParGo = $rayon['cost'];
    }
}

$goMax = $pointsParGo > 0 ? (int) floor($solde / $pointsParGo) : 0;
?>
<header class="page__header">
    <div>
        <h1 class="page__title">Boutique</h1>
        <p class="page__subtitle">
            Vos points bonus s’échangent ici. Ils se gagnent en partageant :
            plus vous seedez, plus vous pouvez dépenser.
        </p>
    </div>

    <p class="shop__balance">
        <span class="shop__balance-value"><?= e(number_format($solde, 0, ',', ' ')) ?></span>
        <span class="shop__balance-label">points disponibles</span>
    </p>
</header>

<?php if (!$ouverte) : ?>
    <?= $view->include('components.empty', [
        'icon' => 'lock',
        'title' => 'Boutique fermée',
        'text' => 'Les échanges de points sont suspendus par le staff.',
    ]) ?>
<?php else : ?>

    <?php if ($freeleechJusqua !== null || $invitations > 0 || $creditedUpload > 0) : ?>
        <section class="card shop__holdings">
            <header class="card__header">
                <h2 class="card__title">Ce que vous détenez</h2>
            </header>

            <ul class="shop__holdings-list">
                <?php if ($freeleechJusqua !== null) : ?>
                    <li>
                        <span class="shop__holding-label">Freeleech personnel</span>
                        <span class="shop__holding-value">
                            actif jusqu’au <?= e(date('d/m/Y à H\hi', (int) strtotime($freeleechJusqua))) ?>
                        </span>
                    </li>
                <?php endif; ?>

                <?php if ($invitations > 0) : ?>
                    <li>
                        <span class="shop__holding-label">Invitations</span>
                        <span class="shop__holding-value">
                            <?= e($invitations) ?> disponible<?= $invitations > 1 ? 's' : '' ?>
                        </span>
                    </li>
                <?php endif; ?>

                <?php if ($creditedUpload > 0) : ?>
                    <li>
                        <span class="shop__holding-label">Upload crédité</span>
                        <span class="shop__holding-value"><?= e(format_bytes($creditedUpload)) ?> cumulés</span>
                    </li>
                <?php endif; ?>
            </ul>
        </section>
    <?php endif; ?>

    <div class="shop__grid">
        <?php foreach ($rayons as $rayon) : ?>
            <?php
            $abordable = $solde >= $rayon['cost'];
            $plafonne = $rayon['id'] === 'invite'
                && $invitationsMax > 0
                && $invitations >= $invitationsMax;
            $indisponible = $rayon['id'] === 'invite' ? $inviteIndisponible : null;
            $achetable = $abordable && !$plafonne && $indisponible === null;
            ?>
            <article class="card shop__item<?= $achetable ? '' : ' shop__item--locked' ?>">
                <header class="shop__item-head">
                    <h2 class="shop__item-title"><?= e($rayon['name']) ?></h2>
                    <p class="shop__item-price">
                        <span class="shop__item-cost"><?= e(number_format($rayon['cost'], 0, ',', ' ')) ?></span>
                        <span class="shop__item-unit">pts · <?= e($rayon['unit']) ?></span>
                    </p>
                </header>

                <p class="shop__item-text"><?= e($rayon['description']) ?></p>

                <form class="shop__item-form" method="post" action="/boutique/acheter">
                    <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                    <input type="hidden" name="article" value="<?= e($rayon['id']) ?>">

                    <?php if ($rayon['id'] === 'upload') : ?>
                        <div class="field">
                            <label class="field__label" for="gigabytes">Giga-octets</label>
                            <input class="field__input" id="gigabytes" type="number" name="gigabytes"
                                   min="1" max="<?= e(max(1, min(1024, $goMax))) ?>" step="1" value="1" required>
                            <p class="field__hint">
                                <?php if ($goMax > 0) : ?>
                                    <span class="shop__max">
                                        Jusqu’à <strong><?= e(number_format($goMax, 0, ',', ' ')) ?> Go</strong>
                                        avec vos <?= e(number_format($solde, 0, ',', ' ')) ?> points
                                    </span>
                                <?php else : ?>
                                    Il vous faut <?= e($rayon['cost']) ?> points pour un giga-octet.
                                <?php endif; ?>
                            </p>
                        </div>
                    <?php endif; ?>

                    <?php if ($indisponible !== null) : ?>
                        <p class="shop__item-note"><?= e($indisponible) ?></p>
                    <?php elseif ($plafonne) : ?>
                        <p class="shop__item-note">
                            Vous détenez déjà le maximum d’invitations. Utilisez-les avant d’en reprendre.
                        </p>
                    <?php endif; ?>

                    <button class="button button--primary shop__buy" type="submit"
                            <?= $achetable ? '' : 'disabled' ?>>
                        <?= $indisponible !== null ? 'Indisponible' : ($abordable ? 'Acheter' : 'Points insuffisants') ?>
                    </button>
                </form>
            </article>
        <?php endforeach; ?>
    </div>

    <?php if ($hitAndRuns !== []) : ?>
        <section class="card shop__gift shop__buyback">
            <header class="card__header">
                <h2 class="card__title">Racheter un Hit &amp; Run</h2>
                <p class="card__subtitle">
                    <?= e(number_format($hitAndRunCost, 0, ',', ' ')) ?> points par Hit &amp; Run expiré.
                    Il ne comptera plus dans vos infractions. Une restriction déjà
                    appliquée à votre compte reste en place : elle se lève auprès
                    du staff.
                </p>
            </header>

            <ul class="shop__holdings-list">
                <?php foreach ($hitAndRuns as $hnr) : ?>
                    <li>
                        <span class="shop__buyback-title"><?= e($hnr['torrent_title']) ?></span>
                        <form method="post" action="/boutique/acheter">
                            <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                            <input type="hidden" name="article" value="hit_and_run">
                            <input type="hidden" name="hit_and_run" value="<?= e($hnr['id']) ?>">
                            <button class="button button--small button--primary" type="submit"
                                    data-confirm="Racheter ce Hit &amp; Run pour <?= e($hitAndRunCost) ?> points ?"
                                    <?= $solde >= $hitAndRunCost ? '' : 'disabled' ?>>
                                <?= $solde >= $hitAndRunCost ? 'Racheter' : 'Points insuffisants' ?>
                            </button>
                        </form>
                    </li>
                <?php endforeach; ?>
            </ul>
        </section>
    <?php endif; ?>

    <?php if ($donActif) : ?>
        <section class="card shop__gift">
            <header class="card__header">
                <h2 class="card__title">Offrir des points</h2>
                <p class="card__subtitle">
                    Transmettez une partie de vos points à un autre membre.
                    <?= e($donRetenue) ?> % sont retenus à la transmission.
                </p>
            </header>

            <form class="form" method="post" action="/boutique/donner">
                <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">

                <div class="field">
                    <label class="field__label" for="username">Bénéficiaire <span class="field__required">*</span></label>
                    <input class="field__input" id="username" type="text" name="username"
                           maxlength="32" required autocomplete="off" data-username-suggest>
                    <p class="field__hint">Tapez les premières lettres : les pseudos correspondants sont proposés.</p>
                </div>

                <div class="field">
                    <label class="field__label" for="amount">Points <span class="field__required">*</span></label>
                    <input class="field__input" id="amount" type="number" name="amount"
                           min="<?= e($donMinimum) ?>" step="1" value="<?= e($donMinimum) ?>" required>
                    <p class="field__hint">Minimum <?= e($donMinimum) ?> points.</p>
                </div>

                <div class="form-actions">
                    <button class="button button--primary" type="submit"
                            data-confirm="Offrir ces points ? L’opération est définitive.">
                        Offrir
                    </button>
                </div>
            </form>
        </section>
    <?php endif; ?>

<?php endif; ?>
<?php $view->stop(); ?>
