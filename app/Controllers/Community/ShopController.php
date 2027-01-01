<?php

declare(strict_types=1);

namespace AtlasTorrent\Controllers\Community;

use AtlasTorrent\Core\Controller;
use AtlasTorrent\Core\Http\Request;
use AtlasTorrent\Core\Http\Response;
use AtlasTorrent\Core\Session\SessionStore;
use AtlasTorrent\Core\View\View;
use AtlasTorrent\Repositories\HitAndRunRepository;
use AtlasTorrent\Repositories\UserRepository;
use AtlasTorrent\Services\AuthService;
use AtlasTorrent\Services\Shop\ShopCatalog;
use AtlasTorrent\Services\Shop\ShopService;

/**
 * Boutique : ce que les points bonus permettent d'obtenir.
 *
 * Le contrôleur ne décide d'aucun prix ni d'aucune règle — il valide la forme
 * de la demande, appelle le service, et rapporte son verdict. Le solde et les
 * tarifs sont toujours revérifiés côté service, jamais tenus pour acquis depuis
 * le formulaire.
 */
final class ShopController extends Controller
{
    public function __construct(
        View $view,
        SessionStore $session,
        private readonly AuthService $auth,
        private readonly ShopService $shop,
        private readonly ShopCatalog $catalog,
        private readonly UserRepository $users,
        private readonly HitAndRunRepository $hitAndRuns,
    ) {
        parent::__construct($view, $session);
    }

    public function index(): Response
    {
        $userId = (int) $this->auth->id();
        $user = $this->users->findById($userId);

        return $this->render('shop.index', [
            'title' => 'Boutique',
            'active' => 'shop',
            'ouverte' => $this->catalog->enabled(),
            'solde' => $user?->bonusPoints ?? 0.0,
            'rayons' => $this->catalog->shelves(),
            'freeleechJusqua' => $this->users->freeleechUntil($userId),
            'invitations' => $user?->invites ?? 0,
            'invitationsMax' => $this->catalog->inviteMax(),
            'inviteIndisponible' => $this->shop->inviteUnavailable($userId),
            'creditedUpload' => $user?->creditedUpload ?? 0,
            'donActif' => $this->catalog->giftEnabled(),
            'donMinimum' => $this->catalog->giftMinimum(),
            'donRetenue' => $this->catalog->giftFeePercent(),
            'hitAndRuns' => $this->hitAndRuns->listInfractionsForUser($userId, 50, 0),
            'hitAndRunCost' => $this->catalog->hitAndRunCost(),
        ]);
    }

    /**
     * Achat d'un article. Un seul point d'entrée : l'article demandé décide de
     * la suite, ce qui évite autant de routes que de rayons.
     */
    public function purchase(Request $request): Response
    {
        $userId = (int) $this->auth->id();

        $data = $this->validate($request, [
            'article' => 'required|string',
        ], [
            'article.required' => 'Choisissez un article.',
        ]);

        $resultat = match ((string) $data['article']) {
            ShopCatalog::UPLOAD => $this->shop->buyUpload(
                $userId,
                (int) $request->string('gigabytes'),
            ),
            ShopCatalog::FREELEECH_DAY, ShopCatalog::FREELEECH_WEEK => $this->shop->buyFreeleech(
                $userId,
                (string) $data['article'],
            ),
            ShopCatalog::INVITE => $this->shop->buyInvite($userId),
            ShopCatalog::HIT_AND_RUN => $this->shop->buyHitAndRun(
                $userId,
                (int) $request->string('hit_and_run'),
            ),
            default => ['ok' => false, 'message' => 'Article inconnu.'],
        };

        $this->flash($resultat['ok'] ? 'success' : 'danger', $resultat['message']);

        return $this->redirect('/boutique');
    }

    public function gift(Request $request): Response
    {
        $data = $this->validate($request, [
            'username' => 'required|string|max:32',
            'amount' => 'required|integer|min:1',
        ], [
            'username.required' => 'Indiquez le pseudo du bénéficiaire.',
            'amount.required' => 'Indiquez un nombre de points.',
        ]);

        $resultat = $this->shop->gift(
            (int) $this->auth->id(),
            (string) $data['username'],
            (int) $data['amount'],
        );

        $this->flash($resultat['ok'] ? 'success' : 'danger', $resultat['message']);

        return $this->redirect('/boutique');
    }
}
