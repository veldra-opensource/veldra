<?php

declare(strict_types=1);

/**
 * Carte d'un torrent dans une liste.
 *
 * Utilisée par le catalogue, les favoris et la fiche d'une team : une seule
 * écriture pour l'affichage d'un torrent, une seule maintenance.
 *
 * La team est mise en avant plutôt que noyée dans les métadonnées : sur un
 * tracker privé, savoir qui publie compte autant que ce qui est publié — c'est
 * la réputation de la team qui fait la confiance dans la release.
 *
 * @var AtlasTorrent\Core\View\View $view
 * @var array<string, mixed> $torrent
 * @var callable(string): bool $can
 * @var string $mode Présentation : cartes, liste ou galerie.
 */

$can ??= static fn (string $permission): bool => false;
$mode ??= 'cartes';

$previewUrl = $torrent['preview_filename'] !== null
    ? '/captures/' . e((string) $torrent['preview_filename'])
    : null;

// La pochette n'est que l'image en hauteur (l'affiche) : une capture du film
// en largeur ne ferait pas une pochette, le cadre vide reste alors affiché.
$posterUrl = ($torrent['poster_filename'] ?? null) !== null
    ? '/captures/' . e((string) $torrent['poster_filename'])
    : null;

// Date de mise à disposition : la validation pour un torrent passé par la
// file, le dépôt sinon.
$disponibleLe = strtotime((string) ($torrent['available_at'] ?? $torrent['created_at'] ?? ''));
$disponibleLe = $disponibleLe === false ? null : $disponibleLe;

$teamName = $torrent['team_name'] !== null ? (string) $torrent['team_name'] : null;

// Un uploader désengagé a laissé sa release au catalogue : son pseudo ne
// s'affiche plus comme responsable.
$uploaderNom = ($torrent['uploader_retired_at'] ?? null) !== null
    ? 'Uploader retiré'
    : (string) $torrent['uploader_name'];
$uploaderLien = ($torrent['uploader_retired_at'] ?? null) !== null ? e($uploaderNom) : member_link($uploaderNom);

// show_uploader = false + team = anonyme : le pseudo ne s'affiche pas.
$showUploader = (int) ($torrent['show_uploader'] ?? 1) === 1;
$afficherUploader = $teamName === null || $showUploader;

// La couleur vient de la base : filtrée en hexadécimal, elle passe par une
// variable CSS et jamais par un attribut style, que la CSP bloquerait.
$teamColor = isset($torrent['team_color'])
    && preg_match('/^#[0-9a-fA-F]{3,8}$/', (string) $torrent['team_color']) === 1
        ? (string) $torrent['team_color']
        : null;
