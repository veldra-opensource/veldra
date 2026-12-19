<?php

declare(strict_types=1);

/**
 * Sélecteur des catégories affichées sur l'accueil.
 *
 * Une case cochée = catégorie visible. Rien n'est enregistré tant qu'on n'a pas
 * validé : plusieurs cases se décochent d'affilée, un rechargement à chaque clic
 * serait pénible. Le choix ne touche que les vitrines de l'accueil.
 *
 * @var AtlasTorrent\Core\View\View $view
 * @var array<int, array{id: int, name: string}> $categories
 * @var list<int> $hiddenCategoryIds
 */

$masquees = count(array_filter(
    $categories,
    static fn (array $categorie): bool => in_array($categorie['id'], $hiddenCategoryIds, true),
));
?>
<details class="home-categories" data-home-categories>
    <summary class="home-categories__toggle button button--ghost button--small">
        Catégories<?= $masquees > 0 ? ' (' . e((string) $masquees) . ' masquée' . ($masquees > 1 ? 's' : '') . ')' : '' ?>
    </summary>

    <div class="home-categories__panel">
        <p class="home-categories__hint">Cochez ce que vous voulez voir sur l'accueil. Le catalogue complet reste inchangé.</p>

        <?php foreach ($categories as $categorie) : ?>
            <label class="home-categories__option">
                <input type="checkbox" value="<?= e((string) $categorie['id']) ?>"
                       <?= in_array($categorie['id'], $hiddenCategoryIds, true) ? '' : 'checked' ?>>
                <span><?= e($categorie['name']) ?></span>
            </label>
        <?php endforeach; ?>

        <button class="button button--primary button--small home-categories__apply" type="button" data-home-categories-apply>
            Appliquer
        </button>
    </div>
</details>
