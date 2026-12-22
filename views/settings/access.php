<?php

declare(strict_types=1);

/**
 * Réglages — accès : clé d'announce et jetons d'API.
 *
 * La clé est masquée au chargement et révélée à la demande : elle vaut un mot
 * de passe, et rester affichée à l'écran suffit à la faire fuiter par-dessus
 * l'épaule ou dans une capture.
 *
 * @var AtlasTorrent\Core\View\View $view
 * @var string $passkey
 * @var array<int, string> $announceUrls
 * @var bool $trackerConfigured
 * @var array<int, array<string, mixed>> $tokens
 * @var int $maxTokens
 * @var array<string, string> $tokenScopes
 * @var bool $apiSubmission
 * @var string|null $newToken
 * @var string $section
 * @var string $rssKey
 * @var string|null $mobileQr
 * @var int $mobileQrMinutes
 * @var string $siteUrl
 * @var string $csrfToken
 */

$view->extend('layouts.app');
$view->start('content');

ob_start();
?>
<?php if (is_string($newToken) && $newToken !== '') : ?>
    <section class="card settings__card settings__card--highlight">
        <h3 class="settings__section">Votre nouveau jeton</h3>

        <div class="alert alert--warning" role="alert">
            Copiez ce jeton pour configurer votre application. Conservez-le en lieu sûr.
        </div>

        <?= $view->include('components.secret', [
            'value' => $newToken,
            'label' => 'Jeton d’API',
            'revealed' => true,
        ]) ?>
    </section>
<?php endif; ?>

<section class="card settings__card">
    <h3 class="settings__section">Clé d’announce</h3>

    <p class="settings__note">
        Elle identifie votre compte auprès du tracker. <strong>Ne la partagez
        jamais</strong> : quiconque la détient télécharge à votre place, et le
        trafic est décompté de votre ratio.
    </p>

    <?= $view->include('components.secret', [
        'value' => $passkey,
        'label' => 'Votre clé',
    ]) ?>

    <?php if ($announceUrls !== []) : ?>
        <h4 class="settings__subsection">URL d’announce</h4>
        <p class="settings__note">
            À recopier dans votre client si vous ajoutez un torrent à la main.
            Plusieurs adresses permettent au client de basculer si l’une tombe.
            Votre clé y est masquée : « Copier » reprend l’adresse complète.
        </p>

        <?php foreach ($announceUrls as $index => $url) : ?>
            <?= $view->include('components.secret', [
                'value' => $url,
                'label' => 'Adresse ' . ($index + 1),
                'revealed' => true,
                // L'adresse doit rester lisible — c'est elle qu'on vérifie —
                // mais la clé qu'elle contient est le secret du compte.
                'secretPart' => $passkey,
            ]) ?>
        <?php endforeach; ?>
    <?php else : ?>
        <div class="alert alert--info" role="alert">
            Aucune adresse d’announce n’est configurée sur ce serveur. Les
            fichiers .torrent ne peuvent pas encore être générés.
        </div>
    <?php endif; ?>

    <p class="settings__note">
        À régénérer si vous pensez que votre clé a fuité — elle identifie votre
        compte à elle seule. <strong>Vos torrents en cours s’arrêteront tous</strong> :
        la clé est inscrite dans chaque fichier <code>.torrent</code>, il faudra
        les retélécharger depuis le site. Vos données déjà téléchargées, elles,
        sont conservées.
    </p>

    <p class="diagnostic__actions">
        <button class="button button--ghost button--danger button--small"
                type="button"
                data-key-regen
                data-action="/parametres/acces/passkey"
                data-titre="Régénérer la clé d’announce"
                data-detail="Tous vos torrents en cours s’arrêteront : il faudra retélécharger chaque fichier .torrent depuis le site.">
            Régénérer la clé d’announce
        </button>
    </p>
</section>

