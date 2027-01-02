<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Torrent;
use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Services\Community\ContentRequestService;
use AtlasTorrent\Core\Exceptions\DuplicateTorrentException;
use AtlasTorrent\Core\Exceptions\VersionSlotTakenException;
use AtlasTorrent\Core\Exceptions\ForbiddenException;
use AtlasTorrent\Core\Exceptions\NotFoundException;
use AtlasTorrent\Core\Exceptions\UploadException;
use AtlasTorrent\Core\Text\Markdown;
use AtlasTorrent\Repositories\ModuleBanRepository;
use AtlasTorrent\Repositories\SettingRepository;
use AtlasTorrent\Repositories\TeamRepository;
use AtlasTorrent\Repositories\TorrentAttributeRepository;
use AtlasTorrent\Repositories\TorrentCategoryRepository;
use AtlasTorrent\Repositories\TorrentPublishRepository;
use AtlasTorrent\Services\PermissionService;
use AtlasTorrent\Services\Torrent\Suggestion\SuggestionFactory;
use AtlasTorrent\Services\Staff\ModerationLogService;


/**
 * Publication d'un torrent par un membre.
 *
 * Toute publication part **en attente**. Elle n'est mise en ligne d'emblée que
 * si son auteur détient `torrent.publish_direct` — un droit qui se gagne en
 * montant en rôle. Ouvrir la publication à tous les membres sans ce filtre
 * reviendrait à faire du catalogue une boîte de dépôt : la file de validation
 * est ce qui permet d'ouvrir le droit largement sans ouvrir le catalogue.
 *
 * Le service ne fait pas confiance au formulaire : catégorie, team et
 * exclusivité sont revérifiées ici, quel que soit ce que la page a affiché.
 */
final class TorrentPublishService
{
    public function __construct(
        private readonly Connection $connection,
        private readonly TorrentPublishRepository $publications,
        private readonly TorrentCategoryRepository $categories,
        private readonly TorrentAttributeRepository $attributes,
        private readonly TeamRepository $teams,
        private readonly TorrentFileReader $reader,
        private readonly NfoReader $nfoReader,
        private readonly TorrentSubmissionValidator $validator,
        private readonly TorrentValidationService $validation,
        private readonly PermissionService $permissions,
        private readonly SettingRepository $settings,
        private readonly Markdown $markdown,
        private readonly ModerationLogService $log,
        // Optionnel et dernier : les jeux de tests construisent ce service par
        // arguments positionnels, le stockage du dictionnaire est arrivé après.
        private readonly ?TorrentMetainfoStore $metainfoStore = null,
        private readonly ?ContentRequestService $contentRequests = null,
        private readonly ?ModuleBanRepository $bans = null,
        private readonly ?ExistingVersionsService $versions = null,
    ) {
    }

    /**
     * Le staff a-t-il suspendu les envois de ce membre ?
     *
     * La suspension ne coupe que les nouveaux envois : le membre garde la main
     * sur ses torrents existants, c'est ainsi qu'il corrige ce qu'on lui reproche.
     */
    public function uploadsSuspended(int $userId): bool
    {
        return $this->bans?->banned($userId, ModuleBanRepository::MODULE_UPLOADS) ?? false;
    }

    /**
     * Ce que le formulaire a le droit de proposer à ce membre.
     *
     * @return array{
     *     categories: array<int, array<string, mixed>>,
     *     teams: array<int, array<string, mixed>>,
     *     canPublishDirectly: bool,
     *     canFreeleech: bool,
     *     attributes: array<int, array<int, array<string, mixed>>>,
     *     openRequests: array<int, array<string, mixed>>
     * }
     */
    public function formOptions(int $userId): array
    {
        return [
            'categories' => $this->categories->listUploadable(
                fn (string $permission): bool => $this->permissions->has($userId, $permission),
            ),
            'teams' => $this->teams->forMember($userId),
            'canPublishDirectly' => $this->publishesDirectly($userId),
            'canFreeleech' => $this->permissions->has($userId, 'torrent.freeleech'),

            // Tous les groupes d'un coup : le formulaire n'affiche que ceux de
            // la catégorie choisie, mais les recharger à chaque changement de
            // menu ferait attendre pour une donnée qui tient en mémoire.
            'attributes' => $this->attributes->groupsByCategory(),

            // Demandes ouvertes : l'envoi peut y répondre, la demande se
            // remplit quand le torrent passe en ligne.
            'openRequests' => $this->contentRequests?->openChoices() ?? [],
        ];
    }

