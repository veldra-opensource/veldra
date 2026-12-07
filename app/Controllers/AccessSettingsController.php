<?php

declare(strict_types=1);

namespace AtlasTorrent\Controllers;

use AtlasTorrent\Services\PublicUrl;
use AtlasTorrent\Core\Controller;
use AtlasTorrent\Repositories\UserRssKeyRepository;
use AtlasTorrent\Core\Config;
use AtlasTorrent\Core\Exceptions\ForbiddenException;
use AtlasTorrent\Core\Http\Request;
use AtlasTorrent\Core\Http\Response;
use AtlasTorrent\Core\Security\RateLimiter;
use AtlasTorrent\Core\Session\SessionStore;
use AtlasTorrent\Core\View\View;
use AtlasTorrent\Repositories\UserCredentialRepository;
use AtlasTorrent\Services\AccountService;
use AtlasTorrent\Services\ApiTokenService;
use AtlasTorrent\Services\AuthService;
use AtlasTorrent\Services\Mobile\MobileQrLoginService;
use AtlasTorrent\Services\Torrent\AnnounceUrlBuilder;
use AtlasTorrent\Support\QrCode;

/**
 * Réglages — accès : clé d'announce et jetons d'API.
 *
 * La clé d'announce était régénérable sans jamais être affichée : impossible de
 * configurer un client torrent sans la connaître.
 */
final class AccessSettingsController extends Controller
{
    /** Clé de session portant le jeton fraîchement créé. */
    private const TOKEN_KEY = '__new_api_token';

    /** Clé de session portant le QR code de connexion à afficher une fois. */
    private const QR_KEY = '__mobile_qr';

    /** Essais du mot de passe avant de fermer la session. */
    private const QR_MAX_ATTEMPTS = 5;

    public function __construct(
        View $view,
        SessionStore $session,
        private readonly AuthService $auth,
        private readonly AccountService $account,
        private readonly ApiTokenService $tokens,
        private readonly UserCredentialRepository $credentials,
        private readonly AnnounceUrlBuilder $announce,
        private readonly UserRssKeyRepository $rssKeys,
        private readonly Config $config,
        private readonly ?PublicUrl $publicUrlService = null,
        private readonly ?MobileQrLoginService $mobileQr = null,
        private readonly ?RateLimiter $limiter = null,
    ) {
        parent::__construct($view, $session);
    }

    public function index(): Response
    {
        $userId = $this->userId();
        $passkey = (string) $this->credentials->passkey($userId);

        return $this->render('settings.access', [
            'title' => 'Accès',
            'active' => 'settings',
            'section' => 'acces',
            'passkey' => $passkey,
            'announceUrls' => $this->announce->forPasskey($passkey),
            'trackerConfigured' => $this->announce->isConfigured(),
            'tokens' => $this->tokens->activeFor($userId),
            'maxTokens' => ApiTokenService::MAX_ACTIVE,
            'tokenScopes' => ApiTokenService::SCOPES,
            'apiSubmission' => $this->config->get('app.api_torrent_submission', false) === true,
            // Affiché une seule fois, juste après création.
            'newToken' => $this->session->getFlash(self::TOKEN_KEY),
            // Trois clés, trois usages, trois portées. Les réunir ici évite de
            // faire chercher : c'est la page où l'on vient quand une
            // application demande « votre clé ».
            'rssKey' => $this->rssKeys->rssKey($userId),
            // QR code de connexion de l'application : affiché une seule fois,
            // juste après sa création, sous forme de SVG généré ici.
            'mobileQr' => $this->qrSvg(),
            'mobileQrMinutes' => intdiv(MobileQrLoginService::TTL_SECONDS, 60),
            'siteUrl' => $this->publicUrl(),
        ])->withHeaders(['Cache-Control' => 'private, no-store']);
    }

    /** Régénère la clé d'announce. Exige le mot de passe actuel. */
    /**
     * Remplace la clé de flux RSS.
     *
     * Le mot de passe est exigé comme pour la clé d'annonce : les deux gestes
     * coupent quelque chose — des torrents en cours d'un côté, le flux d'un
     * agrégateur de l'autre — et rien ne justifie que l'un soit plus facile à
     * déclencher par mégarde que l'autre.
     */
    public function regenerateRssKey(Request $request): Response
    {
        $data = $this->validate($request, ['current_password' => 'required|string|max:255']);

        try {
            $this->account->assertPassword($this->userId(), (string) $data['current_password']);
        } catch (ForbiddenException $refus) {
            $this->flash('danger', $refus->getMessage());

            return $this->redirect('/parametres/acces');
        }

        $this->rssKeys->regenerateRssKey($this->userId());

        $this->flash('warning', 'Clé RSS régénérée. Mettez à jour votre agrégateur.');

        return $this->redirect('/parametres/acces');
    }

