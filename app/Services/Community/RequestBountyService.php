<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Community;

use AtlasTorrent\Repositories\BonusRepository;
use AtlasTorrent\Services\BonusService;

/**
 * Mouvements de points d'une prime de demande : séquestre, remboursement,
 * versement.
 *
 * Chaque mouvement passe par le registre `bonus_events`, dont la clé d'unicité
 * (membre, raison, objet) rend le versement et le remboursement idempotents.
 * Toutes les méthodes sont à appeler dans une transaction.
 */
final class RequestBountyService
{
    public const MIN = 100;
    public const MAX = 50000;

    public const REASON_HOLD = 'request_bounty';
    public const REASON_REFUND = 'request_refund';
    public const REASON_REWARD = 'request_reward';
    public const SUBJECT = 'request';

    public function __construct(
        private readonly BonusRepository $ledger,
        private readonly BonusService $bonus,
    ) {
    }

    public function validAmount(int $amount): bool
    {
        return $amount >= self::MIN && $amount <= self::MAX;
    }

    /**
     * Retire la prime du solde du demandeur.
     *
     * @return bool false si le solde est insuffisant.
     */
    public function hold(int $userId, int $requestId, int $amount): bool
    {
        if ($this->ledger->lockBalance($userId) < $amount) {
            return false;
        }

        if (!$this->ledger->record($userId, -$amount, self::REASON_HOLD, self::SUBJECT, $requestId)) {
            return false;
        }

        $this->bonus->refresh($userId);

        return true;
    }

    /** Rend la prime au demandeur. */
    public function refund(int $userId, int $requestId, int $amount): void
    {
        $this->credit($userId, $requestId, $amount, self::REASON_REFUND);
    }

    /** Verse la prime à celui qui a rempli la demande. */
    public function reward(int $userId, int $requestId, int $amount): void
    {
        $this->credit($userId, $requestId, $amount, self::REASON_REWARD);
    }

    private function credit(int $userId, int $requestId, int $amount, string $reason): void
    {
        if ($amount > 0 && $this->ledger->record($userId, $amount, $reason, self::SUBJECT, $requestId)) {
            $this->bonus->refresh($userId);
        }
    }
}
