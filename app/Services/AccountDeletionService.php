<?php

declare(strict_types=1);

namespace AtlasTorrent\Services;

use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Exceptions\ForbiddenException;
use AtlasTorrent\Core\Security\Hash;
use AtlasTorrent\Models\User;
use AtlasTorrent\Repositories\RoleRepository;
use AtlasTorrent\Repositories\UserCredentialRepository;
use AtlasTorrent\Repositories\UserDeletionRepository;
use AtlasTorrent\Repositories\UserRepository;
use AtlasTorrent\Services\Forum\ForumCounters;
use SensitiveParameter;

/**
 * Suppression définitive d'un compte par son titulaire ou un administrateur principal.
 *
 * Tout part : le compte lui-même, ses sujets et messages du forum, ses messages
 * privés, ses commentaires, ses réactions, ses pièces jointes (fichiers
 * compris), son avatar, sa bannière, sa réputation, ses badges, ses préférences
 * et ses sessions. Il ne doit plus rester une trace exploitable du membre.
 *
 * **Seule exception : les torrents.** Les retirer couperait le partage en cours
 * pour tous ceux qui les téléchargent — le préjudice serait pour la communauté,
 * pas pour le partant. Ils sont réattribués à un compte anonyme partagé, qui ne
 * renvoie à personne.
 *
 * Les deux facteurs sont exigés pour fermer son propre compte : le perdre par un clic de trop, ou
 * parce qu'un poste est resté ouvert, serait irréparable.
 */
final class AccountDeletionService
{
    public function __construct(
        private readonly Connection $connection,
        private readonly UserRepository $users,
        private readonly UserCredentialRepository $credentials,
        private readonly UserDeletionRepository $deletions,
        private readonly ReputationService $reputation,
        private readonly ForumCounters $forumCounters,
        private readonly Hash $hash,
        private readonly string $avatarDir,
        private readonly string $bannerDir,
        private readonly string $forumUploadDir,
        private readonly string $messageUploadDir,
        private readonly TrackerClient $tracker,
        private readonly RoleRepository $roles,
    ) {
    }

    /**
     * Supprime le compte après vérification du mot de passe.
     *
     * @throws ForbiddenException Si le mot de passe ne correspond pas.
     */
    public function delete(
        int $userId,
        #[SensitiveParameter] string $password,
    ): void {
        $this->assertPassword($userId, $password);
        $this->removeAccount($userId);
    }

    public function canDeleteAdministratively(?User $actor, User $target): bool
    {
        if ($actor === null || $actor->id === $target->id || $target->isPreview
            || UserRepository::isReserved($target->username)) {
            return false;
        }

        $actorRole = $this->roles->find($actor->primaryRoleId);
        if (!in_array($actorRole['name'] ?? null, ['head_administrator', 'owner'], true)) {
            return false;
        }

        $targetRole = $this->roles->find($target->primaryRoleId);
        if ($targetRole === null || $targetRole['name'] === 'owner'
            || (int) $targetRole['priority'] >= (int) $actorRole['priority']) {
            return false;
        }

        foreach ($this->roles->secondaryRolesRaw($target->id) as $role) {
            if (!(bool) $role['expired'] && ($role['name'] === 'owner'
                || $this->roles->priority((int) $role['id']) >= (int) $actorRole['priority'])) {
                return false;
            }
        }

        return true;
    }

    public function deleteAdministratively(
        User $actor,
        int $userId,
        string $confirmation,
    ): void {
        $this->removeAccount($userId, $actor->id, $confirmation);
    }

