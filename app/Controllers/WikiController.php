<?php

declare(strict_types=1);

namespace AtlasTorrent\Controllers;

use AtlasTorrent\Services\PublicUrl;
use AtlasTorrent\Core\Config;
use AtlasTorrent\Core\Controller;
use AtlasTorrent\Core\Exceptions\NotFoundException;
use AtlasTorrent\Core\Http\Request;
use AtlasTorrent\Core\Http\Response;
use AtlasTorrent\Core\Session\SessionStore;
use AtlasTorrent\Core\View\View;
use AtlasTorrent\Services\AuthService;
use AtlasTorrent\Services\Wiki\ApiClientCatalog;
use AtlasTorrent\Services\Wiki\DnsCatalog;
use AtlasTorrent\Services\Wiki\DnsScriptBuilder;
use AtlasTorrent\Services\Wiki\JackettDefinition;
use AtlasTorrent\Services\Wiki\OpenSourceCatalog;
use AtlasTorrent\Services\Wiki\WikiFacts;

/**
 * Wiki : la documentation destinée aux membres.
 *
 * Une section par page, avec sa propre URL : un lien vers « Aide API » reste
 * partageable, et le sommaire latéral ne dépend pas de JavaScript pour que la
 * navigation fonctionne partout.
 *
 * Les sections sont décrites par des données — en ajouter une se fait en une
 * entrée et une vue, sans toucher au reste.
 */
final class WikiController extends Controller
{
    /**
     * Sections du wiki, dans l'ordre du sommaire.
     *
     * @var array<string, array{title: string, intro: string, icon: string}>
     */
    /**
     * Sections lisibles sans compte.
     *
     * L'aide DNS s'adresse à qui n'arrive pas à joindre le site ; les autres
     * décrivent la politique interne et n'ont pas à être exposées. Le sommaire
     * d'un visiteur ne montre donc qu'elle : lui aligner huit liens qui
     * renvoient tous vers la connexion ne l'aiderait pas.
     *
     * @var array<int, string>
     */
    private const PUBLIC_SECTIONS = ['dns'];

    private const SECTIONS = [
        'demarrage' => [
            'title' => 'Ratio et Hit & Run',
            'intro' => 'Ce que le site attend de vous après un téléchargement, '
                . 'et comment ne jamais se faire surprendre.',
            'icon' => 'clock',
        ],
        'publier' => [
            'title' => 'Publier un torrent',
            'intro' => 'Nommage, catégorie, captures, NFO : ce qui fait passer '
                . 'une publication en validation.',
            'icon' => 'upload',
        ],
        'veldra-upload' => [
            'title' => 'Tutoriel Veldra Upload',
            'intro' => 'Publier pas à pas avec l\'application officielle, '
                . 'de l\'installation au seed.',
            'icon' => 'upload',
        ],
        'bonus' => [
            'title' => 'Points bonus',
            'intro' => 'Comment on en gagne, et ce qu\'ils permettent d\'obtenir.',
            'icon' => 'coins',
        ],
        'confiance' => [
            'title' => 'Confiance et sanctions',
            'intro' => 'Le score de confiance, les six niveaux de restriction, '
                . 'et la voie de retour.',
            'icon' => 'shield',
        ],
        'securite' => [
            'title' => 'Sécurité du compte',
            'intro' => 'Code secret, codes de récupération, jetons, passkey : '
                . 'ce que vous détenez et ce qui vaut votre compte.',
            'icon' => 'lock',
        ],
        'vie-privee' => [
            'title' => 'Vie privée',
            'intro' => 'Ce que le site enregistre, et surtout ce qu\'il n\'enregistre pas.',
            'icon' => 'user',
        ],
        'dns' => [
            'title' => 'Aide DNS',
            'intro' => 'Changer le résolveur DNS de votre machine, avec un script '
                . 'à copier pour chaque système.',
            'icon' => 'wrench',
        ],
        'api' => [
            'title' => 'Aide API',
            'intro' => 'Brancher Radarr, Sonarr ou votre propre outil sur le '
                . 'catalogue, avec un jeton personnel.',
            'icon' => 'share',
        ],
        'depannage' => [
            'title' => 'Ça ne marche pas',
            'intro' => 'Les pannes courantes et ce qu\'il faut vérifier, dans l\'ordre.',
            'icon' => 'help',
        ],
        'open-source' => [
            'title' => 'Open source',
            'intro' => 'Le code du site, de l\'application mobile et de l\'application PC : '
                . 'tout est public, libre et vérifiable.',
            'icon' => 'code',
        ],
    ];

