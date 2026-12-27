<?php

declare(strict_types=1);

/**
 * Fenêtre flottante du chat global, ouverte depuis le raccourci de la barre
 * latérale.
 *
 * Le contenu est chargé à l'ouverture seulement : tant que la fenêtre reste
 * fermée, la page ne fait aucune requête au chat. Les messages sont construits
 * en DOM par le script, jamais en HTML injecté.
 *
 * @var AtlasTorrent\Core\View\View $view
 */
$chatSize = (string) (($displayPreferences ?? [])['chatSize'] ?? 'max');
$chatMaximisee = $chatSize !== 'normal';
?>
<div class="global-chat" data-global-chat <?= $chatMaximisee ? 'data-chat-maximized' : '' ?>>
    <section class="global-chat__panel" id="global-chat-panel" data-chat-panel hidden
             aria-label="Chat de la communauté">
        <header class="global-chat__head">
            <nav class="global-chat__tabs" data-chat-tabs aria-label="Salons"></nav>
            <button class="global-chat__resize" type="button" data-chat-resize
                    aria-label="<?= $chatMaximisee ? 'Restaurer la taille du chat' : 'Agrandir le chat au maximum' ?>"
                    aria-pressed="<?= $chatMaximisee ? 'true' : 'false' ?>"
                    title="<?= $chatMaximisee ? 'Restaurer la taille' : 'Agrandir au maximum' ?>">
                <?= $view->include('components.icon', ['name' => 'maximize', 'class' => 'button__icon global-chat__resize-icon global-chat__resize-icon--maximize']) ?>
                <?= $view->include('components.icon', ['name' => 'minimize', 'class' => 'button__icon global-chat__resize-icon global-chat__resize-icon--minimize']) ?>
            </button>
            <button class="global-chat__close" type="button" data-chat-close aria-label="Fermer le chat">
                <?= $view->include('components.icon', ['name' => 'close', 'class' => 'button__icon']) ?>
            </button>
        </header>

        <ol class="global-chat__messages" data-chat-messages aria-live="polite"></ol>

        <p class="global-chat__status" data-chat-status hidden></p>

        <form class="global-chat__form" data-chat-form>
            <label class="sr-only" for="global-chat-input">Votre message</label>
            <label class="button button--small global-chat__attach" title="Envoyer une image">
                <?= $view->include('components.icon', ['name' => 'image', 'class' => 'button__icon']) ?>
                <span class="sr-only">Envoyer une image</span>
                <input class="sr-only" type="file" accept="image/jpeg,image/png,image/gif,image/webp" data-chat-image>
            </label>
            <input class="field__input global-chat__input" id="global-chat-input" type="text"
                   maxlength="500" autocomplete="off" placeholder="Écrire un message…" data-chat-input>
            <button class="button button--primary button--small" type="submit">Envoyer</button>
        </form>
    </section>
</div>