    /**
     * Enregistre une publication.
     *
     * @param array<string, mixed> $data Champs déjà validés en forme par le contrôleur.
     * @return array{id: int, pending: bool}
     * @throws UploadException|ForbiddenException
     */
    public function publish(
        int $userId,
        string $torrentFile,
        array $data,
        bool $forcePending = false,
        bool $legacyImport = false,
    ): array {
        // Garde commune au site et à l'API ; l'import de l'ancien tracker n'est pas un envoi de membre.
        if (!$legacyImport && $this->uploadsSuspended($userId)) {
            throw new ForbiddenException('Vos envois de torrents sont suspendus par le staff. Vous pouvez toujours modifier vos torrents existants ; écrivez au staff pour en discuter.');
        }

        $metadata = $this->reader->read($torrentFile, legacyImport: $legacyImport);

        $duplicate = $this->publications->findDuplicate($metadata['info_hash']);

        if ($duplicate !== null) {
            throw new DuplicateTorrentException(
                $duplicate['id'],
                $duplicate['title'],
                $duplicate['status'],
                uploaderId: $duplicate['uploader_id'],
                infoHash: (string) $metadata['info_hash'],
            );
        }

        $categoryId = $this->validator->assertCategory($userId, (int) $data['category_id']);
        $teamId = $this->validator->assertTeam($userId, $data['team_id'] === null ? null : (int) $data['team_id']);

        $requestId = $this->assertRequest($data['request_id'] ?? null);
        $direct = !$forcePending && $this->publishesDirectly($userId, $teamId);
        $publishAfterSeed = $forcePending && $this->permissions->has($userId, 'torrent.publish_direct');
        $description = trim((string) $data['description']);
        $valueIds = $this->validator->assertAttributes($categoryId, $data['attributes'] ?? []);

        if (!$legacyImport) {
            $this->assertSlotFree($data, $this->validator->title($data, $metadata['name']), $valueIds);
        }

        [$nfo, $nfoSource] = $this->validator->buildNfo($categoryId, $valueIds, $metadata, $data, $userId);

        $freeleech = $this->permissions->has($userId, 'torrent.freeleech')
            && !empty($data['is_freeleech']);

        $id = $this->connection->transaction(function () use (
            $requestId,
            $categoryId,
            $userId,
            $teamId,
            $data,
            $metadata,
            $description,
            $direct,
            $publishAfterSeed,
            $legacyImport,
            $valueIds,
            $nfo,
            $nfoSource,
            $freeleech,
        ): int {
            $torrentId = $this->publications->create([
                'category_id' => $categoryId,
                'uploader_id' => $userId,
                'team_id' => $teamId,
                'show_uploader' => (bool) ($data['show_uploader'] ?? true),
                'title' => $this->validator->title($data, $metadata['name']),
                'info_hash' => $metadata['info_hash'],
                'tmdb_id' => $data['tmdb_id'] ?? null,
                'tmdb_type' => $this->tmdbType($data),
                'imdb_id' => $data['imdb_id'] ?? null,
                'tvdb_id' => $data['tvdb_id'] ?? null,
                'musicbrainz_id' => $this->musicbrainzId($data),
                'description' => $description,
                'description_rendered' => $this->markdown->render($description),
                'nfo' => $nfo,
                'nfo_source' => $nfoSource,
                'size_bytes' => $metadata['size'],
                'file_count' => count($metadata['files']),
                'is_freeleech' => $freeleech,
                'freeleech_until' => $this->freeleechDeadline($freeleech),
                'is_exclusive' => !empty($data['is_exclusive']),
                'is_public' => $metadata['is_public'],
                'announce_urls' => $metadata['announce_urls'],
                'status' => $direct ? 'active' : 'pending',
                'publish_after_seed' => $publishAfterSeed,
                'request_id' => $requestId,
                'deferred_migration' => $legacyImport && !empty($data['deferred_migration']),
                'files' => $metadata['files'],
            ]);

            $this->attributes->attach($torrentId, $valueIds);

            // Le dictionnaire d'origine est rangé avec la publication : sans
            // lui, le fichier rendu au téléchargement ne serait qu'une
            // enveloppe vraisemblable, sans empreintes de pièces réelles.
            // Un échec (droits du dossier…) annule la publication : mieux vaut
            // un envoi refusé qu'un torrent que personne ne pourra partager.
            if ($this->metainfoStore !== null
                && !$this->metainfoStore->put($metadata['info_hash'], (string) ($metadata['info_raw'] ?? ''))) {
                throw new UploadException('Le fichier .torrent n\'a pas pu être enregistré. Réessayez plus tard.');
            }

            return $torrentId;
        });

        if ($direct) {
            $this->contentRequests?->fulfillFromTorrent($id, $userId);
        }

        if (!$direct && !$publishAfterSeed) {
            $this->validation->notifySubmission($userId, $id);
        }

        if (!$direct) {
            $this->validation->notifyPossibleDuplicate($userId, $id);
        }

        return ['id' => $id, 'pending' => !$direct];
    }