<section class="card settings__card">
    <h3 class="settings__section">Clé RSS</h3>

    <p class="settings__note">
        Permet à un agrégateur de suivre les nouveautés du catalogue sans se
        connecter. Elle est <strong>distincte de votre clé d’announce</strong> :
        un flux se colle dans une application tierce, se partage par mégarde,
        traîne dans un historique. Celle-là ne donne accès qu’à la lecture du
        catalogue et au téléchargement de vos <code>.torrent</code> — jamais à
        votre compte, et elle se remplace sans toucher à vos torrents en cours.
    </p>

    <?= $view->include('components.secret', [
        'value' => $siteUrl . '/rss/' . $rssKey,
        'label' => 'Adresse de votre flux',
        'revealed' => true,
        'secretPart' => $rssKey,
    ]) ?>

    <h4 class="settings__subsection">S’abonner à une partie du catalogue</h4>
    <p class="settings__note">
        Ajoutez un paramètre à l’adresse pour ne suivre qu’une tranche :
    </p>

    <ul class="settings__breakdown">
        <li><span><code>?categorie=films</code></span><span>une seule catégorie</span></li>
        <li><span><code>?q=1080p</code></span><span>les titres contenant ce mot</span></li>
        <li><span><code>?exclusif=1</code></span><span>les exclusivités du site</span></li>
    </ul>

    <p class="settings__note">
        Les paramètres se combinent : <code>?categorie=series&amp;q=VOSTFR</code>.
        Le flux respecte vos réglages d’affichage, contenu adulte compris.
    </p>

    <p class="diagnostic__actions">
        <button class="button button--ghost button--danger button--small"
                type="button"
                data-key-regen
                data-action="/parametres/acces/rss"
                data-titre="Régénérer la clé RSS"
                data-detail="Votre agrégateur cessera de recevoir le flux tant qu’il n’aura pas la nouvelle adresse.">
            Régénérer la clé RSS
        </button>
    </p>
</section>

<section class="card settings__card" id="qr-mobile">
    <h3 class="settings__section">Se connecter avec mon QR code</h3>

    <p class="settings__note">
        Connectez l’application mobile Veldra sans retaper votre mot de passe :
        confirmez votre mot de passe, puis scannez le QR code depuis l’écran de
        connexion de l’application. Il ne sert qu’une fois et expire au bout de
        <?= e($mobileQrMinutes) ?> minutes. Ne le montrez à personne : il ouvre
        une session sur votre compte.
    </p>

    <?php if ($mobileQr !== null) : ?>
        <div class="settings__qr">
            <?php /* SVG produit par AtlasTorrent\Support\QrCode : chiffres et balises fixes uniquement. */ ?>
            <?= $mobileQr ?>
            <p class="field__hint">Scannez-le maintenant : il expire dans <?= e($mobileQrMinutes) ?> minutes.</p>
        </div>
    <?php else : ?>
        <form class="form settings__inline-form" method="post" action="/parametres/acces/qr-mobile">
            <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
            <div class="field">
                <label class="field__label" for="qr-password">Mot de passe</label>
                <input class="field__input" id="qr-password" type="password" name="password"
                       autocomplete="current-password" maxlength="255" required>
            </div>
            <div class="form-actions">
                <button class="button button--primary" type="submit">Afficher mon QR code</button>
            </div>
        </form>
    <?php endif; ?>
</section>

