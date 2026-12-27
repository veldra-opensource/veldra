<?php

declare(strict_types=1);

/**
 * Wiki — Points bonus.
 *
 * Les tarifs viennent des réglages d'administration et la liste des badges de
 * la base : le staff peut les changer sans que cette page devienne fausse.
 *
 * @var AtlasTorrent\Core\View\View $view
 * @var string $section
 * @var array<string, array{title: string, intro: string, icon: string}> $sections
 * @var string $heading
 * @var string $intro
 * @var array<string, int|float|bool> $facts
 * @var list<array{name: string, description: string, points: int}> $badges
 */

$view->extend('layouts.app');
$view->start('content');

$taux = (int) $facts['seed_rate_per_hour'];
$plafond = (int) $facts['reputation_cap'];
$multMax = 1 + $plafond / 100;
$rare = (int) $facts['rare_seed_multiplier'];
$fois = static fn (float $m): string => '×' . rtrim(rtrim(number_format($m, 2, ',', ''), '0'), ',');

ob_start();
?>
<section class="card settings__card settings__card--highlight">
    <h3 class="settings__section">Points bonus et ratio : deux choses différentes</h3>
    <p class="settings__note">
        Les points bonus sont la monnaie interne du site. Les gagner ou les
        dépenser ne touche <strong>jamais</strong> à votre upload réel. Votre
        ratio ne bouge que si vous choisissez de les échanger contre de
        l'<strong>upload crédité</strong> dans la boutique : cet upload s'ajoute
        alors à votre ratio, sans modifier ce que le tracker a mesuré.
    </p>
</section>

<?php if (!$facts['enabled']) : ?>
    <section class="card settings__card">
        <p class="settings__note">
            Le système de points est actuellement désactivé sur le site. Les
            tarifs ci-dessous restent indiqués à titre de référence.
        </p>
    </section>
<?php endif; ?>

<section class="card settings__card">
    <h3 class="settings__section">1. Seeder : la source principale</h3>
    <p class="settings__note">
        Chaque heure passée à partager un torrent rapporte
        <strong><?= e($taux) ?> point<?= $taux > 1 ? 's' : '' ?></strong>.
        Le compte se fait torrent par torrent : seeder trois torrents pendant
        dix heures rapporte <strong><?= e(3 * 10 * $taux) ?> points</strong>.
        Les points sont crédités automatiquement, au fil des synchronisations
        avec le tracker. Il n'y a rien à réclamer.
    </p>
    <p class="settings__note">
        Seul compte le temps où votre client est réellement connecté et
        partage. Un torrent en pause ou un client éteint ne rapporte rien.
    </p>
</section>

<?php if ($facts['daily_tiers_enabled']) : ?>
    <section class="card settings__card">
        <h3 class="settings__section">Des gains qui s'amortissent au fil de la journée</h3>
        <p class="settings__note">
            Les points de seed gagnés dans une même journée comptent en
            totalité jusqu'à <strong><?= e($facts['daily_full_limit']) ?> points</strong>,
            à <strong><?= e($facts['daily_half_percent']) ?> %</strong> jusqu'à
            <strong><?= e($facts['daily_half_limit']) ?> points</strong>, puis à
            <strong><?= e($facts['daily_over_percent']) ?> %</strong> au-delà. Le
            compteur repart de zéro chaque nuit. Seeder beaucoup reste
            récompensé, mais l'écart entre un gros seeder et un membre
            ordinaire se réduit.
        </p>
    </section>
<?php endif; ?>