    /**
     * Une œuvre, une résolution, une source, une langue : une seule version.
     *
     * Sans fiche TMDB, la place n'est pas définie et rien n'est refusé. La
     * reprise de l'ancien site passe à côté : elle n'est pas un envoi de membre.
     *
     * @param array<string, mixed> $data
     * @param array<int, int> $valueIds
     * @throws VersionSlotTakenException
     */
    private function assertSlotFree(array $data, string $title, array $valueIds): void
    {
        $tmdbId = (int) ($data['tmdb_id'] ?? 0);

        if ($this->versions === null || $tmdbId <= 0) {
            return;
        }

        $occupant = $this->versions->occupant($tmdbId, $this->tmdbType($data), $title, $valueIds);

        if ($occupant === null) {
            return;
        }

        throw new VersionSlotTakenException(
            (int) $occupant['id'],
            (string) $occupant['title'],
            (string) $occupant['status'],
            'Cette version existe déjà sur Veldra : « ' . $occupant['title'] . ' » (fiche n° ' . $occupant['id']
            . '). Une place, c\'est une œuvre avec une résolution, une source et une langue : '
            . 'changez l\'une des trois si votre version est vraiment différente.',
        );
    }

    /**
     * La demande visée doit exister et être ouverte : mieux vaut le dire à
     * l'envoi que laisser un lien qui ne fermera jamais rien.
     *
     * @throws UploadException
     */
    private function assertRequest(mixed $value): ?int
    {
        if ($value === null || $value === '' || (int) $value === 0) {
            return null;
        }

        if ($this->contentRequests === null || !$this->contentRequests->isOpen((int) $value)) {
            throw new UploadException('La demande choisie n\'est plus ouverte. Choisissez-en une autre ou laissez le champ vide.');
        }

        return (int) $value;
    }

    /**
     * Cette publication part-elle en ligne sans relecture ?
     *
     * Deux conditions, dans cet ordre : la validation doit être activée sur le
     * site (`torrent.require_validation`), et l'auteur ne doit pas détenir
     * `torrent.publish_direct`. Couper le réglage ouvre donc la publication à
     * tous — c'est ce que promettait son libellé, et ce qu'il ne faisait pas.
     */
    private function publishesDirectly(int $userId, ?int $teamId = null): bool
    {
        if (!$this->settings->boolean('torrent.require_validation', true)) {
            return true;
        }

        if ($this->permissions->has($userId, 'torrent.publish_direct')) {
            return true;
        }

        return $teamId !== null && $this->teams->publishesDirectly($teamId);
    }

    /**
     * Identifiants des attributs déjà portés par une publication.
     *
     * @return array<int, int>
     */
    public function selectedAttributes(int $torrentId): array
    {
        return $this->attributes->idsForTorrent($torrentId);
    }

