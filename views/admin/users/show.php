<?php

declare(strict_types=1);

/**
 * Dossier d'un membre pour l'administration.
 *
 * État du compte (stats, rôle, restriction), avertissements et notes internes.
 * La hiérarchie est vérifiée dans le service, pas affichée ici.
 *
 * @var AtlasTorrent\Core\View\View $view
 * @var array<string, mixed> $data
 * @var array{total: int, remaining: int, failed: int} $migrationProgress
 * @var int $migratedWithoutTeam
 * @var array<int, array<string, mixed>> $memberTeams
 * @var array<int, string> $levels
 * @var array<int, array<string, mixed>> $roles
 * @var string $csrfToken
 * @var callable(string): bool $can
 * @var bool $canDeleteAccount
 * @var bool $canResetAccess
 * @var string|null $issuedCode
 */

$view->extend('layouts.app');
$view->start('content');

$user = $data['user'];
$selectedRoleDesc = '';
foreach ($roles as $r) {
    if ((int) $r['id'] === $user->primaryRoleId) {
        $selectedRoleDesc = (string) $r['description'];
    }
}
?>
<header class="page__header">
    <div>
        <h1 class="page__title"><?= e($user->username) ?></h1>
        <p class="page__subtitle">
            <?= e($data['role']['display_name'] ?? 'Sans rôle') ?>
            · inscrit <?= e(relative_time($user->createdAt)) ?>
            · niveau de restriction : <?= e($data['restriction_label']) ?>
        </p>
    </div>
</header>

<section class="card" id="suivi-migration">
    <h3 class="settings__section">Suivi de la reprise des fiches</h3>
    <p class="field__hint">
        Désigne un compte qui peut suivre l'avancement de la reprise des fiches
        de ce membre et remettre les échecs en file. Le lien à lui donner :
        <a href="/migration/suivi/<?= e($user->id) ?>">/migration/suivi/<?= e($user->id) ?></a>.
    </p>
    <dl class="stat-grid">
        <div class="stat-mini">
            <dt class="stat-mini__label">Fiches dans le lot</dt>
            <dd class="stat-mini__value"><?= e((string) $migrationProgress['total']) ?></dd>
        </div>
        <div class="stat-mini">
            <dt class="stat-mini__label">Restantes</dt>
            <dd class="stat-mini__value"><?= e((string) $migrationProgress['remaining']) ?></dd>
        </div>
        <div class="stat-mini">
            <dt class="stat-mini__label">En erreur</dt>
            <dd class="stat-mini__value"><?= e((string) $migrationProgress['failed']) ?></dd>
        </div>
    </dl>
    <form method="post" action="/administration/utilisateurs/<?= e($user->id) ?>/suivi-migration">
        <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
        <label class="field__label" for="migration-helper">Pseudo de l'aidant</label>
        <input class="field__input" id="migration-helper" name="helper" required maxlength="32">
        <button type="submit" class="button button--primary" name="action" value="grant">Accorder l'accès</button>
        <button type="submit" class="button button--ghost" name="action" value="revoke">Retirer l'accès</button>
    </form>
</section>

<?php if ($migratedWithoutTeam > 0 && $memberTeams !== []) : ?>
    <section class="card" id="rattacher-team">
        <h3 class="settings__section">Rattacher les fiches reprises à une team</h3>
        <p class="field__hint">
            <?= e((string) $migratedWithoutTeam) ?> fiche<?= $migratedWithoutTeam > 1 ? 's' : '' ?> reprise<?= $migratedWithoutTeam > 1 ? 's' : '' ?>
            de ce membre n'ont pas de team. Elles seront rattachées à la team choisie, sans changer
            leur statut ni leur validation. Seules les teams du membre sont proposées.
        </p>
        <form method="post" action="/administration/utilisateurs/<?= e($user->id) ?>/rattacher-team">
            <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
            <label class="field__label" for="migration-team">Team</label>
            <select class="field__input" id="migration-team" name="team_id" required>
                <option value="">Choisir une team</option>
                <?php foreach ($memberTeams as $team) : ?>
                    <option value="<?= e($team['id']) ?>"><?= e($team['name']) ?></option>
                <?php endforeach; ?>
            </select>
            <button type="submit" class="button button--primary">Rattacher <?= e((string) $migratedWithoutTeam) ?> fiche<?= $migratedWithoutTeam > 1 ? 's' : '' ?></button>
        </form>
    </section>
<?php endif; ?>

