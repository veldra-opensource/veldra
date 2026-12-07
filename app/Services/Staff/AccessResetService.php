<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Staff;

use AtlasTorrent\Core\Exceptions\ForbiddenException;
use AtlasTorrent\Core\Exceptions\NotFoundException;
use AtlasTorrent\Repositories\UserRepository;
use AtlasTorrent\Services\PermissionService;
use AtlasTorrent\Services\RecoveryCodeService;

/**
 * Rend la main à un membre qui a perdu son mot de passe et ses codes de récupération.
 *
 * Le site ne connaît aucune adresse email : sans cet outil, un membre qui a
 * perdu les deux n'a aucune issue. Le staff lui émet un **code de récupération
 * à usage unique**, qui remplace tous ceux qu'il avait ; il le saisit sur
 * `/mot-de-passe-oublie` avec son pseudo et choisit un nouveau mot de passe, ce
 * qui ferme toutes ses sessions.
 *
 * Le staff ne voit ni ne choisit jamais le mot de passe. Le code est transmis
 * par le canal de contact de la demande de support.
 *
 * Garde-fous : réservé à qui attribue les rôles (`user.manage_roles`, soit les
 * administrateurs : un modérateur ne reprend pas la main sur un compte), même
 * hiérarchie que les restrictions (un rôle ne touche qu'un
 * rôle strictement inférieur), jamais soi-même, jamais le compte de démonstration
 * ni les pseudos réservés, et l'émission est consignée au journal de modération.
 */
final class AccessResetService
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly PermissionService $permissions,
        private readonly RecoveryCodeService $recoveryCodes,
        private readonly ModerationLogService $log,
    ) {
    }

    /**
     * Le membre staff peut-il émettre un code pour cette cible ?
     */
    public function canReset(int $staffId, int $targetId): bool
    {
        $target = $this->users->findById($targetId);
        $staff = $this->users->findById($staffId);

        if ($target === null || $staff === null || $staffId === $targetId
            || $target->isPreview || UserRepository::isReserved($target->username)) {
            return false;
        }

        return $this->permissions->has($staffId, 'user.manage_roles')
            && $this->permissions->outranks($staff->primaryRoleId, $target->primaryRoleId);
    }

    /**
     * Émet un code de récupération unique, en clair, à transmettre au membre.
     *
     * @throws NotFoundException|ForbiddenException
     */
    public function issue(int $staffId, int $targetId): string
    {
        $target = $this->users->findById($targetId) ?? throw new NotFoundException('Membre introuvable.');

        if (!$this->canReset($staffId, $targetId)) {
            throw new ForbiddenException('Vous ne pouvez pas réinitialiser l’accès de ce compte.');
        }

        // Un seul code, qui remplace le lot précédent : un code resté dans de
        // mauvaises mains ne survit pas à la réinitialisation.
        $code = $this->recoveryCodes->generateFor($targetId, 1)[0];

        $this->log->record(
            $staffId,
            'user.access_reset',
            'user',
            $targetId,
            sprintf('Code de récupération émis pour %s', $target->username),
        );

        return $code;
    }
}
