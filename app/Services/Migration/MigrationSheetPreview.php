<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Migration;

use AtlasTorrent\Repositories\Legacy\LegacyTorrentRepository;
use AtlasTorrent\Repositories\Migration\MigrationRegistryRepository;
use AtlasTorrent\Repositories\TorrentAttributeRepository;

/**
 * Aperçu des fiches à compléter d'un membre, telles qu'elles seraient publiées.
 *
 * Les valeurs devinées depuis l'ancien site sont remplacées par celles déjà
 * saisies, et chaque fiche indique ce qui manque encore pour respecter les
 * règles de l'upload. Seules les fiches rattachées au membre sont lues.
 */
final class MigrationSheetPreview
{
    public function __construct(
        private readonly MigrationRegistryRepository $registry,
        private readonly LegacyTorrentRepository $legacy,
        private readonly LegacyTorrentImporter $importer,
        private readonly TorrentAttributeRepository $attributes,
    ) {
    }

    /**
     * @param array<int|string, mixed> $answers Saisies du formulaire, par fiche.
     * @param int|null $limit Nombre maximal de fiches lues : chacune ouvre son
     *                        fichier .torrent, ce qui pèse sur un gros lot.
     * @param int $offset Nombre de fiches passées avant de commencer (pagination).
     * @return array<int, array<string, mixed>>
     */
    public function forUser(int $userId, array $answers = [], ?int $limit = null, int $offset = 0): array
    {
        $entries = array_slice(
            $this->registry->pendingForUser($userId),
            max(0, $offset),
            $limit === null ? null : max(0, $limit),
        );

        return $this->build($entries, $answers);
    }

    /**
     * Seulement les fiches dont le formulaire a envoyé des saisies : à l'envoi,
     * inutile de rouvrir les fichiers de toutes les fiches du membre.
     *
     * @param array<int|string, mixed> $answers Saisies du formulaire, par fiche.
     * @return array<int, array<string, mixed>>
     */
    public function forAnswered(int $userId, array $answers): array
    {
        $entries = array_values(array_filter(
            $this->registry->pendingForUser($userId),
            static fn (array $entry): bool => array_key_exists((int) $entry['id'], $answers),
        ));

        return $this->build($entries, $answers);
    }

    /**
     * @param array<int, array<string, mixed>> $entries Lignes du registre.
     * @param array<int|string, mixed> $answers
     * @return array<int, array<string, mixed>>
     */
    private function build(array $entries, array $answers): array
    {
        $items = [];

        foreach ($entries as $entry) {
            $id = (int) $entry['id'];
            $row = $this->legacy->findTorrent((int) $entry['legacy_torrent_id']);

            if ($row === null) {
                continue;
            }

            $proposal = $this->importer->proposal($row);
            $given = is_array($answers[$id] ?? null) ? $answers[$id] : null;

            if ($given !== null) {
                $proposal = $this->merge($proposal, $given);
            }

            $items[] = [
                'id' => $id,
                'kind' => $entry['kind'],
                'legacy' => $row + ['image_path' => ''],
                'include' => $proposal['file_issue'] === null && $given !== null && !empty($given['include']),
                'proposal' => $proposal,
                'missing' => $this->missing($proposal),
            ];
        }

        return $items;
    }

    /**
     * Valeurs d'attributs d'une proposition, avec leurs libellés, pour un affichage en lecture seule.
     *
     * @param array<string, mixed> $proposal
     * @return array<int, array{group: string, values: array<int, array{name: string}>}>
     */
    public function describeAttributes(array $proposal): array
    {
        return $this->attributes->describe(array_map('intval', (array) ($proposal['attributes'] ?? [])));
    }

    /** Nombre de fiches rattachées au membre, sans lire aucun fichier. */
    public function countPending(int $userId): int
    {
        return count($this->registry->pendingForUser($userId));
    }

    /**
     * Ce qui manque à une fiche pour passer les règles de l'upload.
     *
     * @param array<string, mixed> $proposal
     * @return array<int, string>
     */
    public function missing(array $proposal): array
    {
        if (!empty($proposal['file_issue'])) {
            return [(string) $proposal['file_issue']];
        }

        if (!empty($proposal['already_exists'])) {
            return [];
        }

        $missing = [];

        if (trim((string) $proposal['title']) === '') {
            $missing[] = 'Titre';
        }

        if (mb_strlen(trim((string) $proposal['description'])) < 20) {
            $missing[] = 'Description (20 caractères au moins)';
        }

        $categoryId = (int) ($proposal['category_id'] ?? 0);

        if ($categoryId <= 0) {
            $missing[] = 'Catégorie';

            return $missing;
        }

        $resolved = $this->attributes->resolveForCategory($categoryId, array_map('intval', (array) $proposal['attributes']));
        $covered = array_flip(array_map(static fn (array $value): int => (int) $value['group_id'], $resolved));

        foreach ($this->attributes->requiredGroups($categoryId) as $group) {
            if (!isset($covered[(int) $group['id']])) {
                $missing[] = (string) $group['name'];
            }
        }

        return $missing;
    }

    /**
     * @param array<string, mixed> $proposal
     * @param array<string, mixed> $given
     * @return array<string, mixed>
     */
    private function merge(array $proposal, array $given): array
    {
        if (isset($given['category_id'])) {
            $proposal['category_id'] = (int) $given['category_id'] > 0 ? (int) $given['category_id'] : null;
        }

        foreach (['title', 'description'] as $field) {
            if (isset($given[$field]) && is_string($given[$field])) {
                $proposal[$field] = trim($given[$field]);
            }
        }

        if (isset($given['attributes']) && is_array($given['attributes'])) {
            $ids = [];
            array_walk_recursive($given['attributes'], static function (mixed $value) use (&$ids): void {
                if (is_numeric($value) && (int) $value > 0) {
                    $ids[] = (int) $value;
                }
            });
            $proposal['attributes'] = array_values(array_unique($ids));
        } elseif (isset($given['category_id'])) {
            $proposal['attributes'] = [];
        }

        return $proposal;
    }
}
