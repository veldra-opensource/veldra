<?php

declare(strict_types=1);

namespace AtlasTorrent\Middleware;

use AtlasTorrent\Core\Exceptions\HttpException;
use AtlasTorrent\Core\Http\Middleware;
use AtlasTorrent\Core\Http\Request;
use AtlasTorrent\Core\Http\Response;
use AtlasTorrent\Core\Http\RedirectResponse;
use AtlasTorrent\Core\Security\Csrf;
use AtlasTorrent\Core\Session\SessionStore;
use Closure;

/**
 * Vérifie le jeton CSRF sur toute requête mutante.
 *
 * La vérification est centralisée ici plutôt que laissée aux contrôleurs :
 * un oubli deviendrait sinon une faille silencieuse (SECURITY.md).
 */
final class VerifyCsrfToken implements Middleware
{
    /** Verbes considérés comme sûrs (RFC 9110) et donc exemptés. */
    private const SAFE_METHODS = ['GET', 'HEAD', 'OPTIONS'];

    /**
     * URI exemptées. À n'utiliser que pour des points d'entrée authentifiés
     * autrement — l'API interne du tracker, par exemple, qui s'authentifie par
     * clé serveur à serveur.
     *
     * @var array<int, string>
     */
    private const EXCLUDED = [
        '/api/internal/*',
        // Application mobile : authentifiée par `Authorization: Bearer`, jamais
        // par le cookie — une page tierce ne peut ni lire ni fixer cet en-tête.
        // La connexion n'agit sur aucune session existante.
        '/api/mobile/*',
        // Webhook Stripe : appelé serveur à serveur, authentifié par la
        // signature du corps (StripeClient), jamais par un jeton de session.
        '/webhooks/stripe',
        // Vidage des caches après déploiement : appelé serveur à serveur,
        // authentifié par jeton (Authorization: Bearer), jamais par session.
        '/deploy-clear',
        // Échange d'un code d'autorisation d'application : n'agit sur aucune
        // session, la preuve est le code à usage unique et le secret PKCE.
        '/api/v1/application/jeton',
        // Ouverture du site par Veldra Upload : la preuve est un code à usage
        // unique obtenu par jeton, et l'en-tête X-Veldra-Upload, qu'aucun
        // formulaire ne peut poser (AppAuthorizationController::openSession).
        '/application/ouvrir-session',
        // Demande de ce code : authentifiée par jeton (Authorization: Bearer).
        '/api/v1/application/session-site',
    ];

    /** Formulaire où l'échec enferme : sans connexion, pas de seconde chance. */
    private const LOGIN_PATH = '/connexion';

    public function __construct(
        private readonly Csrf $csrf,
        // Facultatif : le jeu de tests construit ce middleware seul, et le
        // message de secours ne vaut pas qu'on l'y oblige.
        private readonly ?SessionStore $session = null,
    ) {
    }

    public function handle(Request $request, Closure $next): Response
    {
        if ($this->shouldVerify($request) && !$this->csrf->isValid($this->tokenFrom($request))) {
            // 419 plutôt que 403 : la cause la plus fréquente est une session
            // expirée, pas une attaque. Le message doit rester actionnable.
            $message = $this->csrf->missing()
                // Aucun jeton en session : ce n'est pas une page trop vieille,
                // c'est le cookie de session qui n'est jamais revenu. Recharger
                // n'y changera rien, et c'est pourtant ce qu'on conseillait —
                // d'où des membres tournant en rond sur la page de connexion.
                ? 'Votre navigateur n’a pas renvoyé son cookie de session. Autorisez les cookies pour ce site, '
                    . 'puis réessayez. Si vous êtes passé par un lien d’une application (Facebook, Messenger), '
                    . 'ouvrez plutôt veldra.cc dans votre navigateur habituel.'
                : 'Votre session a expiré. Rechargez la page et réessayez.';

            // Sur la connexion, renvoyer vers un formulaire neuf plutôt que
            // vers une page d'erreur : le jeton y est régénéré, et le membre
            // réessaie dans la foulée au lieu de revenir en arrière.
            if ($request->path() === self::LOGIN_PATH && !$request->expectsJson()) {
                if ($this->csrf->missing()) {
                    // Le message ne peut pas voyager en session : c'est
                    // justement la session qui n'arrive pas. Il passe donc par
                    // l'adresse, et n'apprend rien à personne.
                    return new RedirectResponse(self::LOGIN_PATH . '?cookies=bloques');
                }

                $this->session?->flash('danger', $message);

                return new RedirectResponse(self::LOGIN_PATH);
            }

            throw new HttpException(419, $message);
        }

        return $next($request);
    }

    private function shouldVerify(Request $request): bool
    {
        // Cette route exige un jeton Bearer, jamais la session du navigateur.
        if ($request->isMethod('POST') && in_array($request->path(), ['/api/v1/torrents', '/api/v1/torrents/en-attente'], true)) {
            return false;
        }

        if (in_array($request->method(), self::SAFE_METHODS, true)) {
            return false;
        }

        foreach (self::EXCLUDED as $pattern) {
            if (fnmatch($pattern, $request->path())) {
                return false;
            }
        }

        return true;
    }

    private function tokenFrom(Request $request): ?string
    {
        $token = $request->input(Csrf::FIELD);

        if (is_string($token) && $token !== '') {
            return $token;
        }

        return $request->header(Csrf::HEADER);
    }
}
