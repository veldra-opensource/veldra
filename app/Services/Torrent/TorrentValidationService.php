<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Torrent;

use AtlasTorrent\Core\Exceptions\ForbiddenException;
use AtlasTorrent\Core\Exceptions\NotFoundException;
use AtlasTorrent\Repositories\TorrentPublishRepository;
use AtlasTorrent\Services\Community\ContentRequestService;
use AtlasTorrent\Services\NotificationService;
use AtlasTorrent\Services\PermissionService;
use AtlasTorrent\Services\Staff\ModerationLogService;

/**
 * File de validation des publications : alerte du staff à la soumission,
 * mise en ligne (sous preuve de seed) ou refus motivé, auteur prévenu.
 */
final class TorrentValidationService
{
    public function __construct(
        private readonly TorrentPublishRepository $publications,
        private readonly PermissionService $permissions,
        private readonly NotificationService $notifications,
        private readonly ModerationLogService $log,
        private readonly ?SeedVerificationService $seedCheck = null,
        private readonly ?ExistingVersionsService $versions = null,
        private readonly ?ContentRequestService $contentRequests = null,
    ) {
    }

    /**
     * Notifie le staff qu'un torrent attend sa validation.
     *
     * Même logique que ReportService::notifyStaff : tous les détenteurs
     * de `torrent.validate` reçoivent une notification non désactivable.
     * L'auteur est écarté par notify() (personne ne se notifie soi-même).
     */
    public function notifySubmission(int $uploaderId, int $torrentId): void
    {
        foreach ($this->permissions->userIdsWith('torrent.validate') as $staffId) {
            $this->notifications->notify(
                $staffId,
                'torrent.submitted',
                'Nouveau torrent à valider',
                '/moderation/torrents',
                $uploaderId,
                'torrent',
                $torrentId,
            );
        }
    }

    /**
     * Prévient le staff quand un dépôt ressemble à une version déjà présente.
     *
     * Appelé pour tout dépôt en attente, y compris celui dont la publication
     * est différée jusqu'au seed : c'est justement celui que personne ne
     * relit avant sa mise en ligne. Rien n'est refusé, le staff décide.
     */
    public function notifyPossibleDuplicate(int $uploaderId, int $torrentId): void
    {
        $similaires = $this->versions?->similarToTorrent($torrentId) ?? [];

        if ($similaires === []) {
            return;
        }

        foreach ($this->permissions->userIdsWith('torrent.validate') as $staffId) {
            $this->notifications->notify(
                $staffId,
                'torrent.possible_duplicate',
                sprintf('Doublon possible : %d version(s) identique(s) déjà présente(s)', count($similaires)),
                '/moderation/torrents',
                $uploaderId,
                'torrent',
                $torrentId,
            );
        }
    }

    /**
     * Prévient le staff qu'un auteur a repris une publication pour laquelle
     * une correction avait été demandée : elle est de nouveau à relire.
     */
    public function notifyCorrectionDone(int $uploaderId, int $torrentId, string $title): void
    {
        foreach ($this->permissions->userIdsWith('torrent.validate') as $staffId) {
            $this->notifications->notify(
                $staffId,
                'torrent.correction_done',
                sprintf('Corrigé par son auteur : « %s »', $title),
                '/moderation/torrents',
                $uploaderId,
                'torrent',
                $torrentId,
            );
        }
    }

    /** Met en ligne les dépôts différés dont le tracker confirme le seed. */
    public function publishConfirmedSeeds(): int
    {
        if ($this->seedCheck === null) {
            return 0;
        }

        $count = 0;
        $cursor = 0;
        while ($pairs = $this->publications->waitingForSeedAfter($cursor)) {
            $cursor = max(array_keys($pairs));
            $statuses = $this->seedCheck->statuses($pairs);
            foreach ($pairs as $id => $uploader) {
                if (($statuses[$id] ?? null) !== SeedVerificationService::SEEDE
                    || !$this->permissions->has($uploader, 'torrent.publish_direct')
                    || !$this->publications->publishAfterSeed($id, $uploader)) {
                    continue;
                }

                $this->tellAuthor($id, null, true, null);
                $this->contentRequests?->fulfillFromTorrent($id, $uploader);
                $this->log->record(null, 'torrent.auto_approved_after_seed', 'torrent', $id, 'Seed confirmé');
                $count++;
            }
        }

        return $count;
    }