    /**
     * Crée un QR code de connexion pour l'application mobile.
     *
     * Le mot de passe est redemandé : le QR code ouvre une session, il ne doit
     * pas pouvoir être obtenu d'un simple coup d'œil sur un navigateur resté
     * ouvert.
     */
    public function createMobileQr(Request $request): Response
    {
        $data = $this->validate($request, ['password' => 'required|string|max:255']);
        $code = (string) $data['password'];
        $cle = 'qr-mobile:secret:' . $this->userId();

        // Le mot de passe est redemandé : on ne le laisse pas deviner
        // depuis une session de navigateur restée ouverte. Après 5 essais
        // faux, la session est fermée.
        if ($this->limiter?->tooManyAttempts($cle, self::QR_MAX_ATTEMPTS)) {
            $this->auth->logout();

            return $this->redirect('/connexion');
        }

        if ($this->mobileQr === null || !$this->auth->verifyPassword($this->userId(), $code)) {
            $essais = $this->limiter?->hit($cle, 900) ?? 0;

            if ($essais >= self::QR_MAX_ATTEMPTS) {
                $this->auth->logout();

                return $this->redirect('/connexion');
            }

            $this->flash('danger', 'Mot de passe incorrect.');

            return $this->redirect('/parametres/acces#qr-mobile');
        }

        $this->limiter?->clear($cle);

        $this->session->flash(self::QR_KEY, $this->mobileQr->issue($this->userId()));

        return $this->redirect('/parametres/acces#qr-mobile');
    }

    private function qrSvg(): ?string
    {
        $code = $this->session->getFlash(self::QR_KEY);

        return is_string($code) ? QrCode::svg($code, 260) : null;
    }

    public function regeneratePasskey(Request $request): Response
    {
        $data = $this->validate($request, ['current_password' => 'required|string|max:255']);

        try {
            $this->account->regeneratePasskey($this->userId(), (string) $data['current_password']);
        } catch (ForbiddenException $refus) {
            $this->flash('danger', $refus->getMessage());

            return $this->redirect('/parametres/acces');
        }

        $this->flash('warning', 'Clé régénérée. Mettez à jour vos clients torrent.');

        return $this->redirect('/parametres/acces');
    }

    public function createToken(Request $request): Response
    {
        $data = $this->validate($request, [
            'name' => 'required|string|max:60',
        ], [
            'name.required' => 'Donnez un nom à ce jeton pour le reconnaître plus tard.',
        ]);

        try {
            // Une case par portée : rien n'est accordé sans être coché.
            $scopes = $request->all()['scopes'] ?? [];
            $token = $this->tokens->create(
                $this->userId(),
                (string) $data['name'],
                is_array($scopes) ? array_values($scopes) : [],
            );
        } catch (ForbiddenException $refus) {
            $this->flash('danger', $refus->getMessage());

            return $this->redirect('/parametres/acces');
        }

        $this->session->flash(self::TOKEN_KEY, $token['token']);
        $this->flash('success', 'Jeton API créé.');

        return $this->redirect('/parametres/acces');
    }

    /**
     * Accorde ou retire à un jeton existant le droit de publier.
     */
    public function toggleUploadScope(Request $request): Response
    {
        $accorder = $request->string('upload') === '1';

        try {
            $this->tokens->setScope(
                (int) $request->route('id'),
                $this->userId(),
                ApiTokenService::SCOPE_UPLOAD,
                $accorder,
            );
            $this->flash('success', $accorder
                ? 'Ce jeton peut maintenant publier des torrents.'
                : 'Ce jeton ne peut plus publier de torrents.');
        } catch (ForbiddenException $refus) {
            $this->flash('danger', $refus->getMessage());
        }

        return $this->redirect('/parametres/acces');
    }

    /**
     * Accorde ou retire à un jeton le droit d'ouvrir le site dans Veldra Upload.
     */
    public function toggleSiteScope(Request $request): Response
    {
        $accorder = $request->string('site') === '1';

        try {
            $this->tokens->setScope(
                (int) $request->route('id'),
                $this->userId(),
                ApiTokenService::SCOPE_SITE,
                $accorder,
            );
            $this->flash('success', $accorder
                ? 'Veldra Upload pourra ouvrir le site avec ce jeton.'
                : 'Ce jeton ne peut plus ouvrir le site.');
        } catch (ForbiddenException $refus) {
            $this->flash('danger', $refus->getMessage());
        }

        return $this->redirect('/parametres/acces');
    }

    public function revokeToken(Request $request): Response
    {
        try {
            $this->tokens->revoke((int) $request->route('id'), $this->userId());
            $this->flash('success', 'Jeton révoqué.');
        } catch (ForbiddenException $refus) {
            $this->flash('danger', $refus->getMessage());
        }

        return $this->redirect('/parametres/acces');
    }

    private function userId(): int
    {
        return $this->auth->id() ?? throw new ForbiddenException();
    }

    /**
     * Adresse publique du site : jamais une IP (voir PublicUrl).
     */
    private function publicUrl(): string
    {
        return ($this->publicUrlService ?? new PublicUrl($this->config))->base();
    }
}
