<?php

declare(strict_types=1);

$view->extend('layouts.app');
$view->start('content');
?>
<header class="page__header">
    <div>
        <h1 class="page__title">Corriger les titres</h1>
        <p class="page__subtitle">Modifiez le titre affiché dans le catalogue et utilisé par la recherche.</p>
    </div>
    <a class="button button--secondary" href="/administration/torrents">Retour aux torrents</a>
</header>
<section class="card">
    <form class="diagnostic__form" method="get" action="/administration/torrents/titres">
        <label class="field" for="title-search">Rechercher une fiche
            <input id="title-search" class="field__input" type="search" name="q" value="<?= e($search) ?>" maxlength="190">
        </label>
        <button class="button button--secondary" type="submit">Rechercher</button>
    </form>
    <?php if ($items === []) : ?>
        <p>Aucune fiche en ligne trouvée.</p>
    <?php else : ?>
        <form method="post" action="/administration/torrents/titres">
            <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
            <table class="table">
                <thead><tr><th>Sélection</th><th>Titre actuel</th><th>Nouveau titre</th></tr></thead>
                <tbody>
                    <?php foreach ($items as $item) : $id = (int) $item['id']; ?>
                        <tr>
                            <td><label><input type="checkbox" name="selected[]" value="<?= $id ?>"> Corriger</label></td>
                            <td>
                                <a href="/torrents/<?= $id ?>"><?= e($item['title']) ?></a>
                                <?php if ($item['suggestion'] !== $item['title']) : ?>
                                    <p>Format à vérifier</p>
                                <?php endif; ?>
                            </td>
                            <td>
                                <input type="hidden" name="previous[<?= $id ?>]" value="<?= e($item['title']) ?>">
                                <input class="field__input" name="titles[<?= $id ?>]" value="<?= e($item['suggestion']) ?>"
                                       aria-label="Nouveau titre de la fiche <?= $id ?>" maxlength="255">
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <button type="submit" class="button button--primary">Enregistrer les titres sélectionnés</button>
        </form>
    <?php endif; ?>
    <nav aria-label="Pages des titres">
        <?php if ($page > 1) : ?>
            <a href="?<?= e(http_build_query(['q' => $search, 'page' => $page - 1])) ?>">Page précédente</a>
        <?php endif; ?>
        <?php if ($page < $pages) : ?>
            <a href="?<?= e(http_build_query(['q' => $search, 'page' => $page + 1])) ?>">Page suivante</a>
        <?php endif; ?>
    </nav>
</section>
<?php $view->stop(); ?>