<section class="card">
    <h3 class="settings__section">Compte</h3>
    <div class="stat-grid">
        <div class="stat-mini">
            <p class="stat-mini__label">Ratio</p>
            <p class="stat-mini__value"><?= e(format_ratio((int) $data['effective_upload'], (int) $data['downloaded'])) ?></p>
        </div>
        <div class="stat-mini">
            <p class="stat-mini__label">Upload</p>
            <p class="stat-mini__value"><?= e(format_bytes((int) $data['effective_upload'])) ?></p>
        </div>
        <div class="stat-mini">
            <p class="stat-mini__label">Download</p>
            <p class="stat-mini__value"><?= e(format_bytes((int) $data['downloaded'])) ?></p>
        </div>
        <div class="stat-mini">
            <p class="stat-mini__label">Points bonus</p>
            <p class="stat-mini__value"><?= e(number_format((float) $data['bonus_points'], 1)) ?></p>
        </div>
        <div class="stat-mini">
            <p class="stat-mini__label">Ancienneté</p>
            <p class="stat-mini__value"><?= e((string) $data['seniority_days']) ?> jour<?= (int) $data['seniority_days'] > 1 ? 's' : '' ?></p>
        </div>
        <div class="stat-mini">
            <p class="stat-mini__label">Niveau</p>
            <p class="stat-mini__value"><?= e((string) $data['level']) ?></p>
        </div>
        <div class="stat-mini">
            <p class="stat-mini__label">Réputation</p>
            <p class="stat-mini__value"><?= e((string) $data['reputation']) ?></p>
        </div>
    </div>
</section>

<?php // Confiance interne (ANTI_ABUSE.md) : synthèse d'agrégats à l'usage du
      // staff, jamais affichée au membre. Le score et le détail des facteurs
      // sont calculés à la lecture du dossier. ?>
<section class="card">
    <h3 class="settings__section">Confiance interne</h3>
    <p class="field__hint">
        Score interne de 0 à 1000, jamais exposé au membre. Il pondère
        l'ancienneté, le ratio, le seed et la participation contre les
        sanctions en cours.
    </p>

    <?php $trust = $data['trust'];
          $tone = in_array($trust['risk_level'], ['excellent', 'good'], true)
              ? 'success'
              : (in_array($trust['risk_level'], ['low', 'critical'], true) ? 'warning' : null); ?>
    <?= $view->include('components.progress', [
        'percent' => (int) round($trust['score'] / 10),
        'label' => $trust['risk_label'],
        'value' => sprintf('%d / 1000', (int) $trust['score']),
        'tone' => $tone,
    ]) ?>

    <div class="stat-grid">
        <div class="stat-mini">
            <p class="stat-mini__label">Positif</p>
            <p class="stat-mini__value">+<?= e((string) $trust['positive']) ?></p>
        </div>
        <div class="stat-mini">
            <p class="stat-mini__label">Négatif</p>
            <p class="stat-mini__value">−<?= e((string) $trust['negative']) ?></p>
        </div>
        <div class="stat-mini">
            <p class="stat-mini__label">Avertissements actifs</p>
            <p class="stat-mini__value"><?= e((string) $trust['factors']['warnings_active']) ?></p>
        </div>
        <div class="stat-mini">
            <p class="stat-mini__label">H&R en attente</p>
            <p class="stat-mini__value"><?= e((string) $trust['factors']['hr_pending']) ?></p>
        </div>
        <div class="stat-mini">
            <p class="stat-mini__label">Infractions H&R</p>
            <p class="stat-mini__value"><?= e((string) $trust['factors']['hr_infractions']) ?></p>
        </div>
        <div class="stat-mini">
            <p class="stat-mini__label">Interdictions de module</p>
            <p class="stat-mini__value"><?= e((string) $trust['factors']['module_bans']) ?></p>
        </div>
    </div>
</section>

