<?php

declare(strict_types=1);

namespace AtlasTorrent\Middleware;

use AtlasTorrent\Core\Config;
use AtlasTorrent\Core\Http\Middleware;
use AtlasTorrent\Core\Http\Request;
use AtlasTorrent\Core\Http\Response;
use Closure;

/**
 * Applique les en-têtes de sécurité HTTP (SECURITY.md).
 *
 * La CSP interdit tout script et style inline, ce qui rend l'interdiction de
 * CSS/JS inline vérifiable par le navigateur et non seulement par la revue.
 */
final class SecurityHeaders implements Middleware
{
    public function __construct(private readonly Config $config)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        /** @var array<string, string> $headers */
        $headers = (array) $this->config->get('security.headers', []);

        // HSTS n'a de sens qu'en HTTPS, et l'envoyer en clair est ignoré au
        // mieux, trompeur au pire en développement local.
        //
        // Derrière un proxy — Cloudflare, puis Nginx — la requête arrive au
        // PHP sans marque de chiffrement : $_SERVER['HTTPS'] est vide et
        // l'en-tête était retiré de toutes les réponses, alors que le site
        // n'est servi qu'en HTTPS. L'adresse configurée du site tranche, et
        // elle, personne ne peut la falsifier depuis l'extérieur — contrairement
        // à un en-tête X-Forwarded-Proto.
        if (!$request->isSecure() && !$this->siteEnHttps()) {
            unset($headers['Strict-Transport-Security']);
        }

        /** @var array<int, string> $csp */
        $csp = (array) $this->config->get('security.csp', []);

        if ($csp !== []) {
            $headers['Content-Security-Policy'] = implode('; ', $csp);
        }

        return $next($request)->withHeaders($headers);
    }

    /** L'adresse publique du site est-elle en HTTPS ? */
    private function siteEnHttps(): bool
    {
        return str_starts_with(strtolower((string) $this->config->get('app.url', '')), 'https://');
    }
}
