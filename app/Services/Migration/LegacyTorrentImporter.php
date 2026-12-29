<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Migration;

use AtlasTorrent\Core\Exceptions\DuplicateTorrentException;
use AtlasTorrent\Core\Exceptions\UploadException;
use AtlasTorrent\Repositories\MigratedTorrentRepository;
use AtlasTorrent\Repositories\TorrentPublishRepository;
use AtlasTorrent\Services\Torrent\TorrentActionService;
use AtlasTorrent\Services\Torrent\TorrentFileReader;
use AtlasTorrent\Services\Torrent\TorrentPublishService;
use Throwable;

/**
 * Reprend un torrent de l'ancien site dans le catalogue Veldra.
 *
 * Le torrent passe par le même chemin qu'un upload (TorrentPublishService) :
 * mêmes contrôles de catégorie et d'attributs obligatoires, même NFO, même
 * validation par le staff quand le membre ne publie pas directement, puis
 * enregistrement au tracker. Titre, description, NFO et image viennent de
 * l'ancien site ; les attributs sont devinés depuis le contenu du .torrent.
 *
 * Quand un champ obligatoire ne peut pas être deviné, rien n'est publié : le
 * torrent est rendu « à compléter » avec la raison, et le membre remplit ce
 * qui manque (complete()).
 */
final class LegacyTorrentImporter
{
    public const CREATED = 'migrated';
    public const LINKED = 'linked';
    public const INCOMPLETE = 'incomplete';
    public const SKIPPED = 'skipped';

    /** Raison donnée quand l'ancien site ne comptait aucun seeder : la fiche n'est pas reprise. */
    public const NO_SEED = 'Aucun seeder sur l’ancien site : fiche non reprise.';

    public function __construct(
        private readonly TorrentFileReader $reader,
        private readonly TorrentPublishService $publisher,
        private readonly TorrentPublishRepository $publications,
        private readonly MigratedTorrentRepository $catalog,
        private readonly LegacyTorrentFiles $files,
        private readonly TorrentActionService $actions,
    ) {
    }

    /**
     * @param array<string, mixed> $legacy Ligne `torrents` de l'ancien site.
     * @param array<string, mixed>|null $answers Champs remplis par le membre (catégorie, attributs, description).
     * @return array{status: string, torrent_id: int|null, pending: bool, detail: string|null}
     */
    public function import(array $legacy, int $uploaderId, bool $showUploader = true, ?array $answers = null, bool $deferred = false): array
    {
        $label = (string) ($legacy['name'] ?? ('#' . ($legacy['id'] ?? '?')));

        try {
            $contents = $this->files->read($legacy, $label);
            $meta = $this->reader->read($contents, legacyImport: true);
        } catch (UploadException $erreur) {
            return $this->result(self::SKIPPED, null, false, $erreur->getMessage());
        }

        $expectedHash = trim((string) ($legacy['info_hash'] ?? ''));
        if ($expectedHash !== '' && strcasecmp($expectedHash, $meta['info_hash']) !== 0) {
            return $this->result(self::SKIPPED, null, false, 'Le fichier torrent ne correspond pas à la fiche de l’ancien site.');
        }

        $existing = $this->publications->findDuplicate($meta['info_hash']);

        if ($existing !== null) {
            return $this->result(self::LINKED, (int) $existing['id'], false, null);
        }

        // Un torrent que personne ne seedait ne revient pas sur Veldra : le
        // compte est migré, sans cette fiche. Une fiche déjà présente reste
        // rattachée (cas ci-dessus).
        if (!self::hasSeeders($legacy)) {
            return $this->result(self::SKIPPED, null, false, self::NO_SEED);
        }

        $data = $answers !== null
            ? $this->fromAnswers($legacy, $answers)
            : $this->guess($legacy, $meta);

        if ($data['category_id'] === null) {
            return $this->result(self::INCOMPLETE, null, false, 'Choisissez une catégorie.');
        }

        // Mêmes exigences que le formulaire d'upload.
        if (mb_strlen($data['description']) < 20) {
            return $this->result(self::INCOMPLETE, null, false, 'La description doit faire au moins 20 caractères.');
        }

        try {
            $published = $this->publisher->publish($uploaderId, $contents, [
                'category_id' => $data['category_id'],
                'deferred_migration' => $deferred,
                'team_id' => $showUploader && !empty($answers['team_id']) ? (int) $answers['team_id'] : null,
                'show_uploader' => $showUploader,
                'title' => $data['title'],
                'description' => $data['description'],
                'nfo' => $data['nfo'],
                'attributes' => $data['attributes'],
            ], legacyImport: true);
        } catch (DuplicateTorrentException $doublon) {
            return $this->result(self::LINKED, $doublon->torrentId(), false, null);
        } catch (UploadException $refus) {
            // Un champ obligatoire manque : le membre le complétera.
            return $this->result(self::INCOMPLETE, null, false, $refus->getMessage());
        }

        $torrentId = (int) $published['id'];
        $this->files->attachPoster($torrentId, $legacy);

        // Le torrent garde sa date de l'ancien site : il ne passe pas pour une
        // nouveauté, et son historique reste juste.
        $this->catalog->backdate($torrentId, (string) ($legacy['uploaded_at'] ?? ''));

        try {
            $published['pending']
                ? $this->actions->registerPendingWithTracker($torrentId)
                : $this->actions->registerWithTracker($torrentId);
        } catch (Throwable) {
            // Le site retente seul l'enregistrement au tracker (tâche
            // tracker-reconcile) : la publication reste valable.
        }

        return $this->result(self::CREATED, $torrentId, (bool) $published['pending'], null);
    }