<section class="card settings__card">
    <h3 class="settings__section">2. La réputation multiplie vos gains de seed</h3>
    <p class="settings__note">
        Votre réputation sur le forum augmente tout ce que vous gagnez en
        seedant : chaque tranche de 100 points de réputation ajoute ×1 au
        multiplicateur, jusqu'à <?= e($plafond) ?> points de réputation, soit
        <strong><?= e($fois($multMax)) ?></strong> au maximum.
    </p>

    <div class="wiki-table-wrap">
        <table class="wiki-table">
            <thead>
                <tr><th>Réputation</th><th>Multiplicateur</th><th>Gain par heure et par torrent</th></tr>
            </thead>
            <tbody>
                <?php foreach (array_unique([0, 50, 100, $plafond]) as $palier) : ?>
                    <?php $m = 1 + min($palier, $plafond) / 100; ?>
                    <tr>
                        <td><?= e($palier) ?><?= $palier === $plafond ? ' et plus' : '' ?></td>
                        <td><?= e($fois($m)) ?></td>
                        <td><?= e(rtrim(rtrim(number_format($taux * $m, 2, ',', ''), '0'), ',')) ?> point(s)</td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>

    <p class="settings__note">
        La réputation se gagne quand <strong>d'autres membres</strong> réagissent
        à vos messages du forum : « J'aime » ou « Merci » rapportent 1 point,
        « Utile » 2 points, et un message retenu comme solution 5 points.
        Publier un message ne rapporte pas de réputation, et l'on ne peut pas se
        récompenser soi-même. Un même membre ne peut pas vous donner plus de 10
        points de réputation par jour.
    </p>
</section>

<?php if ($facts['rare_seed_enabled']) : ?>
    <section class="card settings__card">
        <h3 class="settings__section">3. Les torrents rares rapportent <?= e($rare) ?> fois plus</h3>
        <p class="settings__note">
            Un torrent qui compte moins de
            <strong><?= e($facts['rare_seed_threshold']) ?> seeders</strong> est
            considéré comme rare. Le temps passé à le partager rapporte
            <strong><?= e($fois((float) $rare)) ?></strong>, et ce bonus se cumule
            avec celui de la réputation.
        </p>
        <p class="settings__note">
            Exemple : avec <?= e($plafond) ?> de réputation, une heure sur un
            torrent rare rapporte
            <?= e(rtrim(rtrim(number_format($taux * $multMax * $rare, 2, ',', ''), '0'), ',')) ?>
            points au lieu de <?= e($taux) ?>. C'est le moyen le plus rentable
            de gagner des points, et celui qui pèse le plus dans votre score de
            confiance.
        </p>
    </section>
<?php endif; ?>

<?php if ($badges !== []) : ?>
    <section class="card settings__card">
        <h3 class="settings__section">4. Les badges</h3>
        <p class="settings__note">
            Les badges s'obtiennent automatiquement en atteignant un objectif.
            Chacun verse une prime de points, une seule fois.
        </p>

        <div class="wiki-table-wrap">
            <table class="wiki-table">
                <thead>
                    <tr><th>Badge</th><th>Condition</th><th>Prime</th></tr>
                </thead>
                <tbody>
                    <?php foreach ($badges as $badge) : ?>
                        <tr>
                            <td><?= e($badge['name']) ?></td>
                            <td><?= e($badge['description']) ?></td>
                            <td><strong><?= e($badge['points']) ?></strong> points</td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
<?php endif; ?>

<section class="card settings__card">
    <h3 class="settings__section">5. Les autres sources</h3>

    <dl class="wiki-facts">
        <div class="wiki-facts__row">
            <dt>Concours</dt>
            <dd>
                Le staff organise des concours ponctuels. À leur clôture, les
                trois premiers du classement reçoivent les points annoncés.
            </dd>
        </div>
        <?php if ($facts['gift_enabled']) : ?>
            <div class="wiki-facts__row">
                <dt>Cadeaux</dt>
                <dd>Un autre membre peut vous offrir une partie de ses points.</dd>
            </div>
        <?php endif; ?>
        <div class="wiki-facts__row">
            <dt>Staff</dt>
            <dd>
                Le staff peut attribuer des points, par exemple pour une
                compensation après un incident. Chaque attribution vous est
                notifiée.
            </dd>
        </div>
        <?php if ($facts['games_enabled']) : ?>
            <div class="wiki-facts__row">
                <dt>Mini-jeux</dt>
                <dd>
                    On peut y gagner des points, mais sur la durée on en perd
                    plus qu'on n'en gagne : ce n'est pas un moyen d'en gagner.
                </dd>
            </div>
        <?php endif; ?>
    </dl>
