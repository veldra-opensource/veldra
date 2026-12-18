<?php

declare(strict_types=1);

/**
 * Menu du compte.
 *
 * Regroupe profil, réglages, thème et déconnexion derrière une seule cible,
 * plutôt que d'aligner des boutons dans la barre.
 *
 * @var AtlasTorrent\Core\View\View $view
 * @var AtlasTorrent\Models\User $user
 * @var string $csrfToken
 * @var callable(string): bool $can
 */
$can ??= static fn (string $permission): bool => false;
$active ??= '';
$canModeration = $can('torrent.validate')
    || $can('moderation.view_reports')
    || $can('moderation.warn')
    || $can('admin.access');
$canAdministration = $can('admin.access')
    || $can('admin.announcements')
    || $can('admin.settings')
    || $can('admin.maintenance');
?>
<div class="dropdown-host" data-component="dropdown">
    <button class="account__trigger" type="button" aria-haspopup="menu" aria-expanded="false" data-dropdown-trigger>
        <?= $view->include('components.avatar', ['username' => $user->username, 'path' => $user->avatarPath]) ?>

        <span class="account__identity">
            <span class="account__name"><?= e($user->username) ?></span>
            <span class="account__level">Niveau <?= e($user->level) ?></span>
        </span>

        <span class="account__caret" aria-hidden="true"></span>
    </button>

    <div class="dropdown" role="menu" data-dropdown-panel hidden>
        <a class="dropdown__item" role="menuitem" href="/wiki">
            <?= $view->include('components.icon', ['name' => 'book', 'class' => 'button__icon']) ?>
            Wiki
        </a>

        <a class="dropdown__item" role="menuitem" href="/profil">
            <?= $view->include('components.icon', ['name' => 'user', 'class' => 'button__icon']) ?>
            Mon profil
        </a>

        <a class="dropdown__item" role="menuitem" href="/boutique">
            <?= $view->include('components.icon', ['name' => 'cart', 'class' => 'button__icon']) ?>
            Boutique
        </a>

        <?php // Masqué comme la Boutique et les Jeux : réglable en
              // administration (donation.enabled), désactivé par défaut. ?>
        <?php if ($donationEnabled ?? false) : ?>
            <a class="dropdown__item" role="menuitem" href="/donation">
                <?= $view->include('components.icon', ['name' => 'gift', 'class' => 'button__icon']) ?>
                Donation
            </a>
        <?php endif; ?>

        <div class="dropdown__separator" role="separator"></div>

        <div class="theme-menu" data-theme-menu>
            <button class="theme-menu__trigger" type="button" role="menuitem" aria-haspopup="menu" aria-expanded="false" aria-label="Choisir le thème">
                <?= $view->include('components.icon', ['name' => 'palette', 'class' => 'button__icon']) ?>
                <span class="theme-menu__label">Thème et options</span>
                <?= $view->include('components.icon', ['name' => 'chevron', 'class' => 'theme-menu__chevron']) ?>
            </button>

            <div class="theme-submenu" role="menu" aria-label="Apparence du site">
                <?php
                $prefs = $displayPreferences ?? [];
                $theme = (string) ($prefs['theme'] ?? 'dark');
                $chatSize = (string) ($prefs['chatSize'] ?? 'max');
                ?>

                <div class="theme-submenu__section">
                <p class="theme-submenu__heading">Fond</p>
                <div class="theme-submenu__mode" role="group" aria-label="Fond du thème">
                    <?php foreach ([
                        'auto' => 'Système',
                        'dark' => 'Sombre',
                        'light' => 'Clair',
                    ] as $valeur => $libelle) : ?>
                        <button class="theme-mode" type="button" role="menuitemradio"
                                aria-checked="<?= $theme === $valeur ? 'true' : 'false' ?>"
                                data-theme-mode="<?= e($valeur) ?>"><?= e($libelle) ?></button>
                    <?php endforeach; ?>
                </div>
                </div>

                <div class="theme-submenu__section">
                <p class="theme-submenu__heading">Couleurs</p>
                <label class="theme-submenu__field">
                    <span>Principale</span>
                    <input type="color" data-theme-color="primary" value="#4f7cff" aria-label="Couleur principale">
                </label>

                <label class="theme-submenu__field">
                    <span>Accent</span>
                    <input type="color" data-theme-color="accent" value="#00d2b8" aria-label="Couleur d'accent">
                </label>
                </div>

                <button class="theme-submenu__reset" type="button" role="menuitem" data-theme-reset>
                    <?= $view->include('components.icon', ['name' => 'reset', 'class' => 'theme-submenu__reset-icon']) ?>
                    Réinitialiser les couleurs
                </button>

                <div class="theme-submenu__divider" role="separator"></div>

                <div class="theme-submenu__section">
                <p class="theme-submenu__heading">Confort</p>
                <?php foreach ([
                    ['display.compact', 'Affichage compact', (bool) ($prefs['compact'] ?? false)],
                    ['display.reduce_motion', 'Réduire les animations', (bool) ($prefs['reduceMotion'] ?? false)],
                    ['display.hide_adult', 'Masquer le contenu adulte', (bool) ($prefs['hideAdult'] ?? false)],
                    ['display.show_chat', 'Afficher le chat', (bool) ($prefs['showChat'] ?? true)],
                    ['display.chat_alerts', 'Alerter des nouveaux messages du chat', (bool) ($prefs['chatAlerts'] ?? false)],
                    ['display.list_covers', 'Afficher les pochettes dans la liste', (bool) ($prefs['listCovers'] ?? false)],
                ] as [$clef, $libelle, $actif]) : ?>
                    <label class="theme-submenu__switch">
                        <input type="checkbox" data-pref="<?= e($clef) ?>" <?= $actif ? 'checked' : '' ?>>
                        <span><?= e($libelle) ?></span>
                    </label>
                <?php endforeach; ?>
                <p class="theme-submenu__heading">Taille du chat à l’ouverture</p>
                <div class="theme-submenu__mode" role="group" aria-label="Taille par défaut du chat">
                    <?php foreach (['max' => 'Maximisée', 'normal' => 'Fenêtre'] as $valeur => $libelle) : ?>
                        <button class="theme-mode" type="button" role="menuitemradio"
                                aria-checked="<?= $chatSize === $valeur ? 'true' : 'false' ?>"
                                data-pref="display.chat_size" data-pref-value="<?= e($valeur) ?>">
                            <?= e($libelle) ?>
                        </button>
                    <?php endforeach; ?>
                </div>
                </div>

                <div class="theme-submenu__divider" role="separator"></div>
            </div>
        </div>

        <?php if ($canModeration || $canAdministration) : ?>
            <div class="dropdown__separator" role="separator"></div>

            <?php if ($canModeration) : ?>
                <a class="dropdown__item" role="menuitem" href="/moderation"
                   <?php if ($active === 'moderation') : ?>aria-current="page"<?php endif; ?>>
                    <?= $view->include('components.icon', ['name' => 'shield', 'class' => 'button__icon']) ?>
                    Modération
                </a>
            <?php endif; ?>

            <?php if ($canAdministration) : ?>
                <a class="dropdown__item" role="menuitem" href="/administration"
                   <?php if ($active === 'admin') : ?>aria-current="page"<?php endif; ?>>
                    <?= $view->include('components.icon', ['name' => 'wrench', 'class' => 'button__icon']) ?>
                    Administration
                </a>
            <?php endif; ?>
        <?php endif; ?>

        <div class="dropdown__separator" role="separator"></div>

        <a class="dropdown__item" role="menuitem" href="/comptes"
           <?php if ($active === 'accounts') : ?>aria-current="page"<?php endif; ?>>
            <?= $view->include('components.icon', ['name' => 'users', 'class' => 'button__icon']) ?>
            Switch
        </a>

        <form method="post" action="/connexion/deconnexion">
            <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
            <button class="dropdown__item dropdown__item--danger" role="menuitem" type="submit">
                <?= $view->include('components.icon', ['name' => 'logout', 'class' => 'button__icon']) ?>
                Déconnexion
            </button>
        </form>
    </div>
</div>