    private function removeAccount(int $userId, ?int $actorId = null, string $confirmation = ''): void
    {
        [$target, $attachments, $forumIds, $beneficiaries] = $this->connection->transaction(function () use ($userId, $actorId, $confirmation): array {
            // Verrouiller les comptes dans le même ordre si deux actions se croisent.
            $actor = $actorId !== null && $actorId < $userId ? $this->users->lockActiveAccount($actorId) : null;
            $target = $this->users->lockActiveAccount($userId);
            if ($target === null) {
                throw new ForbiddenException('Ce compte n’existe plus.');
            }

            if ($actorId !== null) {
                if ($actorId > $userId) {
                    $actor = $this->users->lockActiveAccount($actorId);
                }

                if (!$this->canDeleteAdministratively($actor, $target)) {
                    throw new ForbiddenException('Vous ne pouvez pas supprimer ce compte.');
                }

                if ($confirmation !== $target->username) {
                    throw new ForbiddenException('Le pseudo saisi ne correspond pas.');
                }
            }

            $attachments = $this->deletions->collectAttachmentFiles($userId);
            $forumIds = $this->deletions->affectedForums($userId);
            $beneficiaries = $this->deletions->reputationBeneficiaries($userId);
            $ghostId = $this->deletions->ensureGhost($this->unusableHash(), $this->unusablePasskey());

            // La fermeture n'est confirmée que si le tracker a révoqué la clé.
            // DELETE est rejouable si la réponse réseau ou la transaction web échoue.
            try {
                $revoked = $this->tracker->deleteUser($userId);
            } catch (\Throwable) {
                $revoked = false;
            }

            if (!$revoked) {
                throw new ForbiddenException('Le tracker est indisponible. Réessayez la suppression plus tard.');
            }

            $this->deletions->deleteForumContributions($userId);
            $this->deletions->deleteMessages($userId);
            $this->deletions->handleTeams($userId, $ghostId);
            $this->deletions->reassignTorrents($userId, $ghostId);
            $this->deletions->closeReportsAgainst($userId, 'Compte supprimé.');

            // Le reste — badges, préférences, favoris, notifications, sessions,
            // réactions, commentaires, jetons — part par cascade avec la ligne.
            $this->deletions->deleteUser($userId);

            return [$target, $attachments, $forumIds, $beneficiaries];
        });

        // Hors transaction : ces recalculs et ces fichiers ne conditionnent pas
        // la suppression, et un échec ici ne doit pas la faire échouer.
        foreach ($forumIds as $forumId) {
            $this->forumCounters->refresh($forumId);
        }

        foreach ($beneficiaries as $beneficiaryId) {
            $this->reputation->refresh($beneficiaryId);
        }

        $this->deleteFile($this->avatarDir, $target->avatarPath);
        $this->deleteFile($this->bannerDir, $target->bannerPath);

        foreach ($attachments['forum'] as $filename) {
            $this->deleteFile($this->forumUploadDir, $filename);
        }

        foreach ($attachments['messages'] as $filename) {
            $this->deleteFile($this->messageUploadDir, $filename);
        }
    }

    /**
     * Exige le mot de passe du compte.
     */
    private function assertPassword(int $userId, #[SensitiveParameter] string $password): void
    {
        $credentials = $this->credentials->findCredentialsById($userId);

        if ($credentials === null) {
            throw new ForbiddenException('Ce compte n’existe plus.');
        }

        if (!$this->hash->verify($password, $credentials['password_hash'])) {
            throw new ForbiddenException('Mot de passe incorrect.');
        }
    }

    /**
     * Hachage d'un secret aléatoire que personne ne connaît.
     *
     * Préféré à une chaîne fixe : une valeur constante en base serait un motif
     * reconnaissable, donc dénombrable.
     */
    private function unusableHash(): string
    {
        return $this->hash->make(bin2hex(random_bytes(32)));
    }

    private function unusablePasskey(): string
    {
        return bin2hex(random_bytes(32));
    }

    /**
     * Supprime un fichier déposé par le membre.
     *
     * Seul le nom de base est retenu, et seulement s'il ressemble à un nom
     * produit par l'application : un chemin venant de la base ne doit pas
     * pouvoir désigner un fichier hors du répertoire prévu.
     */
    private function deleteFile(string $directory, ?string $publicPath): void
    {
        if ($publicPath === null || $publicPath === '') {
            return;
        }

        $nom = basename($publicPath);

        if (preg_match('/^[a-f0-9]+\.webp$/', $nom) === 1) {
            @unlink($directory . '/' . $nom);
        }
    }
}
