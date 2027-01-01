<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Shop;

use AtlasTorrent\Services\NotificationService;
use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Repositories\BonusRepository;
use AtlasTorrent\Repositories\HitAndRunRepository;
use AtlasTorrent\Repositories\UserRepository;
use AtlasTorrent\Services\BonusService;
use AtlasTorrent\Services\InvitationService;
use AtlasTorrent\Services\TrackerSyncService;

/**
 * Achats en boutique : débit des points bonus et remise de l'article.
 *
 * `BonusService` distribuait des points depuis toujours sans que rien ne
 * permette de les dépenser, hormis la conversion en upload. Des points qui ne
 * se dépensent pas ne pilotent aucun comportement : ce service est la moitié
 * manquante.
 *
 * Toute vente est atomique. La ligne du compte est verrouillée le temps de
 * vérifier le solde et d'écrire le débit, faute de quoi deux achats simultanés
 * dépenseraient le même point deux fois.
 */
final class ShopService
{
    /** Motif d'un achat en boutique dans le registre des points. */
    public const REASON_PURCHASE = 'purchase';

    /** Motif d'un don reçu d'un autre membre. */
    public const REASON_GIFT = 'gift';

    public function __construct(
        private readonly Connection $connection,
        private readonly ShopCatalog $catalog,
        private readonly BonusService $bonus,
        private readonly BonusRepository $ledger,
        private readonly UserRepository $users,
        private readonly TrackerSyncService $tracker,
        private readonly NotificationService $notifications,
        private readonly HitAndRunRepository $hitAndRuns,
        private readonly InvitationService $invitations,
    ) {
    }

    /**
     * Convertit des points en upload crédité.
     *
     * Délègue à `BonusService`, qui portait déjà cette opération avant la
     * boutique : la dupliquer ici créerait deux façons de créditer un ratio.
     *
     * @return array{ok: bool, message: string}
     */
    public function buyUpload(int $userId, int $gigabytes): array
    {
        if (!$this->catalog->enabled()) {
            return $this->refus('La boutique est fermée pour le moment.');
        }

        $spent = $this->bonus->purchaseRatio($userId, $gigabytes);

        if ($spent <= 0) {
            return $this->refus('Solde de points insuffisant pour cette conversion.');
        }

        return [
            'ok' => true,
            'message' => sprintf(
                '%s points convertis en %d giga-octet%s d’upload crédité.',
                $this->points($spent),
                $gigabytes,
                $gigabytes > 1 ? 's' : '',
            ),
        ];
    }

    /**
     * Achète du freeleech personnel, à la journée ou à la semaine.
     *
     * @return array{ok: bool, message: string}
     */
    public function buyFreeleech(int $userId, string $article): array
    {
        $duree = $this->catalog->durationOf($article);

        if ($duree === 0) {
            return $this->refus('Article inconnu.');
        }

        $cout = $this->catalog->costOf($article);

        $fin = $this->connection->transaction(
            function () use ($userId, $cout, $duree, $article): ?string {
                if (!$this->debit($userId, $cout, $article)) {
                    return null;
                }

                return $this->users->extendFreeleech($userId, $duree);
            },
        );

        if ($fin === null) {
            return $this->refus('Solde de points insuffisant pour cet article.');
        }

        // Le tracker décide seul à chaque annonce : sans cette poussée,
        // l'avantage serait payé sur le site et sans effet sur le ratio.
        $this->tracker->syncPersonalFreeleech($userId, $fin);

        return [
            'ok' => true,
            'message' => sprintf(
                'Freeleech actif jusqu’au %s.',
                date('d/m/Y à H\\hi', (int) strtotime($fin)),
            ),
        ];
    }

    /**
     * Pourquoi ce membre ne peut pas acheter d'invitation, ou null s'il le peut.
     *
     * Acheter un crédit qu'on ne pourra jamais dépenser fait perdre des points
     * pour rien : tant que l'inscription est libre, une invitation n'ouvre
     * rien, et sans la permission d'inviter, la page d'envoi reste fermée.
     */
    public function inviteUnavailable(int $userId): ?string
    {
        if (!$this->invitations->inviteOnly()) {
            return 'Les inscriptions sont libres : une invitation n’est pas nécessaire pour l’instant.';
        }

        if (!$this->invitations->canInvite($userId)) {
            return 'Votre rôle ne permet pas d’envoyer des invitations : il n’y a rien à acheter.';
        }

        return null;
    }

    /**
     * Achète un crédit d'invitation.
     *
     * @return array{ok: bool, message: string}
     */
    public function buyInvite(int $userId): array
    {
        $user = $this->users->findById($userId);

        if ($user === null) {
            return $this->refus('Compte introuvable.');
        }

        $indisponible = $this->inviteUnavailable($userId);

        if ($indisponible !== null) {
            return $this->refus($indisponible);
        }

        $plafond = $this->catalog->inviteMax();

        if ($plafond > 0 && $user->invites >= $plafond) {
            return $this->refus(sprintf(
                'Vous détenez déjà %d invitation%s : utilisez-les avant d’en acheter d’autres.',
                $user->invites,
                $user->invites > 1 ? 's' : '',
            ));
        }

        $achete = $this->connection->transaction(
            function () use ($userId): bool {
                if (!$this->debit($userId, $this->catalog->inviteCost(), ShopCatalog::INVITE)) {
                    return false;
                }

                $this->users->creditInvites($userId, 1);

                return true;
            },
        );

        if (!$achete) {
            return $this->refus('Solde de points insuffisant pour cet article.');
        }

        return ['ok' => true, 'message' => 'Invitation créditée sur votre compte.'];
    }

