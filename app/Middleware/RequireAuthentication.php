<?php

declare(strict_types=1);

namespace AtlasTorrent\Middleware;

use AtlasTorrent\Core\Http\JsonResponse;
use AtlasTorrent\Core\Http\Middleware;
use AtlasTorrent\Core\Http\RedirectResponse;
use AtlasTorrent\Core\Http\Request;
use AtlasTorrent\Core\Http\Response;
use AtlasTorrent\Core\Session\SessionStore;
use AtlasTorrent\Services\AuthService;
use Closure;

/**
 * Ferme le site aux visiteurs non connectés.
 *
 * Veldra est un tracker privé : rien n'est visible sans compte, pas même
 * la page d'accueil. Un visiteur est renvoyé vers la connexion, d'où il peut
 * rejoindre l'inscription.
 *
 * Le verrou est global et fonctionne par liste blanche : une nouvelle route est
 * protégée par défaut, sans rien avoir à déclarer. L'inverse — protéger route
 * par route — transforme le moindre oubli en fuite.
 */
final class RequireAuthentication implements Middleware
{
    /**
     * Seuls chemins atteignables sans compte.
     *
     * Volontairement courte, et limitée à ce qui permet d'obtenir un compte —
     * ou de reprendre le sien. Les pages de récupération en font partie par
     * nécessité : quelqu'un qui ne peut plus se connecter ne peut pas non plus
     * atteindre une page qui exige d'être connecté.
     *
     * Aucune ne divulgue quoi que ce soit : elles exigent toutes une preuve, et
     * ne distinguent jamais un pseudo inconnu d'une preuve fausse.
     *
     * @var array<int, string>
     */
    private const PUBLIC_PATHS = [
        '/connexion',
        '/connexion/telephone',
        '/connexion/telephone/etat',
        '/inscription',
        '/inscription/codes-de-recuperation',
        '/compte-inaccessible',
        '/mot-de-passe-oublie',
        '/contacter-le-staff',

        // Veldra Upload ouvre ici la session de son navigateur intégré, avec
        // un code à usage unique : on n'est pas encore connecté en arrivant.
        '/application/ouvrir-session',

        // L'aide DNS sert précisément à qui n'arrive pas à joindre le site :
        // exiger une connexion pour la lire la rendrait inutile au moment où
        // elle est nécessaire. Elle ne décrit que des résolveurs publics
        // tiers, et ne divulgue rien du site — contrairement aux autres
        // sections du wiki, qui restent derrière la connexion.
        '/wiki/dns',
    ];

    /**
     * Points d'entrée authentifiés autrement que par session.
     *
     * L'API interne du tracker s'authentifie par clé serveur à serveur
     * (TRACKER_ENGINE.md), et l'API publique v1 par jeton personnel : ni l'une
     * ni l'autre ne doit être redirigée vers un formulaire de connexion.
     *
     * L'exemption ne les ouvre pas — chacune pose sa propre exigence, par
     * `AuthenticateApiToken` pour la v1. Elle dit seulement que la session
     * n'est pas la preuve attendue ici.
     *
     * @var array<int, string>
     */
    private const EXEMPT_PREFIXES = [
        '/api/internal/',
        '/api/v1/',
        // Application mobile : jeton de session mobile (AuthenticateMobileSession),
        // la connexion elle-même exigeant les trois facteurs.
        '/api/mobile/',
        // Le flux RSS porte sa propre clé dans l'URL : un agrégateur ne peut
        // ni ouvrir de session ni suivre une redirection vers un formulaire.
        '/rss/',
        // Webhook Stripe : Stripe n'a ni session ni compte sur le site.
        '/webhooks/',
        // Vidage des caches après déploiement : appelé par GitHub Actions,
        // authentifié par jeton (Authorization: Bearer), jamais par session.
        '/deploy-clear',
    ];

    public function __construct(
        private readonly AuthService $auth,
        private readonly SessionStore $session,
    ) {
    }

    public function handle(Request $request, Closure $next): Response
    {
        if ($this->auth->check() || $this->isPublic($request->path())) {
            return $next($request);
        }

        // Une requête d'API reçoit un statut, pas une redirection : un client
        // qui attend du JSON ne sait pas suivre un formulaire de connexion.
        if ($request->expectsJson()) {
            return new JsonResponse(['message' => 'Authentification requise.'], 401);
        }

        // Mémorise la destination pour y revenir une fois connecté. Seul le
        // chemin est conservé : une URL absolue permettrait de rediriger vers
        // un site tiers après authentification.
        //
        // En session et non en flash : un flash ne survit qu'à une requête, et
        // il en faut deux — l'affichage du formulaire, puis son envoi. La
        // destination était donc systématiquement perdue, et tout le monde
        // atterrissait sur l'accueil après s'être connecté, quelle que soit la
        // page demandée. Elle est effacée dès qu'elle a servi.
        if ($request->isMethod('GET')) {
            $this->session->put('intended', $request->path());
        }

        return new RedirectResponse('/connexion');
    }

    private function isPublic(string $path): bool
    {
        if (in_array($path, self::PUBLIC_PATHS, true)) {
            return true;
        }

        foreach (self::EXEMPT_PREFIXES as $prefix) {
            if (str_starts_with($path, $prefix)) {
                return true;
            }
        }

        return false;
    }
}
