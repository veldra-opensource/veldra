<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Torrent;

use AtlasTorrent\Core\Exceptions\ForbiddenException;
use AtlasTorrent\Core\Exceptions\UploadException;
use AtlasTorrent\Repositories\TeamRepository;
use AtlasTorrent\Repositories\TorrentAttributeRepository;
use AtlasTorrent\Repositories\TorrentCategoryRepository;
use AtlasTorrent\Repositories\UserRepository;
use AtlasTorrent\Services\PermissionService;

/**
 * Revérifie côté serveur ce qu'un formulaire de publication soumet :
 * catégorie, team, attributs, titre, et produit la fiche NFO.
 *
 * Le formulaire n'est jamais cru sur parole : ce qu'il a masqué ou filtré peut
 * être forgé, chaque règle est donc rejouée ici.
 */
final class TorrentSubmissionValidator
{
    public function __construct(
        private readonly TorrentCategoryRepository $categories,
        private readonly TorrentAttributeRepository $attributes,
        private readonly TeamRepository $teams,
        private readonly UserRepository $users,
        private readonly NfoReader $nfoReader,
        private readonly NfoGenerator $nfoGenerator,
        private readonly PermissionService $permissions,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public function title(array $data, string $fallback): string
    {
        $titre = trim((string) ($data['title'] ?? ''));

        // Le nom porté par le .torrent sert de repli : un titre vide laisserait
        // une ligne du catalogue sans intitulé.
        $titre = $titre !== '' ? $titre : $fallback;

        // Majuscules et extension se corrigent seules : rien à reprocher au membre.
        $titre = TitleConventionChecker::cosmeticFix($titre) ?? $titre;

        return mb_substr($titre, 0, 255);
    }

    /**
     * @throws UploadException
     */
    public function assertCategory(int $userId, int $categoryId): int
    {
        $category = $this->categories->findActiveById($categoryId);

        if ($category === null) {
            throw new UploadException('Cette catégorie n’existe pas.');
        }

        // La page masque déjà les catégories réservées ; cette vérification
        // couvre la soumission directe, formulaire forgé comme appel d'API.
        $required = $this->categories->uploadPermissionOf($categoryId);

        if ($required !== null && !$this->permissions->has($userId, $required)) {
            throw new ForbiddenException('Vous ne pouvez pas publier dans cette catégorie.');
        }

        return $categoryId;
    }

    /**
     * Fiche technique : celle de l'uploader, ou une reconstitution.
     *
     * Un NFO déposé fait toujours foi — il vient du groupe de release et dit
     * des choses que le site ignore. À défaut, la fiche est reconstituée : une
     * release sans aucune fiche oblige chaque téléchargeur à deviner ce qu'il
     * télécharge, alors que le site connaît déjà l'essentiel.
     *
     * @param array<int, int> $valueIds
     * @param array<string, mixed> $metadata
     * @param array<string, mixed> $data
     * @return array{0: string, 1: string}
     * @throws UploadException
     */
    public function buildNfo(
        int $categoryId,
        array $valueIds,
        array $metadata,
        array $data,
        int $userId,
    ): array {
        $depose = trim((string) ($data['nfo'] ?? ''));

        if ($depose !== '') {
            return [$this->nfoReader->read($depose), 'uploaded'];
        }

        $category = $this->categories->findActiveById($categoryId);
        $teamId = $data['team_id'] === null ? null : (int) $data['team_id'];

        return [
            $this->nfoGenerator->generate($metadata, [
                'title' => $this->title($data, $metadata['name']),
                'category' => $category['name'] ?? null,
                'uploader' => $this->users->findById($userId)?->username,
                'team' => $teamId !== null ? ($this->teams->find($teamId)['name'] ?? null) : null,
                'exclusive' => !empty($data['is_exclusive']),
                'attributes' => $this->attributes->describe($valueIds),
                'description' => (string) $data['description'],
            ]),
            'generated',
        ];
    }

    /**
     * Retient les attributs réellement valides pour cette catégorie.
     *
     * Trois règles, toutes vérifiées ici et non dans la page : une valeur doit
     * appartenir à un groupe de la catégorie choisie, un groupe à choix unique
     * ne peut en porter qu'une, et un groupe obligatoire doit être renseigné.
     *
     * @param array<int|string, mixed> $submitted Identifiants bruts du formulaire.
     * @return array<int, int>
     * @throws UploadException
     */
    public function assertAttributes(int $categoryId, array $submitted): array
    {
        $ids = [];

        // Le formulaire envoie « attributs[groupe][] » : la forme est aplatie,
        // car c'est la base qui dit à quel groupe appartient une valeur.
        array_walk_recursive($submitted, static function (mixed $valeur) use (&$ids): void {
            if (is_numeric($valeur) && (int) $valeur > 0) {
                $ids[] = (int) $valeur;
            }
        });

        $resolus = $this->attributes->resolveForCategory($categoryId, array_unique($ids));
        $parGroupe = [];

        foreach ($resolus as $valeur) {
            $parGroupe[$valeur['group_id']][] = $valeur;
        }

        foreach ($parGroupe as $valeurs) {
            if (!$valeurs[0]['multiple'] && count($valeurs) > 1) {
                throw new UploadException('Un seul choix est possible pour « ' . $valeurs[0]['group_slug'] . ' ».');
            }
        }

        foreach ($this->attributes->requiredGroups($categoryId) as $groupe) {
            if (!isset($parGroupe[(int) $groupe['id']])) {
                throw new UploadException('Renseignez « ' . $groupe['name'] . ' ».');
            }
        }

        return array_map(static fn (array $valeur): int => $valeur['id'], $resolus);
    }

    /**
     * @throws UploadException
     */
    public function assertTeam(int $userId, ?int $teamId): ?int
    {
        if ($teamId === null) {
            return null;
        }

        if (!$this->teams->isMember($teamId, $userId)) {
            throw new ForbiddenException('Vous ne faites pas partie de cette team.');
        }

        return $teamId;
    }
}