    /**
     * Rachète un Hit & Run expiré du membre.
     *
     * Seuls les H&R expirés se rachètent : un H&R en attente se règle en
     * seedant, et le vendre reviendrait à faire payer le droit de ne pas
     * partager. Le H&R est levé, il ne compte donc plus dans la récidive, mais
     * une restriction déjà appliquée au compte reste en place : celle-là se
     * lève par la modération, pas par la boutique.
     *
     * @return array{ok: bool, message: string}
     */
    public function buyHitAndRun(int $userId, int $hitAndRunId): array
    {
        if (!$this->catalog->enabled()) {
            return $this->refus('La boutique est fermée pour le moment.');
        }

        $resultat = $this->connection->transaction(
            function () use ($userId, $hitAndRunId): string {
                if (!$this->hitAndRuns->lockExpiredOf($hitAndRunId, $userId)) {
                    return 'introuvable';
                }

                if (!$this->debit($userId, $this->catalog->hitAndRunCost(), ShopCatalog::HIT_AND_RUN)) {
                    return 'solde';
                }

                $this->hitAndRuns->waive($hitAndRunId);

                return 'ok';
            },
        );

        return match ($resultat) {
            'ok' => ['ok' => true, 'message' => 'Hit & Run racheté : il ne compte plus dans vos infractions.'],
            'introuvable' => $this->refus('Ce Hit & Run n’existe pas, ne vous appartient pas ou n’est pas expiré.'),
            default => $this->refus('Solde de points insuffisant pour ce rachat.'),
        };
    }

    /**
     * Offre des points bonus à un autre membre.
     *
     * Une retenue est prélevée au passage : sans elle, deux comptes complices
     * feraient circuler indéfiniment les mêmes points pour concentrer un ratio
     * sur l'un d'eux. La retenue rend l'aller-retour perdant.
     *
     * @return array{ok: bool, message: string}
     */
    public function gift(int $userId, string $username, int $amount): array
    {
        if (!$this->catalog->giftEnabled()) {
            return $this->refus('Les dons entre membres sont désactivés.');
        }

        $minimum = $this->catalog->giftMinimum();

        if ($amount < $minimum) {
            return $this->refus(sprintf('Le don minimum est de %d points.', $minimum));
        }

        $beneficiaire = $this->users->findByUsername($username);

        if ($beneficiaire === null) {
            return $this->refus('Ce membre est introuvable.');
        }

        if ($beneficiaire->id === $userId) {
            return $this->refus('Vous ne pouvez pas vous offrir vos propres points.');
        }

        $retenue = (int) floor($amount * $this->catalog->giftFeePercent() / 100);
        $recu = $amount - $retenue;

        $donne = $this->connection->transaction(
            function () use ($userId, $beneficiaire, $amount, $recu): bool {
                if (!$this->debit($userId, $amount, ShopCatalog::GIFT)) {
                    return false;
                }

                $this->ledger->record(
                    $beneficiaire->id,
                    (float) $recu,
                    self::REASON_GIFT,
                    ShopCatalog::GIFT,
                    null,
                );
                $this->bonus->refresh($beneficiaire->id);

                return true;
            },
        );

        if (!$donne) {
            return $this->refus('Solde de points insuffisant pour ce don.');
        }

        $this->notifications->notify(
            $beneficiaire->id,
            'shop.gift',
            sprintf('Vous avez reçu %d points bonus d’un membre', $recu),
            '/boutique',
            $userId,
        );

        return [
            'ok' => true,
            'message' => sprintf(
                '%d points offerts à %s (%d retenus au passage).',
                $recu,
                $beneficiaire->username,
                $retenue,
            ),
        ];
    }

    /**
     * Débite le solde après l'avoir verrouillé.
     *
     * À n'appeler qu'à l'intérieur d'une transaction : le verrou ne vaut que
     * jusqu'à sa fin, et c'est lui qui empêche de dépenser deux fois.
     */
    private function debit(int $userId, int $cost, string $article): bool
    {
        if (!$this->catalog->enabled() || $cost <= 0) {
            return false;
        }

        $solde = $this->ledger->lockBalance($userId);

        if ($solde < $cost) {
            return false;
        }

        if (!$this->ledger->record($userId, -$cost, self::REASON_PURCHASE, $article, null)) {
            return false;
        }

        $this->bonus->refresh($userId);

        return true;
    }

    /**
     * @return array{ok: bool, message: string}
     */
    private function refus(string $message): array
    {
        return ['ok' => false, 'message' => $message];
    }

    private function points(float $valeur): string
    {
        return number_format($valeur, 2, ',', ' ');
    }
}
