<?php

declare(strict_types=1);

namespace AtlasTorrent\Services;

use AtlasTorrent\Services\NotificationService;
use AtlasTorrent\Core\Exceptions\ForbiddenException;
use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Repositories\InvitationRepository;
use AtlasTorrent\Repositories\RoleRepository;
use AtlasTorrent\Repositories\SettingRepository;
use AtlasTorrent\Repositories\UserRepository;
use DateTimeImmutable;

/**
 * Invitations : émission, vérification, consommation.
 *
 * Le mode « sur invitation » (`site.invite_only`) est ce qui distingue un
 * tracker privé d'un site ouvert : sans lui, l'inscription est libre et la
 * communauté n'a plus de porte. Le réglage se change depuis l'administration et
 * prend effet immédiatement, sans redéploiement.
 *
 * Un crédit d'invitations est une ressource rare, volontairement : celui qui
 * invite répond de qui il fait entrer (ANTI_ABUSE.md). Une invitation en
 * attente immobilise donc une place tant qu'elle n'est ni utilisée ni révoquée.
 */
final class InvitationService
{
    /** Durée de validité par défaut, en jours. */
    private const DEFAULT_LIFETIME_DAYS = 14;

    public function __construct(
        private readonly InvitationRepository $invitations,
        private readonly UserRepository $users,
        private readonly SettingRepository $settings,
        private readonly PermissionService $permissions,
        private readonly NotificationService $notifications,
        private readonly RoleRepository $roles,
        private readonly Connection $connection,
    ) {
    }

    /**
     * L'inscription est-elle réservée aux porteurs d'une invitation ?
     */
    public function inviteOnly(): bool
    {
        return $this->settings->boolean('site.invite_only');
    }

    /**
     * Les inscriptions sont-elles ouvertes, quel qu'en soit le mode ?
     */
    public function registrationOpen(): bool
    {
        return $this->settings->boolean('site.registration_open', true);
    }

    /**
     * Crédit accordé à chaque nouveau compte.
     */
    public function defaultInvites(): int
    {
        return max(0, $this->settings->integer('user.default_invites', 0));
    }

    /**
     * Émet une invitation au nom d'un membre.
     *
     * @throws ForbiddenException Si le membre n'a pas le droit ou plus de crédit.
     */
    public function create(int $userId, ?string $note): string
    {
        if (!$this->canInvite($userId)) {
            throw new ForbiddenException('Vous ne pouvez pas envoyer d’invitations.');
        }

        $user = $this->users->findById($userId);

        if ($user === null) {
            throw new ForbiddenException('Ce compte n’existe plus.');
        }

        // Le crédit couvre aussi bien les invitations utilisées que celles qui
        // dorment : émettre dix codes jamais transmis reviendrait sinon à
        // réserver dix places sans jamais les remplir.
        $usesCredit = !$this->hasUnlimitedInvites($userId);

        $code = strtoupper(bin2hex(random_bytes(16)));
        $expiration = (new DateTimeImmutable())
            ->modify('+' . self::DEFAULT_LIFETIME_DAYS . ' days')
            ->format('Y-m-d H:i:s');

        $this->connection->transaction(function () use ($code, $userId, $note, $expiration, $usesCredit): void {
            if ($usesCredit && !$this->users->debitInvite($userId)) {
                throw new ForbiddenException('Vous n’avez plus d’invitation disponible.');
            }

            $this->invitations->create($code, $userId, $this->cleanNote($note), $expiration, $usesCredit);
        });

        return $code;
    }

    /**
     * Retire une invitation encore en circulation et rend le crédit.
     */
    public function revoke(int $invitationId, int $userId): bool
    {
        return $this->connection->transaction(function () use ($invitationId, $userId): bool {
            if ($this->users->lockActiveAccount($userId) === null) {
                return false;
            }

            $usedCredit = $this->invitations->revoke($invitationId, $userId);
            if ($usedCredit === null) {
                return false;
            }

            if ($usedCredit) {
                $this->users->creditInvites($userId, 1);
            }

            return true;
        });
    }

    public function canInvite(int $userId): bool
    {
        return $this->permissions->has($userId, 'user.invite');
    }

    public function hasUnlimitedInvites(int $userId): bool
    {
        $user = $this->users->findById($userId);
        $role = $user === null ? null : $this->roles->find($user->primaryRoleId);

        return in_array($role['name'] ?? null, ['head_administrator', 'owner'], true);
    }

    /**
     * Vérifie un code sans le consommer, pour l'afficher au formulaire.
     *
     * @return array<string, mixed>|null
     */
    public function verify(string $code): ?array
    {
        return $this->invitations->findUsable($this->normalise($code));
    }

    /**
     * Consomme le code au moment où le compte est créé.
     *
     * @return bool false si le code a été utilisé entre-temps.
     */
    public function consume(string $code, int $newUserId): bool
    {
        $invitation = $this->invitations->findUsable($this->normalise($code));

        if ($invitation === null) {
            return false;
        }

        if ($this->users->lockActiveAccount((int) $invitation['created_by']) === null) {
            return false;
        }

        if (!$this->invitations->consume((int) $invitation['id'], $newUserId)) {
            return false;
        }

        // Celui qui invite répond de qui il fait entrer (ANTI_ABUSE.md) : il
        // doit donc savoir que quelqu'un est entré par sa main.
        $this->notifications->notify(
            (int) $invitation['created_by'],
            'invitation.used',
            'Votre invitation a été utilisée',
            '/parametres/invitations',
            $newUserId,
        );

        return true;
    }

    /**
     * Invitations encore disponibles pour ce membre.
     */
    public function remaining(int $userId): int
    {
        $user = $this->users->findById($userId);

        return $user === null ? 0 : max(0, $user->invites);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listFor(int $userId): array
    {
        return $this->invitations->forCreator($userId);
    }

    /**
     * @return array{sent: int, pending: int, used: int}
     */
    public function stats(): array
    {
        return $this->invitations->stats();
    }

    /**
     * Le code voyage souvent recopié à la main : espaces et casse sont
     * tolérés plutôt que de renvoyer « code invalide » à qui l'a bien saisi.
     */
    private function normalise(string $code): string
    {
        return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code) ?? '');
    }

    private function cleanNote(?string $note): ?string
    {
        $note = trim((string) $note);

        return $note === '' ? null : mb_substr($note, 0, 190);
    }
}
