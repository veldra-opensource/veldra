<?php

declare(strict_types=1);

namespace AtlasTorrent\Tasks;

use AtlasTorrent\Core\Config;
use AtlasTorrent\Core\Scheduler\Task;
use AtlasTorrent\Core\Session\SessionFiles;
use AtlasTorrent\Repositories\AppAuthorizationRepository;
use AtlasTorrent\Repositories\AppSiteLoginRepository;
use AtlasTorrent\Repositories\MobileQrLoginRepository;
use AtlasTorrent\Repositories\WebLoginRepository;
use AtlasTorrent\Repositories\MobileSessionRepository;

/**
 * Supprime les sessions expirées du stockage.
 *
 * Le répertoire des sessions grossit sans nettoyage : chaque visite y écrit un
 * fichier, et le ramasse-miettes de PHP est probabiliste — souvent désactivé
 * sur les distributions, qui comptent sur une tâche planifiée pour le faire.
 * Ici, c'est celle-ci.
 */
final class SessionPurgeTask implements Task
{
    public function __construct(
        private readonly SessionFiles $sessions,
        private readonly Config $config,
        private readonly MobileSessionRepository $mobileSessions,
        private readonly ?MobileQrLoginRepository $mobileQr = null,
        private readonly ?AppAuthorizationRepository $appAuthorizations = null,
        private readonly ?AppSiteLoginRepository $appSiteLogins = null,
        private readonly ?WebLoginRepository $webLogins = null,
    ) {
    }

    public function name(): string
    {
        return 'session-purge';
    }

    public function interval(): int
    {
        return 360;
    }

    public function run(): string
    {
        // Les sessions sont des fichiers : cette tâche vidait une table
        // `sessions` qu'aucune ligne de code n'alimente, et annonçait donc
        // « 0 session purgée » à chaque passage depuis toujours.
        $purgees = $this->sessions->purgeExpired(
            (int) $this->config->get('session.lifetime', 7200),
        );

        // Sessions de l'application mobile expirées ou révoquées : la ligne
        // n'a plus d'usage, on ne garde pas trace de l'appareil.
        $mobiles = $this->mobileSessions->purge();
        $this->mobileQr?->purge();
        // Codes d'autorisation d'application périmés (Veldra Upload).
        $this->appAuthorizations?->purge();
        $this->appSiteLogins?->purge();
        $this->webLogins?->purge();

        return sprintf('%d session(s) purgée(s), %d session(s) mobile(s)', $purgees, $mobiles);
    }
}