<section class="card settings__card">
    <h3 class="settings__section">Jetons d’API</h3>

    <p class="settings__note">
        Permettent à une application externe d’agir en votre nom sans connaître
        votre mot de passe — et de lui retirer cet accès sans rien changer
        d’autre. <?= e(count($tokens)) ?> actif<?= count($tokens) > 1 ? 's' : '' ?>
        sur <?= e($maxTokens) ?>.
    </p>

    <p class="settings__note">
        Pour relier Prowlarr, Sonarr ou Radarr, suivez l’<a href="/wiki/api">aide API</a> :
        elle explique l’adresse de l’indexeur et où coller le jeton.
    </p>

    <?php // FEATURES.md prévoyait ce mode d'emploi « quand des endpoints
          // publics existeront ». Ils existent. ?>
    <details class="settings__details">
        <summary>Comment s’en servir</summary>

        <p class="settings__note">
            Le jeton se présente dans l’en-tête <code>Authorization</code>. Il
            ne se met pas dans l’adresse : une URL se retrouve dans les
            journaux de tous les intermédiaires, et le jeton avec elle. Seule
            exception, l’indexeur Torznab, dont les logiciels n’envoient pas
            d’en-tête (voir l’<a href="/wiki/api">aide API</a>).
        </p>

        <pre class="nfo">curl -H "Authorization: Bearer VOTRE_JETON" \
     <?= e($announceUrls === [] ? 'https://votre-site/api/v1/moi' : 'https://' . (parse_url($announceUrls[0], PHP_URL_HOST) ?: 'votre-site') . '/api/v1/moi') ?></pre>

        <p class="settings__note">Points d’entrée disponibles :</p>

        <ul class="settings__breakdown">
            <li><span><code>GET /api/v1/moi</code></span><span>votre compte, votre ratio, vos adresses d’annonce</span></li>
            <li><span><code>GET /api/v1/torrents</code></span><span>catalogue — <code>q</code>, <code>categorie</code>, <code>freeleech</code>, <code>tri</code>, <code>page</code></span></li>
            <li><span><code>GET /api/v1/torrents/{id}</code></span><span>fiche détaillée et liste des fichiers</span></li>
            <li><span><code>GET /api/v1/torrents/{id}/fichier</code></span><span>le <code>.torrent</code>, avec votre clé</span></li>
            <li><span><code>GET /api/v1/categories</code></span><span>catégories, avec leurs identifiants et leurs attributs</span></li>
            <?php if ($apiSubmission) : ?>
                <li><span><code>POST /api/v1/torrents</code></span><span>publier un torrent — jeton avec la portée « Publier des torrents »</span></li>
            <?php endif; ?>
        </ul>

        <p class="settings__note">
            120 requêtes par minute et par jeton. Au-delà, l’API répond
            <code>429</code> : espacez les appels plutôt que de créer un
            second jeton.
        </p>
    </details>

    <?php if ($tokens === []) : ?>
        <?= $view->include('components.empty', [
            'icon' => 'lock',
            'title' => 'Aucun jeton',
            'text' => 'Créez-en un pour connecter une application externe.',
        ]) ?>
    <?php else : ?>
        <ul class="token-list">
            <?php foreach ($tokens as $token) : ?>
                <li class="token-list__item">
                    <div class="token-list__main">
                        <strong><?= e($token['name']) ?></strong>
                        <span class="token-list__meta">
                            <code><?= e($token['prefix']) ?>…</code>
                            · créé <?= e(relative_time($token['created_at'])) ?>
                            · <?= in_array('upload', $token['scopes'] ?? [], true)
                                ? 'lecture et publication'
                                : 'lecture seule' ?>
                            <?= in_array('site', $token['scopes'] ?? [], true) ? '· ouvre le site dans Veldra Upload' : '' ?>
                        </span>
                    </div>

                    <?php if ($token['secret'] !== null) : ?>
                        <?= $view->include('components.secret', [
                            'label' => 'Jeton API',
                            'value' => $token['secret'],
                        ]) ?>
                    <?php endif; ?>

                    <?php $publie = in_array('upload', $token['scopes'] ?? [], true); ?>
                    <form method="post" action="/parametres/acces/jetons/<?= e($token['id']) ?>/publication">
                        <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                        <input type="hidden" name="upload" value="<?= $publie ? '0' : '1' ?>">
                        <button class="button button--ghost button--small" type="submit">
                            <?= $publie ? 'Retirer la publication' : 'Autoriser la publication' ?>
                        </button>
                    </form>

                    <?php $site = in_array('site', $token['scopes'] ?? [], true); ?>
                    <form method="post" action="/parametres/acces/jetons/<?= e($token['id']) ?>/site">
                        <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                        <input type="hidden" name="site" value="<?= $site ? '0' : '1' ?>">
                        <button class="button button--ghost button--small" type="submit"
                                title="Veldra Upload connecte alors aussi le site affiché dans sa fenêtre">
                            <?= $site ? 'Retirer l’ouverture du site' : 'Autoriser l’ouverture du site' ?>
                        </button>
                    </form>

                    <form method="post" action="/parametres/acces/jetons/<?= e($token['id']) ?>/revoquer"
                          data-confirm="Révoquer ce jeton ? L’application qui l’utilise perdra l’accès.">
                        <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                        <button class="button button--ghost button--small button--danger" type="submit">
                            Révoquer
                        </button>
                    </form>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>

    <?php if (count($tokens) < $maxTokens) : ?>
        <form class="form settings__inline-form" method="post" action="/parametres/acces/jetons">
            <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">

            <div class="field">
                <label class="field__label" for="token-name">Nouveau jeton</label>
                <input class="field__input" id="token-name" type="text" name="name" maxlength="60"
                       placeholder="À quoi va-t-il servir ?" required>
                <p class="field__hint">Le nom ne sert qu’à vous : il vous permettra de savoir lequel révoquer.</p>
            </div>

            <?php foreach ($tokenScopes as $scope => $libelle) : ?>
                <div class="field field--checkbox">
                    <input class="field__checkbox" type="checkbox" id="token-scope-<?= e($scope) ?>"
                           name="scopes[]" value="<?= e($scope) ?>">
                    <label class="field__label" for="token-scope-<?= e($scope) ?>"><?= e($libelle) ?></label>
                </div>
            <?php endforeach; ?>
            <p class="field__hint">
                Sans case cochée, le jeton ne fait que lire. Ne cochez « Publier des torrents »
                que pour un outil d’envoi en qui vous avez confiance : il publiera en votre nom.
                « Ouvrir le site dans Veldra Upload » permet à Veldra Upload de vous connecter
                au site dans sa fenêtre : ne la cochez que pour lui.
            </p>

            <div class="form-actions">
                <button class="button button--primary" type="submit">Créer le jeton</button>
            </div>
        </form>
    <?php endif; ?>