<div class="admin-dossier">
    <section class="card">
        <h3 class="settings__section">Restriction</h3>
        <form class="form" method="post" action="/administration/utilisateurs/<?= e($user->id) ?>/restriction">
            <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">

            <div class="field">
                <label class="field__label" for="champ-niveau">Niveau</label>
                <select class="field__input" id="champ-niveau" name="level" required>
                    <?php foreach ($levels as $valeur => $libelle) : ?>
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
                <button class="button button--primary" type="submit">Appliquer</button>
            </div>
        </form>

        <?php $restrictionHistory = $data['restriction_history'] ?? []; ?>
        <?php if ($restrictionHistory !== []) : ?>
            <h4 class="settings__subsection">Historique des restrictions</h4>
            <ul class="notes">
                <?php foreach ($restrictionHistory as $entry) : ?>
                    <?php
                    $lvl = (int) $entry['level'];
                    $lvlLabel = $levels[$lvl] ?? (string) $lvl;
                    $isLifted = $entry['lifted_at'] !== null;
                    ?>
                    <li class="notes__item">
                        <p>
                            <strong><?= e($lvlLabel) ?></strong>
                            — par <?= e((string) ($entry['set_by_name'] ?? 'Inconnu')) ?>
                            le <?= e((string) $entry['created_at']) ?>
                        </p>
                        <?php if ($entry['reason'] !== null) : ?>
                            <p class="muted"><?= e((string) $entry['reason']) ?></p>
                        <?php endif; ?>
                        <?php if ($isLifted) : ?>
                            <p class="muted">
                                Levée par <?= e((string) ($entry['lifted_by_name'] ?? 'Inconnu')) ?>
                                le <?= e((string) $entry['lifted_at']) ?>
                            </p>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>

    <section class="card">
        <h3 class="settings__section">Rôle principal</h3>
        <form class="form" method="post" action="/administration/utilisateurs/<?= e($user->id) ?>/role">
            <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">

            <div class="field">
                <label class="field__label" for="champ-role">Rôle</label>
                <select class="field__input" id="champ-role" name="role_id" required>
                    <?php foreach ($roles as $role) : ?>
                        <option value="<?= e($role['id']) ?>"<?= $user->primaryRoleId === (int) $role['id'] ? ' selected' : '' ?>
                                data-description="<?= e($role['description']) ?>">
                            <?= e($role['display_name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <p class="field__hint" id="role-description"><?= e($selectedRoleDesc) ?></p>
            </div>

            <div class="form__actions">
                <button class="button button--primary" type="submit">Changer le rôle</button>
            </div>
        </form>
    </section>
</div>

<?php // Interdictions par module : coupent une seule activité (forum, jeux,
      // messagerie) sans restreindre le compte entier. Complémentaires au
      // niveau de restriction, elles sont levables de la même façon.
      $banModules = [
          'forum' => 'Forum',
          'games' => 'Jeux',
          'messages' => 'Messagerie privée',
          'uploads' => 'Envoi de torrents',
      ];
      $activeBans = [];
      foreach (($data['module_bans'] ?? []) as $ban) {
          $activeBans[(string) $ban['module']] = $ban;
      } ?>
<section class="card">
    <h3 class="settings__section">Interdictions par module</h3>
    <p class="field__hint">
        Une interdiction coupe l'activité visée sans toucher au reste du
        compte. La poser comme la lever requiert la permission de restreindre.
    </p>

    <ul class="settings__breakdown">
        <?php foreach ($banModules as $code => $libelle) : ?>
            <li>
                <span>
                    <strong><?= e($libelle) ?></strong>
                    <?php if (isset($activeBans[$code])) : ?>
                        <span class="tag tag--danger">
                            Interdit<?= $activeBans[$code]['staff_name'] !== null
                                ? ' par ' . e($activeBans[$code]['staff_name'])
                                : '' ?>
                            <?= $activeBans[$code]['created_at'] !== null
                                ? ' le ' . e(relative_time((string) $activeBans[$code]['created_at']))
                                : '' ?>
                        </span>
                    <?php else : ?>
                        <span class="tag">Autorisé</span>
                    <?php endif; ?>
                    <?php if (isset($activeBans[$code]) && $activeBans[$code]['reason'] !== null && $activeBans[$code]['reason'] !== '') : ?>
                        <span class="field__hint"><?= e($activeBans[$code]['reason']) ?></span>
                    <?php endif; ?>
                </span>
                <?php if (isset($activeBans[$code])) : ?>
                    <form method="post" action="/administration/utilisateurs/<?= e($user->id) ?>/module/lever">
                        <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                        <input type="hidden" name="module" value="<?= e($code) ?>">
                        <button class="button button--ghost" type="submit">Lever</button>
                    </form>
                <?php else : ?>
                    <form method="post" action="/administration/utilisateurs/<?= e($user->id) ?>/module/interdire">
                        <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                        <input type="hidden" name="module" value="<?= e($code) ?>">
                        <input type="hidden" name="reason" value="">
                        <button class="button button--danger" type="submit">Interdire</button>
                    </form>
                <?php endif; ?>
            </li>
        <?php endforeach; ?>
    </ul>
</section>

<?php // Les rôles secondaires s'ajoutent au principal : leurs permissions
      // s'unissent. C'est ce qui permet de confier une charge pour un temps
      // sans déclasser le rôle d'origine. ?>
<section class="card">
    <h3 class="settings__section">Rôles secondaires</h3>
    <p class="field__hint">
        Ils s'ajoutent au rôle principal sans le remplacer. Une échéance vide
        donne un rôle permanent.
    </p>

    <?php if (($data['secondary_roles'] ?? []) === []) : ?>
        <p class="empty__text">Aucun rôle secondaire.</p>
    <?php else : ?>
        <ul class="settings__breakdown">
            <?php foreach ($data['secondary_roles'] as $secondaire) : ?>
                <li>
                    <span>
                        <?= e($secondaire['display_name']) ?>
                        <?php if ($secondaire['expires_at'] === null) : ?>
                            <span class="muted">— permanent</span>
                        <?php elseif ((int) $secondaire['expired'] === 1) : ?>
                            <span class="muted">— expiré le <?= e(short_date((string) $secondaire['expires_at'])) ?></span>
                        <?php else : ?>
                            <span class="muted">— jusqu'au <?= e(short_date((string) $secondaire['expires_at'])) ?></span>
                        <?php endif; ?>
                    </span>

                    <form method="post" action="/administration/utilisateurs/<?= e($user->id) ?>/role-secondaire/retirer">
                        <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                        <input type="hidden" name="role_id" value="<?= e($secondaire['id']) ?>">
                        <button class="button button--small button--danger" type="submit"
                                data-confirm="Retirer ce rôle secondaire ?">Retirer</button>
                    </form>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>

    <form class="form" method="post" action="/administration/utilisateurs/<?= e($user->id) ?>/role-secondaire/accorder">
        <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">

        <div class="field">
            <label class="field__label" for="champ-role-secondaire">Rôle à accorder</label>
            <select class="field__input" id="champ-role-secondaire" name="role_id" required>
                <?php foreach ($roles as $role) : ?>
                    <?php if ((int) $role['id'] === $user->primaryRoleId) { continue; } ?>
                    <option value="<?= e($role['id']) ?>"><?= e($role['display_name']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="field">
            <label class="field__label" for="champ-role-echeance">Échéance</label>
            <input class="field__input" id="champ-role-echeance" type="datetime-local" name="expires_at">
            <p class="field__hint">Laisser vide pour un rôle permanent.</p>
        </div>

        <div class="form__actions">
            <button class="button button--primary" type="submit">Accorder</button>
        </div>
    </form>
</section>

<section class="card">
    <h3 class="settings__section">Avertissements en cours</h3>

    <?php if ($data['warnings_active'] === []) : ?>
        <p class="muted">Aucun avertissement en cours.</p>
    <?php else : ?>
        <div class="table">
            <table>
                <thead>
                <tr><th>Gravité</th><th>Motif</th><th>Émis</th><th>Expiration</th></tr>
                </thead>
                <tbody>
                <?php foreach ($data['warnings_active'] as $warning) : ?>
                    <tr>
                        <td><?= e(\AtlasTorrent\Services\Staff\WarningService::levelLabel((int) $warning['level'])) ?></td>
                        <td><?= e($warning['reason']) ?></td>
                        <td><?= e(relative_time((string) $warning['issued_at'])) ?></td>
                        <td>
                            <?php if ($warning['expires_at'] !== null) : ?>
                                <?= e(relative_time((string) $warning['expires_at'])) ?>
                            <?php else : ?>
                                <span class="muted">—</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>

<section class="card">
    <h3 class="settings__section">Historique des avertissements</h3>

    <?php if ($data['warnings_history'] === []) : ?>
        <p class="muted">Aucun avertissement dans l'historique.</p>
    <?php else : ?>
        <div class="table">
            <table>
                <thead>
                <tr><th>Gravité</th><th>Motif</th><th>Émis</th><th>Levé</th></tr>
                </thead>
                <tbody>
                <?php foreach ($data['warnings_history'] as $warning) : ?>
                    <tr>
                        <td><?= e(\AtlasTorrent\Services\Staff\WarningService::levelLabel((int) $warning['level'])) ?></td>
                        <td><?= e($warning['reason']) ?></td>
                        <td><?= e(relative_time((string) $warning['issued_at'])) ?></td>
                        <td>
                            <?php if ($warning['revoked_at'] !== null) : ?>
                                <?= e(relative_time((string) $warning['revoked_at'])) ?>
                            <?php else : ?>
                                <span class="muted">en cours</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>

<section class="card">
    <h3 class="settings__section">Activité et sanctions</h3>

    <div class="stat-grid">
        <div class="stat-mini">
            <p class="stat-mini__label">H&R en attente</p>
            <p class="stat-mini__value"><?= e((string) $data['hit_and_runs']['pending']) ?></p>
        </div>
        <div class="stat-mini">
            <p class="stat-mini__label">H&R honorées</p>
            <p class="stat-mini__value"><?= e((string) $data['hit_and_runs']['cleared']) ?></p>
        </div>
        <div class="stat-mini">
            <p class="stat-mini__label">Infractions expirées</p>
            <p class="stat-mini__value"><?= e((string) $data['hit_and_runs']['expired']) ?></p>
        </div>
        <div class="stat-mini">
            <p class="stat-mini__label">H&R levées</p>
            <p class="stat-mini__value"><?= e((string) $data['hit_and_runs']['waived']) ?></p>
        </div>
    </div>

    <div class="form__actions">
        <a class="button button--ghost button--small"
           href="/moderation/journal?cible=user-<?= e($user->id) ?>">
            Décisions du journal concernant ce membre
        </a>
    </div>
</section>

<section class="card">
    <h3 class="settings__section">Notes internes du staff</h3>

    <?php if ($data['notes'] === []) : ?>
        <p class="muted">Aucune note pour le moment.</p>
    <?php else : ?>
        <ul class="notes">
            <?php foreach ($data['notes'] as $note) : ?>
                <li class="notes__item">
                    <p class="queue__meta">
                        <?= e($note['author_name']) ?> · <?= e(relative_time((string) $note['created_at'])) ?>
                    </p>
                    <p><?= e($note['note']) ?></p>
                    <form method="post" action="/administration/utilisateurs/<?= e($user->id) ?>/notes/<?= e($note['id']) ?>/supprimer">
                        <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                        <button class="button button--ghost button--small" type="submit"
                                data-confirm="Supprimer cette note ?">
                            Supprimer
                        </button>
                    </form>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>

    <form class="form" method="post" action="/administration/utilisateurs/<?= e($user->id) ?>/notes/ajouter">
        <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
        <?= $view->include('components.field', [
            'name' => 'note',
            'label' => 'Ajouter une note',
            'type' => 'textarea',
            'rows' => 3,
            'required' => true,
            'hint' => 'Visible du staff uniquement.',
        ]) ?>
        <div class="form__actions">
            <button class="button button--primary button--small" type="submit">Ajouter</button>
        </div>
    </form>
</section>
<?php if ($canResetAccess || is_string($issuedCode)) : ?>
    <section id="reinitialisation" class="card">
        <h2 class="settings__section">Réinitialiser l'accès</h2>
        <?php if (is_string($issuedCode)) : ?>
            <div class="alert alert--warning" role="alert">
                Code de récupération à transmettre au membre. <strong>Il n'est affiché qu'une fois.</strong>
                Le membre le saisit sur « Mot de passe oublié » avec son pseudo, puis choisit un nouveau mot de passe.
            </div>
            <p><code><?= e($issuedCode) ?></code></p>
        <?php endif; ?>
        <?php if ($canResetAccess) : ?>
            <p>Pour un membre qui a perdu son mot de passe <strong>et</strong> ses codes de récupération : émet un code
                à usage unique, qui remplace tous ses codes actuels. Transmettez-le par l'adresse de contact de sa demande de support.</p>
            <form class="form" method="post" action="/administration/utilisateurs/<?= e($user->id) ?>/reinitialiser-acces">
                <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                <div class="form__actions">
                    <button class="button button--ghost" type="submit"
                            data-confirm="Émettre un code de récupération pour ce compte ?">Émettre un code</button>
                </div>
            </form>
        <?php endif; ?>
    </section>
<?php endif; ?>
<?php if ($canDeleteAccount) : ?>
    <section id="suppression" class="card">
        <h2 class="settings__section">Suppression définitive du compte</h2>
        <p>Le compte et ses contributions seront supprimés. Ses torrents seront réattribués à un compte anonyme.</p>
        <form class="form" method="post" action="/administration/utilisateurs/<?= e($user->id) ?>/supprimer">
            <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
            <label for="delete-confirmation">Recopiez le pseudo <?= e($user->username) ?></label>
            <input id="delete-confirmation" class="input" name="confirmation" type="text" maxlength="32" autocomplete="off" required>
            <div class="form__actions">
                <button class="button button--danger" type="submit" data-confirm="Supprimer définitivement ce compte ?">
                    Supprimer définitivement
                </button>
            </div>
        </form>
    </section>
<?php endif; ?>
<?php $view->stop(); ?>

<?php $view->start('scripts'); ?>
<script src="<?= e(asset('/assets/js/admin-users.js')) ?>"></script>
<?php $view->stop(); ?>