    /**
     * Met en ligne une publication en attente.
     *
     * Refusée sans preuve de seed : « soit tu seed, soit on valide pas ».
     * Si le tracker est muet, la validation est suspendue — on ne valide
     * jamais une publication dont on n'a pas pu vérifier le seed.
     *
     * @throws NotFoundException      La publication n'existe pas (ou plus).
     * @throws ForbiddenException     Le seed de l'auteur n'est pas prouvé.
     */
    public function approve(int $torrentId, int $moderatorId): void
    {
        $torrent = $this->assertPending($torrentId);

        // Règle de validation : soit l'auteur seede, soit on ne valide pas.
        // La preuve est lue au moment de la décision — le staff ne doit pas
        // valider un envoi qui n'est plus seedé depuis longtemps.
        if ($this->seedCheck !== null) {
            $statut = $this->seedCheck->status($torrentId, (int) $torrent['uploader_id']);

            if ($statut !== SeedVerificationService::SEEDE) {
                throw new ForbiddenException(
                    $statut === SeedVerificationService::INCONNU
                        ? 'Impossible de vérifier que l\'auteur seede cette publication : la validation est suspendue.'
                        : 'Cette publication ne peut pas être validée : son auteur ne la seede pas encore.',
                );
            }
        }

        $this->publications->setStatus($torrentId, 'active');
        $this->tellAuthor($torrentId, $moderatorId, true, null);
        $this->contentRequests?->fulfillFromTorrent($torrentId, $moderatorId);

        // Mettre un torrent en ligne engage le site : la décision doit se
        // relire, ne serait-ce que pour savoir qui l'a prise.
        $this->log->record(
            $moderatorId,
            'torrent.approved',
            'torrent',
            $torrentId,
            sprintf('Mise en ligne de « %s »', (string) ($torrent['title'] ?? '')),
        );
    }

    /**
     * Refuse une publication en attente.
     *
     * Le torrent est marqué retiré plutôt que supprimé : son auteur doit
     * pouvoir constater le refus, et un hash refusé ne doit pas pouvoir être
     * redéposé aussitôt à l'identique.
     *
     * `$moderatorId` vaut null pour un refus automatique (aucun membre du
     * staff n'en est l'auteur).
     *
     * @throws NotFoundException
     */
    public function reject(int $torrentId, ?int $moderatorId, ?string $reason = null): void
    {
        $torrent = $this->assertPending($torrentId);
        $this->publications->setStatus($torrentId, 'removed');
        $this->tellAuthor($torrentId, $moderatorId, false, $reason);

        $this->log->record(
            $moderatorId,
            $moderatorId === null ? 'torrent.auto_rejected' : 'torrent.rejected',
            'torrent',
            $torrentId,
            sprintf(
                'Refus de « %s »%s',
                (string) ($torrent['title'] ?? ''),
                ($reason ?? '') !== '' ? ' — ' . $reason : '',
            ),
        );
    }

    /**
     * Prévient l'auteur du sort de sa publication.
     *
     * Un refus sans motif laisse quelqu'un devant une décision qu'il ne peut ni
     * comprendre ni corriger : le motif accompagne donc la notification quand
     * le staff en donne un.
     */
    private function tellAuthor(int $torrentId, ?int $moderatorId, bool $accepte, ?string $reason): void
    {
        $torrent = $this->publications->find($torrentId);

        if ($torrent === null) {
            return;
        }

        $titre = (string) $torrent['title'];
        $motif = trim((string) $reason);

        $this->notifications->notify(
            (int) $torrent['uploader_id'],
            $accepte ? 'torrent.approved' : 'torrent.rejected',
            $accepte
                ? sprintf('« %s » est en ligne.', $titre)
                : sprintf(
                    '« %s » a été refusé.%s',
                    $titre,
                    $motif === '' ? '' : ' Motif : ' . $motif,
                ),
            // Refusé : on mène l'auteur à sa publication pour la corriger, pas
            // à un formulaire vierge.
            $accepte ? '/torrents/' . $torrentId : '/torrents/' . $torrentId . '/modifier',
            $moderatorId,
            'torrent',
            $torrentId,
        );
    }

    /**
     * Vérifie qu'une publication est bien en attente, et la retourne.
     *
     * Elle est rendue plutôt que jetée : le journal d'audit a besoin de son
     * titre, et le relire après changement de statut donnerait la même ligne
     * pour une mise en ligne et pour un refus.
     *
     * @return array<string, mixed>
     */
    private function assertPending(int $torrentId): array
    {
        if (!$this->publications->isPending($torrentId)) {
            throw new NotFoundException();
        }

        return $this->publications->find($torrentId) ?? throw new NotFoundException();
    }
}