</section>

<section class="card settings__card">
    <h3 class="settings__section">Ce qui ne rapporte pas de points</h3>
    <ul class="settings__note">
        <li>Télécharger un torrent.</li>
        <li>Publier un message ou ouvrir un sujet sur le forum, en dehors des
            badges qui récompensent un nombre de messages ou de sujets. Pour le
            reste, seules les réactions des autres membres comptent, via la
            réputation.</li>
        <li>Seeder avec un compte sous restriction : les gains sont suspendus
            tant que la restriction dure.</li>
    </ul>
</section>

<?php if ($facts['shop_enabled']) : ?>
    <section class="card settings__card">
        <h3 class="settings__section">Ce que les points permettent d'obtenir</h3>

        <div class="wiki-table-wrap">
            <table class="wiki-table">
                <thead>
                    <tr><th>Achat</th><th>Coût</th><th>Effet</th></tr>
                </thead>
                <tbody>
                    <tr>
                        <td>Upload crédité</td>
                        <td><strong><?= e($facts['points_per_gb']) ?></strong> points par Go</td>
                        <td>Ajoute de l'upload à votre ratio, sans toucher à l'upload réel.</td>
                    </tr>
                    <tr>
                        <td>Freeleech personnel — 24 h</td>
                        <td><strong><?= e($facts['freeleech_day_cost']) ?></strong> points</td>
                        <td>Vos téléchargements ne comptent pas dans le ratio, et n'engagent aucun seed.</td>
                    </tr>
                    <tr>
                        <td>Freeleech personnel — 7 jours</td>
                        <td><strong><?= e($facts['freeleech_week_cost']) ?></strong> points</td>
                        <td>Même chose, sur une semaine.</td>
                    </tr>
                    <tr>
                        <td>Invitation</td>
                        <td><strong><?= e($facts['invite_cost']) ?></strong> points</td>
                        <td>
                            Un accès pour quelqu'un que vous parrainez.
                            <?= e($facts['invite_max']) ?> au maximum.
                        </td>
                    </tr>
                    <tr>
                        <td>Rachat d'un Hit &amp; Run</td>
                        <td><strong><?= e($facts['hnr_buyback_cost']) ?></strong> points</td>
                        <td>
                            Lève un Hit &amp; Run expiré : il ne compte plus dans
                            vos infractions. Une restriction déjà appliquée reste
                            en place, et un Hit &amp; Run encore en cours se règle
                            en seedant.
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <p class="settings__note">
            La semaine de freeleech revient à
            <?= e(number_format($facts['freeleech_week_cost'] / 7, 1, ',', '')) ?> points par jour
            contre <?= e($facts['freeleech_day_cost']) ?> à l'unité : elle n'est
            intéressante que si vous téléchargez plusieurs jours d'affilée.
        </p>
    </section>
<?php endif; ?>

<?php if ($facts['gift_enabled']) : ?>
    <section class="card settings__card">
        <h3 class="settings__section">Offrir des points</h3>

        <dl class="wiki-facts">
            <div class="wiki-facts__row">
                <dt>Don minimum</dt>
                <dd><?= e($facts['gift_min']) ?> points</dd>
            </div>
            <div class="wiki-facts__row">
                <dt>Retenue</dt>
                <dd><?= e($facts['gift_fee_percent']) ?> %</dd>
            </div>
        </dl>

        <?php if ((int) $facts['gift_fee_percent'] > 0) : ?>
            <p class="settings__note">
                Sur un don de 100 points, le bénéficiaire en reçoit
                <?= e(100 - (int) $facts['gift_fee_percent']) ?> : la retenue
                détruit la différence, pour éviter que des points circulent en
                boucle entre comptes complices.
            </p>
        <?php endif; ?>
    </section>
<?php endif; ?>
<?php
$body = ob_get_clean();

echo $view->include('wiki.partials.layout', [
    'heading' => $heading,
    'intro' => $intro,
    'section' => $section,
    'sections' => $sections,
    'body' => $body,
]);

$view->stop();