    public function __construct(
        View $view,
        SessionStore $session,
        private readonly AuthService $auth,
        private readonly Config $config,
        private readonly WikiFacts $facts,
        private readonly ?PublicUrl $publicUrlService = null,
    ) {
        parent::__construct($view, $session);
    }

    /**
     * Racine du wiki : ouvre la première section plutôt qu'un sommaire vide.
     */
    public function index(): Response
    {
        return $this->redirect('/wiki/' . array_key_first($this->visibleSections()));
    }

    /**
     * Sections que l'appelant a le droit de voir.
     *
     * @return array<string, array{title: string, intro: string, icon: string}>
     */
    private function visibleSections(): array
    {
        if ($this->auth->check()) {
            return self::SECTIONS;
        }

        return array_intersect_key(
            self::SECTIONS,
            array_flip(self::PUBLIC_SECTIONS),
        );
    }

    public function show(Request $request): Response
    {
        $section = (string) $request->route('section');

        if (!isset(self::SECTIONS[$section])) {
            throw new NotFoundException('Cette page du wiki n’existe pas.');
        }

        return $this->render('wiki.' . $section, [
            'title' => self::SECTIONS[$section]['title'],
            'active' => 'wiki',
            'section' => $section,
            'sections' => $this->visibleSections(),
            'heading' => self::SECTIONS[$section]['title'],
            'intro' => self::SECTIONS[$section]['intro'],
        ] + $this->sectionData($section));
    }

    /**
     * Définition Cardigann pour Jackett, générée avec l'adresse du site.
     *
     * Le fichier est public : il ne contient que l'URL du site et le chemin de
     * l'API, rien qui dépende d'un compte. Le jeton personnel est saisi par
     * l'utilisateur dans Jackett, jamais embarqué ici.
     */
    public function jackettDefinition(): Response
    {
        $baseUrl = $this->publicUrl();

        return new Response(
            JackettDefinition::render($baseUrl),
            200,
            [
                'Content-Type' => 'text/yaml; charset=utf-8',
                'Content-Disposition' => 'attachment; filename="veldra-jackett.yml"',
            ],
        );
    }

    /**
     * Données propres à une section.
     *
     * @return array<string, mixed>
     */
    private function sectionData(string $section): array
    {
        $baseUrl = $this->publicUrl();

        return match ($section) {
            'demarrage' => ['facts' => $this->facts->ratio()],
            'bonus' => [
                'facts' => $this->facts->economy(),
                'badges' => $this->facts->badgeRewards(),
            ],
            'confiance' => [
                'facts' => $this->facts->ratio(),
                'levels' => $this->facts->restrictionLevels(),
            ],
            'securite' => ['facts' => $this->facts->security()],
            'dns' => [
                'providers' => array_map(
                    static fn (array $provider): array => $provider + [
                        'scripts' => DnsScriptBuilder::forProvider($provider),
                    ],
                    DnsCatalog::providers(),
                ),
                'defaultProvider' => DnsCatalog::defaultId(),
            ],
            'api' => [
                'baseUrl' => $baseUrl,
                'siteName' => (string) $this->config->get('app.name', 'Veldra'),
                'clients' => ApiClientCatalog::all($baseUrl),
                'defaultClient' => ApiClientCatalog::defaultId(),
                'categories' => ApiClientCatalog::categories(),
            ],
            'open-source' => [
                'projects' => OpenSourceCatalog::projects(),
                'defaultProject' => OpenSourceCatalog::defaultId(),
                'githubAccount' => OpenSourceCatalog::GITHUB_ACCOUNT,
                'license' => OpenSourceCatalog::LICENSE,
                'securityUrl' => OpenSourceCatalog::securityUrl(),
            ],
            default => [],
        };
    }

    /**
     * Adresse publique du site : jamais une IP (voir PublicUrl).
     */
    private function publicUrl(): string
    {
        return ($this->publicUrlService ?? new PublicUrl($this->config))->base();
    }
}
