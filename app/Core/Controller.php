<?php

declare(strict_types=1);

namespace AtlasTorrent\Core;

use AtlasTorrent\Core\Http\JsonResponse;
use AtlasTorrent\Core\Http\RedirectResponse;
use AtlasTorrent\Core\Http\Request;
use AtlasTorrent\Core\Http\Response;
use AtlasTorrent\Core\Session\SessionStore;
use AtlasTorrent\Core\Validation\Validator;
use AtlasTorrent\Core\View\View;

/**
 * Contrôleur de base.
 *
 * Un contrôleur orchestre : il valide l'entrée, délègue à un service et choisit
 * une réponse. Il ne contient ni SQL, ni logique métier, ni HTML (CLAUDE.md).
 */
abstract class Controller
{
    public function __construct(
        protected readonly View $view,
        protected readonly SessionStore $session,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    protected function render(string $template, array $data = [], int $status = 200): Response
    {
        return Response::html($this->view->render($template, $data), $status);
    }

    protected function json(mixed $data, int $status = 200): JsonResponse
    {
        return new JsonResponse($data, $status);
    }

    protected function redirect(string $location, int $status = 302): RedirectResponse
    {
        return new RedirectResponse($location, $status);
    }

    /**
     * Redirige vers la page précédente, ou vers un repli si elle est inconnue.
     *
     * Ne suit jamais un Referer externe : cela ouvrirait une redirection ouverte.
     */
    protected function back(Request $request, string $fallback = '/'): RedirectResponse
    {
        $referer = $request->header('Referer');

        if ($referer !== null) {
            $path = parse_url($referer, PHP_URL_PATH);
            $host = parse_url($referer, PHP_URL_HOST);

            if (is_string($path) && ($host === null || $host === parse_url((string) $request->header('Host'), PHP_URL_HOST))) {
                return $this->redirect($path);
            }
        }

        return $this->redirect($fallback);
    }

    /**
     * Retour à une liste en gardant sa page et ses filtres.
     *
     * `back()` ne garde que le chemin et ramène à la page 1 ; ici, quand
     * l'action part bien de cette liste, la requête (`?page=3&seed=seed`) est
     * conservée. Le chemin est fixé par l'appelant : un Referer d'ailleurs, ou
     * absent, ramène simplement à la liste.
     */
    protected function backToList(Request $request, string $listPath): RedirectResponse
    {
        $referer = $request->header('Referer');

        if ($referer !== null && parse_url($referer, PHP_URL_PATH) === $listPath) {
            $host = parse_url($referer, PHP_URL_HOST);
            $query = parse_url($referer, PHP_URL_QUERY);

            // L'en-tête Host est un nom nu (« veldra.cc », parfois avec un port), pas une URL.
            $propre = strtolower((string) preg_replace('/:\d+$/', '', (string) $request->header('Host')));
            $memeSite = $host === null || strtolower((string) $host) === $propre;

            if ($memeSite && is_string($query) && $query !== '') {
                return $this->redirect($listPath . '?' . $query);
            }
        }

        return $this->redirect($listPath);
    }

    /**
     * Valide les entrées de la requête et retourne les données propres.
     *
     * @param array<string, string> $rules
     * @param array<string, string> $messages
     * @return array<string, mixed>
     */
    protected function validate(Request $request, array $rules, array $messages = []): array
    {
        return Validator::make($request->all(), $rules, $messages)->validate();
    }

    /**
     * Message flash à afficher après redirection (toast, UI.md).
     */
    protected function flash(string $type, string $message): void
    {
        $this->session->flash('alert', ['type' => $type, 'message' => $message]);
    }
}