</section>
<?php // Une seule fenêtre pour les deux clés : le mot de passe est demandé au
      // moment du geste, jamais laissé à demeure dans la page. ?>
<dialog class="key-modal" data-key-modal aria-labelledby="key-modal-titre">
    <form class="form" method="post" data-key-form>
        <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">

        <header class="key-modal__head">
            <h2 class="key-modal__title" id="key-modal-titre" data-key-title>Régénérer la clé</h2>
            <button class="nfo-modal__close" type="button" data-key-close aria-label="Fermer">
                <?= $view->include('components.icon', ['name' => 'close', 'class' => 'button__icon']) ?>
            </button>
        </header>

        <p class="settings__note" data-key-detail></p>

        <div class="field">
            <label class="field__label" for="key-modal-password">
                Mot de passe actuel <span class="field__required">*</span>
            </label>
            <input class="field__input" id="key-modal-password" type="password"
                   name="current_password" autocomplete="current-password" required>
            <p class="field__hint">Confirmez que c’est bien vous avant de couper l’ancienne clé.</p>
        </div>

        <div class="form-actions">
            <button class="button button--ghost" type="button" data-key-close>Annuler</button>
            <button class="button button--danger" type="submit">Régénérer</button>
        </div>
    </form>
</dialog>
<?php
echo $view->include('settings.partials.layout', [
    'heading' => 'Accès et API',
    'intro' => 'Vos clés : celle qui identifie vos clients torrent, et celles qui autorisent des applications externes.',
    'section' => $section,
    'body' => ob_get_clean(),
]);

$view->stop();
