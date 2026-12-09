<?php

declare(strict_types=1);

namespace AtlasTorrent\Controllers\Auth;

use AtlasTorrent\Core\Controller;
use AtlasTorrent\Core\Http\Request;
use AtlasTorrent\Core\Http\Response;
use AtlasTorrent\Core\Session\SessionStore;
use AtlasTorrent\Core\View\View;
use AtlasTorrent\Services\Auth\IntendedDestination;
use AtlasTorrent\Services\AuthService;
use AtlasTorrent\Services\Staff\MaintenanceService;
use AtlasTorrent\Services\PermissionService;
use AtlasTorrent\Services\PhoneLoginService;
use AtlasTorrent\Support\QrCode;

/**
 * Connexion au site en confirmant sur son téléphone.
 *
 * Le code de la demande ne quitte jamais la session du navigateur qui l'a
 * affiché : le sonder (`etat`) n'a de sens que depuis cette session.
 */
final class PhoneLoginController extends Controller
{
    private const SESSION_KEY = 'phone_login_code';

    public function __construct(
        View $view,
        SessionStore $session,
        private readonly AuthService $auth,
        private readonly PhoneLoginService $phoneLogin,
        private readonly MaintenanceService $maintenance,
        private readonly PermissionService $permissions,
        private readonly IntendedDestination $intended,
    ) {
        parent::__construct($view, $session);
    }

    public function show(Request $request): Response
    {
        $code = $this->session->get(self::SESSION_KEY);

        // Une page rechargée garde sa demande tant qu'elle est valable ; sans
        // quoi chaque affichage créerait une ligne en base.
        if (!is_string($code) || $this->phoneLogin->status($code) !== 'pending') {
            $code = $this->phoneLogin->start();
            $this->session->put(self::SESSION_KEY, $code);
        }

        return $this->render('auth.phone-login', [
            'title' => 'Connexion avec le téléphone',
            'qr' => QrCode::svg($code, 260),
            'minutes' => intdiv(PhoneLoginService::TTL_SECONDS, 60),
            'number' => $this->phoneLogin->numberRequired() ? $this->phoneLogin->number($code) : null,
        ])->withHeaders(['Cache-Control' => 'private, no-store']);
    }

    /** Sondé par le navigateur : ouvre la session dès que le téléphone a approuvé. */
    public function status(Request $request): Response
    {
        $code = $this->session->get(self::SESSION_KEY);
        $statut = is_string($code) ? $this->phoneLogin->status($code) : 'gone';

        if ($statut !== 'approved') {
            return $this->json(['status' => $statut])->withHeaders(['Cache-Control' => 'no-store']);
        }

        $userId = $this->phoneLogin->consume((string) $code);
        $this->session->forget(self::SESSION_KEY);

        if ($userId === null) {
            return $this->json(['status' => 'gone']);
        }

        // Mêmes refus que la connexion par mot de passe : la maintenance ne
        // laisse entrer que ceux qui peuvent la lever.
        if ($this->maintenance->isMaintenance() && !$this->permissions->has($userId, 'admin.access')) {
            return $this->json(['status' => 'maintenance']);
        }

        $this->auth->login($userId);

        // Même destination que la connexion par mot de passe : le lien suivi
        // avant d'être renvoyé ici mène toujours quelque part.
        return $this->json(['status' => 'ok', 'redirect' => $this->intended->take()]);
    }
}