?>
<article class="card card--interactive torrent<?= $teamName !== null ? ' torrent--team' : '' ?><?= $mode === 'cartes' ? ' torrent--poster' : '' ?>" data-torrent-card
         <?php if ($disponibleLe !== null) : ?>data-available-at="<?= e($disponibleLe) ?>"<?php endif; ?>
         <?php if ($previewUrl !== null) : ?>
             data-preview-url="<?= $previewUrl ?>" data-preview-title="<?= e($torrent['title']) ?>"
         <?php endif; ?>>
    <?php
    // Bandeau de provenance en tête de carte : c'est la première chose qu'on
    // lit. L'exclusivité s'y range à côté plutôt qu'au milieu des métadonnées,
    // où elle se noyait entre la catégorie et la taille — les deux disent
    // « d'où vient cette release », elles vont ensemble.
    ?>
    <div class="torrent__banner">
        <?php if ($teamName !== null) : ?>
            <a class="team-tag" href="/teams/<?= e($torrent['team_slug']) ?>"
           <?php if ($teamColor !== null) : ?>data-team-color="<?= e($teamColor) ?>"<?php endif; ?>>
            <?= $view->include('components.icon', ['name' => 'users', 'class' => 'team-tag__icon']) ?>
            <span class="team-tag__name"><?= e($teamName) ?></span>
            <span class="team-tag__suffix">release</span>
        </a>
    <?php else : ?>
        <span class="team-tag team-tag--solo">
            <?= $view->include('components.icon', ['name' => 'user', 'class' => 'team-tag__icon']) ?>
            <span class="team-tag__name"><?= $uploaderLien ?></span>
            <span class="team-tag__suffix">publication individuelle</span>
        </span>
    <?php endif; ?>

        <span class="torrent__new" data-new-badge hidden>Nouveau</span>

        <?php if ((int) ($torrent['is_exclusive'] ?? 0) === 1) : ?>
            <span class="torrent__exclusive">Exclu</span>
        <?php endif; ?>

        <?php
        // Le téléchargement se range en bout de bandeau plutôt qu'à côté du
        // titre : il y occupait la largeur d'une vignette, que le nom de
        // release — souvent long et insécable — récupère entièrement ici.
        ?>
        <?php if ($can('torrent.download')) : ?>
            <a class="torrent__download"
               href="/torrents/<?= e($torrent['id']) ?>/telecharger"
               data-torrent-download
               aria-label="Télécharger le .torrent de <?= e($torrent['title']) ?>">
                <?= $view->include('components.icon', ['name' => 'download']) ?>
                <span class="torrent__thumb-hint">Télécharger le torrent</span>
            </a>
        <?php endif; ?>
    </div>

    <?php if ($mode === 'cartes') : ?>
        <?php // Petite pochette toujours visible : le survol n'existe pas au
              // toucher, et un torrent sans image garde son cadre pour que les
              // cartes restent alignées. Le réglage du membre la masque en CSS. ?>
        <?php if ($posterUrl !== null) : ?>
            <button class="torrent__poster" type="button" data-cover-open
                    data-cover-url="<?= $posterUrl ?>" data-cover-title="<?= e($torrent['title']) ?>"
                    aria-label="Agrandir la pochette de <?= e($torrent['title']) ?>">
                <img class="torrent__poster-image" src="<?= $posterUrl ?>" alt="" loading="lazy" decoding="async">
            </button>
        <?php else : ?>
            <span class="torrent__poster torrent__poster--empty" aria-hidden="true">
                <?= $view->include('components.icon', ['name' => 'image']) ?>
                <span class="torrent__poster-label"><?= e((string) ($torrent['category_parent_name'] ?? $torrent['category_name'])) ?></span>
            </span>
        <?php endif; ?>
    <?php endif; ?>

    <?php if ($mode === 'galerie') : ?>
        <?php // En galerie, l'image porte la carte : elle est donc rendue, et
              // non plus seulement annoncée pour l'aperçu flottant. ?>
        <div class="torrent__cover">
            <?php if ($previewUrl !== null) : ?>
                <img class="torrent__cover-image" src="<?= $previewUrl ?>"
                     alt="" loading="lazy" decoding="async">
            <?php else : ?>
                <span class="torrent__cover-empty">
                    <?= $view->include('components.icon', ['name' => 'image']) ?>
                </span>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <div class="torrent__head">
        <div>
            <h3 class="torrent__name">
                <a href="/torrents/<?= e($torrent['id']) ?>" data-torrent-title>
                    <?= e($torrent['title']) ?>
                </a>
            </h3>

            <p class="torrent__meta">
                <span>
                    <?php if ($torrent['category_parent_name'] !== null) : ?>
                        <?= e($torrent['category_parent_name']) ?> · <?= e($torrent['category_name']) ?>
                    <?php else : ?>
                        <?= e($torrent['category_name']) ?>
                    <?php endif; ?>
                </span>
                <span>·</span>
                <span><?= e(format_bytes((int) $torrent['size_bytes'])) ?></span>
                <span>·</span>
                <span><?= e($torrent['file_count']) ?> fichier<?= (int) $torrent['file_count'] > 1 ? 's' : '' ?></span>
                <?php if ($disponibleLe !== null) : ?>
                    <span>·</span>
                    <span>
                        <time class="torrent__date" datetime="<?= e(date('c', $disponibleLe)) ?>"
                              title="Mis en ligne le <?= e(date('d/m/Y à H\hi', $disponibleLe)) ?>">
                            <?= e(date('d/m/Y H\hi', $disponibleLe)) ?>
                        </time>
                    </span>
                <?php endif; ?>
                <?php if ($teamName !== null && $afficherUploader) : ?>
                    <?php // L'uploader reste lisible : la team publie, mais
                          // quelqu'un en porte la responsabilité. ?>
                    <span>·</span>
                    <span>par <?= $uploaderLien ?></span>
                <?php endif; ?>
            </p>
        </div>
    </div>

    <?php $etiquettes = array_slice((array) ($torrent['attribute_labels'] ?? []), 0, 5); ?>
    <?php if ($etiquettes !== []) : ?>
        <?php // Cinq au plus : au-delà, la carte devient une fiche technique
              // et le titre cesse d'être ce qu'on lit en premier. ?>
        <p class="torrent__tags">
            <?php foreach ($etiquettes as $etiquette) : ?>
                <span class="torrent__tag"><?= e($etiquette) ?></span>
            <?php endforeach; ?>
        </p>
    <?php endif; ?>

    <p class="torrent__peers">
        <span class="torrent__seed">▲ <?= e($torrent['seeders']) ?></span>
        <span class="torrent__leech">▼ <?= e($torrent['leechers']) ?></span>
        <span class="torrent__completed" title="Téléchargements complets">✓ <?= e($torrent['times_completed']) ?></span>

        <?php if ((int) ($torrent['has_nfo'] ?? 0) === 1) : ?>
            <?php // Poussée au bout de la ligne : la fiche technique se consulte
                  // au survol, elle n'est pas un compteur de plus. ?>
            <a class="torrent__nfo" href="/torrents/<?= e($torrent['id']) ?>#nfo"
               data-nfo="<?= e($torrent['id']) ?>" data-nfo-title="<?= e($torrent['title']) ?>"
               title="Voir la fiche technique">NFO</a>
        <?php endif; ?>
    </p>
</article>