    /**
     * Ce qu'un membre a le droit de modifier sur une publication.
     *
     * @return array<string, mixed>|null Null s'il n'y a pas droit.
     */
    public function editable(int $torrentId, int $userId): ?array
    {
        $torrent = $this->publications->find($torrentId);

        if ($torrent === null) {
            return null;
        }

        if (!$this->canEdit($torrent, $userId)) {
            return null;
        }

        return $torrent;
    }

    /**
     * Modifie une publication existante.
     *
     * Le fichier .torrent n'est jamais remplacé : son hash identifie la release
     * auprès de tous les clients qui la partagent déjà. Changer le contenu
     * demande une nouvelle publication, pas une correction de celle-ci.
     *
     * Une modification par **l'auteur** d'une publication en ligne la fait
     * repasser en attente (`pending`) : ce qui a été validé une fois peut être
     * détourné ensuite (titre, catégorie, description), la modération doit
     * revoir ce qui change. Une modification par le staff (`torrent.edit_any`)
     * n'a pas à se valider elle-même.
     *
     * @param array<string, mixed> $data
     * @return array{pending: bool, status: string} `pending` vaut true si la
     *                              modification a fait repasser la publication
     *                              en validation ; `status` est son statut
     *                              après modification (un dépôt déjà en attente
     *                              y reste, sans que `pending` ne le dise).
     * @throws ForbiddenException|UploadException
     */
    public function update(int $torrentId, int $userId, array $data): array
    {
        $torrent = $this->publications->find($torrentId)
            ?? throw new NotFoundException();

        if (!$this->canEdit($torrent, $userId)) {
            throw new ForbiddenException('Vous ne pouvez pas modifier cette publication.');
        }

        $categoryId = $this->validator->assertCategory($userId, (int) $data['category_id']);
        $teamId = $this->validator->assertTeam($userId, $data['team_id'] === null ? null : (int) $data['team_id']);
        $valueIds = $this->validator->assertAttributes($categoryId, $data['attributes'] ?? []);
        $description = trim((string) $data['description']);

        $freeleech = $this->permissions->has($userId, 'torrent.freeleech')
            && !empty($data['is_freeleech']);

        // La modération revalide la modification d'un auteur sur une
        // publication en ligne, et la correction d'une publication refusée la
        // renvoie en validation ; une publication encore en attente y reste.
        $estAuteur = (int) $torrent['uploader_id'] === $userId;
        $revalidation = $estAuteur
            && !$this->permissions->has($userId, 'torrent.edit_any')
            && in_array((string) $torrent['status'], ['active', 'removed'], true);

        // L'auteur répond à une demande de correction du staff : celui-ci en est prévenu.
        $correctionAttendue = $estAuteur && ($torrent['correction_requested_at'] ?? null) !== null;

        // Un nouveau .nfo remplace la fiche ; sans fichier, elle reste en l'état.
        $nfo = trim((string) ($data['nfo'] ?? '')) === '' ? '' : $this->nfoReader->read((string) $data['nfo']);

        $this->connection->transaction(function () use (
            $torrentId,
            $categoryId,
            $teamId,
            $data,
            $description,
            $valueIds,
            $freeleech,
            $revalidation,
            $nfo,
            $estAuteur,
        ): void {
            // L'auteur a repris sa publication : la correction demandée est
            // faite (ou tentée), elle rejoint la file normale du staff.
            if ($estAuteur) {
                $this->publications->clearCorrectionRequest($torrentId);
            }

            $this->publications->updateDetails($torrentId, [
                'category_id' => $categoryId,
                'team_id' => $teamId,
                'show_uploader' => (bool) ($data['show_uploader'] ?? true),
                'title' => $this->validator->title($data, (string) $data['title']),
                'description' => $description,
                'description_rendered' => $this->markdown->render($description),
                'is_exclusive' => !empty($data['is_exclusive']),
                'is_freeleech' => $freeleech,
                'freeleech_until' => $this->freeleechDeadline($freeleech),
            ]);

            if ($revalidation) {
                $this->publications->setStatus($torrentId, 'pending');
            }

            $this->attributes->attach($torrentId, $valueIds);

            if ($nfo !== '') {
                $this->publications->updateNfo($torrentId, $nfo, 'uploaded');
            }

            if (array_key_exists('tmdb_id', $data)) {
                $this->publications->updateExternalIds(
                    $torrentId,
                    $data['tmdb_id'] === null ? null : (int) $data['tmdb_id'],
                    $data['imdb_id'] ?? null,
                    $data['tvdb_id'] === null ? null : (int) $data['tvdb_id'],
                    $this->tmdbType($data),
                );
            }

            if (array_key_exists('musicbrainz_id', $data)) {
                $this->publications->updateMusicbrainzId($torrentId, $this->musicbrainzId($data));
            }
        });

        if ($correctionAttendue) {
            $this->validation->notifyCorrectionDone($userId, $torrentId, trim((string) $data['title']));
        }

        if ($revalidation) {
            $this->log->record(
                $userId,
                'torrent.revalidated',
                'torrent',
                $torrentId,
                sprintf(
                    'Modification de « %s » — repasse en validation',
                    (string) ($torrent['title'] ?? ''),
                ),
            );
            $this->validation->notifySubmission($userId, $torrentId);
        }

        return [
            'pending' => $revalidation,
            'status' => $revalidation ? 'pending' : (string) $torrent['status'],
        ];
    }

