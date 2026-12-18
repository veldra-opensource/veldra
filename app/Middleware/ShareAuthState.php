<?php

declare(strict_types=1);

namespace AtlasTorrent\Middleware;

use AtlasTorrent\Core\Http\Middleware;
use AtlasTorrent\Core\Http\Request;
use AtlasTorrent\Core\Http\Response;
use AtlasTorrent\Core\View\View;
use AtlasTorrent\Services\AuthService;
use AtlasTorrent\Services\PermissionService;
use AtlasTorrent\Repositories\SettingRepository;
use AtlasTorrent\Services\PreferenceService;
use AtlasTorrent\Services\TrackerStatusService;
use Closure;

/**
 * Met l'état d'authentification à disposition de toutes les vues.
 *
 * Les vues reçoivent l'utilisateur courant et un test de permission, ce qui
 * leur évite d'appeler un service elles-mêmes — une vue affiche, elle
 * n'interroge pas (CLAUDE.md).
 *
 * Masquer un élément d'interface reste un confort : l'autorisation réelle est
 * toujours vérifiée côté serveur, par middleware ou par service.
 */
final class ShareAuthState implements Middleware
{
    public function __construct(
        private readonly AuthService $auth,
        private readonly PermissionService $permissions,
        private readonly PreferenceService $preferences,
        private readonly SettingRepository $settings,
        private readonly View $view,
        private readonly TrackerStatusService $trackerStatus,
    ) {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $user = $this->auth->user();
        $userId = $user?->id;

        $this->view->share('currentUser', $user);
        // Dernier état connu seulement : le rendu n'attend jamais le tracker.
        $this->view->share('trackerStatus', $user === null ? null : $this->trackerStatus->cached());

        // Identité du site : réglable à chaud depuis l'administration. Sans ce
        // partage, les deux réglages existaient sans que rien ne les lise.
        $nom = trim((string) ($this->settings->value('site.name') ?? ''));
        $this->view->share('siteName', $nom !== '' ? $nom : 'Veldra');
        $this->view->share('siteTagline', trim((string) ($this->settings->value('site.tagline') ?? '')));
        $this->view->share('can', fn (string $permission): bool => $this->permissions->has($userId, $permission));

        // Préférences d'affichage : appliquées côté serveur sur l'élément
        // racine, pour éviter le clignotement d'un thème corrigé après coup
        // par le navigateur.
        // Raccourci « Jeux » : décidé en administration, lu par la barre
        // latérale. Une vue ne va pas chercher un réglage elle-même.
        $this->view->share('gamesLink', $this->settings->boolean('site.games_link', true));

        // Bouton « Donation » du menu de compte : masquable comme la Boutique
        // et les Jeux, désactivé par défaut tant que l'administration n'a rien
        // configuré (voir la migration 0089).
        $this->view->share('donationEnabled', $this->settings->boolean('donation.enabled', false));

        $this->view->share('displayPreferences', $userId === null ? [] : [
            'theme' => $this->preferences->get($userId, 'display.theme'),
            'compact' => $this->preferences->enabled($userId, 'display.compact'),
            'reduceMotion' => $this->preferences->enabled($userId, 'display.reduce_motion'),
            // Le menu de thème pilote désormais tout l'affichage : il lui faut
            // les valeurs courantes, pas seulement celles posées sur la racine.
            'torrentView' => $this->preferences->get($userId, 'display.torrent_view'),
            'homeExclusiveView' => $this->preferences->get($userId, 'display.home_exclusive_view'),
            'homeLatestView' => $this->preferences->get($userId, 'display.home_latest_view'),
            'hideAdult' => $this->preferences->enabled($userId, 'display.hide_adult'),
            'showChat' => $this->preferences->enabled($userId, 'display.show_chat'),
            'chatAlerts' => $this->preferences->enabled($userId, 'display.chat_alerts'),
            'listCovers' => $this->preferences->enabled($userId, 'display.list_covers'),
            'chatSize' => $this->preferences->get($userId, 'display.chat_size'),
        ]);


        return $next($request);
    }
}