    /**
     * Ce que le formulaire de complétion doit proposer pour ce torrent :
     * valeurs devinées, à corriger par le membre.
     *
     * @param array<string, mixed> $legacy
     * @return array{category_id: int|null, title: string, description: string, attributes: array<int, int>}
     */
    public function proposal(array $legacy): array
    {
        try {
            $meta = $this->reader->read($this->files->read($legacy, (string) ($legacy['name'] ?? '')), legacyImport: true);
        } catch (UploadException $error) {
            $fileIssue = $error->getMessage();
            $meta = ['name' => (string) ($legacy['name'] ?? ''), 'files' => []];
        }

        $expectedHash = trim((string) ($legacy['info_hash'] ?? ''));
        if (isset($meta['info_hash']) && $expectedHash !== '' && strcasecmp($expectedHash, $meta['info_hash']) !== 0) {
            $fileIssue = 'Le fichier torrent ne correspond pas à la fiche de l’ancien site.';
        }
        $exists = !isset($fileIssue) && $this->publications->findDuplicate($meta['info_hash']) !== null;
        if (!isset($fileIssue) && !$exists && !self::hasSeeders($legacy)) {
            $fileIssue = self::NO_SEED;
        }
        $data = $this->guess($legacy, $meta);

        return [
            'file_issue' => $fileIssue ?? null,
            'already_exists' => $exists,
            'category_id' => $data['category_id'],
            'title' => $data['title'],
            'description' => $data['description'],
            'attributes' => $data['attributes'],
            'notes' => $data['notes'] ?? [],
        ];
    }

    /**
     * @param array<string, mixed> $legacy
     * @param array<string, mixed> $meta
     * @return array{category_id: int|null, title: string, description: string, nfo: string, attributes: array<int, int>, notes: array<int, string>}
     */
    private function guess(array $legacy, array $meta): array
    {
        $slug = LegacyCatalogMap::categorySlug((int) ($legacy['category'] ?? 0), (int) ($legacy['sub_category'] ?? 0));
        $categoryId = $this->catalog->categoryIdBySlug($slug);
        $title = LegacyTorrentText::title((string) ($legacy['name'] ?? ''), (string) ($meta['name'] ?? ''));
        $description = LegacyTorrentText::description((string) ($legacy['description'] ?? ''));
        $grouped = $categoryId === null ? [] : LegacyReleaseAttributes::attributesFor($slug, $meta, $legacy);
        $notes = $categoryId === null ? [] : LegacyReleaseAttributes::notesFor($slug, $meta, $legacy);

        $measured = MediaInfoReader::resolutionSlug((string) ($legacy['nfo'] ?? ''));
        $mismatch = $categoryId === null ? null : LegacyReleaseAttributes::resolutionNote($grouped, $measured);
        if ($mismatch !== null) {
            $notes[] = $mismatch;
        }

        $conventional = $categoryId === null ? null : LegacyConventionTitle::build($title, $slug, $grouped, $measured);
        if ($conventional !== null) {
            $notes[] = sprintf('Titre mis à la convention du site d\'après la fiche (ancien titre : « %s ») : vérifiez-le.', $title);
            $title = $conventional;
        }

        return [
            'category_id' => $categoryId,
            'title' => $title,
            'description' => $description,
            'nfo' => trim((string) ($legacy['nfo'] ?? '')),
            'attributes' => $categoryId === null ? [] : $this->catalog->valueIdsBySlugs($categoryId, $grouped),
            'notes' => $notes,
        ];
    }

    /**
     * @param array<string, mixed> $legacy
     * @param array<string, mixed> $answers
     * @return array{category_id: int|null, title: string, description: string, nfo: string, attributes: array<int, int>}
     */
    private function fromAnswers(array $legacy, array $answers): array
    {
        $ids = [];
        $given = (array) ($answers['attributes'] ?? []);
        array_walk_recursive($given, static function (mixed $value) use (&$ids): void {
            if (is_numeric($value) && (int) $value > 0) {
                $ids[] = (int) $value;
            }
        });

        $categoryId = (int) ($answers['category_id'] ?? 0);

        return [
            'category_id' => $categoryId > 0 ? $categoryId : null,
            'title' => trim((string) ($answers['title'] ?? '')) ?: (string) ($legacy['name'] ?? ''),
            'description' => trim((string) ($answers['description'] ?? '')),
            'nfo' => trim((string) ($legacy['nfo'] ?? '')),
            'attributes' => array_values(array_unique($ids)),
        ];
    }


    /** Vrai quand l'ancien site comptait au moins un seeder (valeur de la dernière synchronisation). */
    private static function hasSeeders(array $legacy): bool
    {
        return (int) ($legacy['seeders'] ?? 0) > 0;
    }

    /** @return array{status: string, torrent_id: int|null, pending: bool, detail: string|null} */
    private function result(string $status, ?int $torrentId, bool $pending, ?string $detail): array
    {
        return ['status' => $status, 'torrent_id' => $torrentId, 'pending' => $pending, 'detail' => $detail];
    }
}