    /**
     * Échéance du freeleech coché au dépôt.
     *
     * Un membre qui offre son torrent l'offre pour un temps, jamais pour
     * toujours : sans échéance, le drapeau restait posé jusqu'à ce que
     * quelqu'un pense à le retirer, c'est-à-dire jamais, et le catalogue se
     * remplissait de torrents dont le téléchargement ne comptait plus.
     *
     * Ne concerne que ce freeleech-là. Le freeleech global, l'hebdomadaire, le
     * personnel acheté en boutique et celui posé par le staff ont chacun leur
     * propre durée de vie : ce plafond ne les touche pas.
     */
    private function freeleechDeadline(bool $freeleech): ?string
    {
        if (!$freeleech) {
            return null;
        }

        $heures = max(1, $this->settings->integer('torrent.freeleech_upload_hours', 72));

        return date('Y-m-d H:i:s', time() + $heures * 3600);
    }

    /**
     * Modifier sa propre publication demande `torrent.edit_own`, celle d'un
     * autre `torrent.edit_any`. Deux droits distincts pour deux gestes qui
     * n'engagent pas la même responsabilité.
     *
     * Un uploader désengagé (torrent conservé sans lui) a rendu la main : il
     * ne peut plus retoucher la fiche ; la modération, elle, le peut toujours.
     *
     * @param array<string, mixed> $torrent
     */
    private function canEdit(array $torrent, int $userId): bool
    {
        if ((int) $torrent['uploader_id'] === $userId) {
            if (($torrent['uploader_retired_at'] ?? null) !== null
                && !$this->permissions->has($userId, 'torrent.edit_any')) {
                return false;
            }

            return $this->permissions->has($userId, 'torrent.edit_own');
        }

        return $this->permissions->has($userId, 'torrent.edit_any');
    }

    /**
     * Nature de la fiche TMDB retenue, et rien d'autre.
     *
     * La valeur vient d'un formulaire : tout ce qui n'est pas `movie` ou `tv`
     * est écarté, pour qu'aucune saisie ne se retrouve dans une adresse.
     *
     * @param array<string, mixed> $data
     */
    private function tmdbType(array $data): ?string
    {
        $type = $data['tmdb_type'] ?? null;

        return $type === 'movie' || $type === 'tv' ? $type : null;
    }

    /**
     * Identifiant MusicBrainz retenu, ou null : une valeur qui n'est pas un UUID
     * ne doit jamais finir dans l'adresse d'un lien.
     *
     * @param array<string, mixed> $data
     */
    private function musicbrainzId(array $data): ?string
    {
        $id = strtolower(trim((string) ($data['musicbrainz_id'] ?? '')));

        return SuggestionFactory::isMusicBrainzId($id) ? $id : null;
    }
}
