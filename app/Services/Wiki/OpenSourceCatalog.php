<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Wiki;

/**
 * Projets open source de Veldra présentés dans le wiki.
 *
 * Les adresses des dépôts vivent ici plutôt que dans la vue : un dépôt qui
 * déménage se corrige à un seul endroit, et un test vérifie qu'aucun lien ne
 * sort du compte public du projet.
 *
 * Seuls les dépôts publics y figurent. Le moteur BitTorrent est un service
 * séparé qui n'est pas publié : il n'a rien à faire dans cette liste.
 */
final class OpenSourceCatalog
{
    /** Compte GitHub qui héberge tous les dépôts publics du projet. */
    public const GITHUB_ACCOUNT = 'https://github.com/Veldra-opensource';

    /** Licence commune aux trois projets. */
    public const LICENSE = 'GNU GPL v3';

    /**
     * Signalement privé d'une faille, sur le dépôt du site.
     */
    public static function securityUrl(): string
    {
        return self::GITHUB_ACCOUNT . '/veldra/security/advisories/new';
    }

    /**
     * Onglet ouvert par défaut : le site, puisque c'est lui que le lecteur utilise.
     */
    public static function defaultId(): string
    {
        return 'site';
    }

    /**
     * Les projets, dans l'ordre des onglets.
     *
     * @return list<array{
     *     id: string, name: string, tagline: string, icon: string, summary: string,
     *     repo: string, download: string|null, facts: list<array{label: string, value: string}>,
     *     features: list<array{title: string, text: string}>,
     *     stepsTitle: string, steps: list<string>,
     *     code: array{language: string, label: string, content: string},
     *     privacy: list<string>
     * }>
     */
    public static function projects(): array
    {
        return [
            self::site(),
            self::mobile(),
            self::desktop(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function site(): array
    {
        $repo = self::GITHUB_ACCOUNT . '/veldra';

        return [
            'id' => 'site',
            'name' => 'Le site',
            'tagline' => 'Tout ce que vous utilisez sur veldra.cc, en PHP moderne.',
            'icon' => 'home',
            'summary' => 'Comptes, catalogue, forum, chat, ratio, boutique, API : le code '
                . 'qui tourne sur le site est celui du dépôt, sans version cachée. '
                . 'Pas de framework, un cœur maison léger, des couches bien séparées.',
            'repo' => $repo,
            'download' => null,
            'facts' => [
                ['label' => 'Langage', 'value' => 'PHP 8.3+, MariaDB, JavaScript sans dépendance'],
                ['label' => 'Licence', 'value' => self::LICENSE],
                ['label' => 'Tests', 'value' => 'Lancés par GitHub à chaque modification'],
            ],
            'features' => [
                ['title' => 'Comptes sans e-mail', 'text' => 'Pseudo et mot de passe, '
                    . 'codes de récupération à usage unique.'],
                ['title' => 'Catalogue et ratio', 'text' => 'Recherche, fiches enrichies, Hit & Run '
                    . 'avec rattrapage, freeleech.'],
                ['title' => 'Communauté', 'text' => 'Forum, messagerie privée, chat, demandes, '
                    . 'concours et classements.'],
                ['title' => 'API ouverte', 'text' => 'Jetons personnels, flux RSS et indexeur '
                    . 'Torznab pour Radarr, Sonarr et Prowlarr.'],
            ],
            'stepsTitle' => 'Le lancer chez soi',
            'steps' => [
                'Installer PHP 8.3 ou plus, MariaDB et Composer.',
                'Cloner le dépôt, puis copier .env.example en .env et le remplir.',
                'Créer la base avec les migrations et démarrer le serveur de développement.',
                'Lancer les tests avant toute proposition de modification.',
            ],
            'code' => [
                'language' => 'bash',
                'label' => 'les commandes d’installation du site',
                'content' => "git clone {$repo}.git\n"
                    . "cd veldra\n"
                    . "composer dump-autoload\n"
                    . "cp .env.example .env\n"
                    . "php database/migrate.php --seed\n"
                    . "php -S localhost:8000 -t public public/router.php\n"
                    . 'php tests/run.php',
            ],
            'privacy' => [
                'La politique Zero Log se vérifie dans le code : aucune adresse IP, aucun '
                    . 'historique de navigation ou de recherche n’est enregistré.',
                'Requêtes SQL préparées partout, jeton CSRF sur chaque formulaire, mots '
                    . 'de passe et codes secrets chiffrés en Argon2id.',
                'Aucun pisteur, aucune publicité, aucune ressource chargée depuis un service tiers.',
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function mobile(): array
    {
        $repo = self::GITHUB_ACCOUNT . '/veldra-mobile';

        return [
            'id' => 'mobile',
            'name' => 'Application mobile',
            'tagline' => 'Veldra dans la poche, sur Android (et iPhone en installation manuelle).',
            'icon' => 'phone',
            'summary' => 'L’application officielle : torrents, chat en temps réel, forum, '
                . 'messagerie, mini-jeux et notifications. Elle ne contient aucun secret : '
                . 'tout ce qui compte (droits, points, jeux) est décidé par le site.',
            'repo' => $repo,
            'download' => $repo . '/releases/latest',
            'facts' => [
                ['label' => 'Langage', 'value' => 'Flutter (Dart)'],
                ['label' => 'Licence', 'value' => self::LICENSE],
                ['label' => 'Systèmes', 'value' => 'Android 7.0 ou plus, iPhone par sideloading'],
            ],
            'features' => [
                ['title' => 'Tout le site', 'text' => 'Torrents, forum, chat, messagerie et '
                    . 'administration pour l’équipe.'],
                ['title' => 'Connexion par QR code', 'text' => 'Depuis Paramètres → Accès sur '
                    . 'le site, valable une fois et deux minutes.'],
                ['title' => 'Exclusivités', 'text' => 'Roue de la fortune quotidienne, succès '
                    . 'et seconde chance aux mini-jeux.'],
                ['title' => 'Mises à jour intégrées', 'text' => 'L’application propose chaque '
                    . 'nouvelle version et vérifie son empreinte.'],
            ],
            'stepsTitle' => 'L’installer sur Android',
            'steps' => [
                'Ouvrir la dernière version publiée depuis le téléphone.',
                'Télécharger le fichier veldra-X.Y.Z.apk.',
                'L’ouvrir et autoriser, pour cette fois, l’installation depuis le navigateur.',
                'Ensuite, l’application se met à jour toute seule en gardant vos données.',
            ],
            'code' => [
                'language' => 'bash',
                'label' => 'les commandes de développement de l’application',
                'content' => "git clone {$repo}.git\n"
                    . "cd veldra-mobile\n"
                    . "flutter pub get\n"
                    . "flutter test\n"
                    . 'flutter run',
            ],
            'privacy' => [
                'Le jeton de connexion est gardé dans le stockage chiffré du téléphone '
                    . '(Keystore Android, Trousseau iOS) et expire après 30 jours.',
                'L’empreinte digitale reste sur le téléphone : ni l’application ni le site '
                    . 'n’y ont accès.',
                'Notifications sans Firebase ni service tiers, aucune statistique d’usage : '
                    . 'l’application ne parle qu’à veldra.cc, et à GitHub pour les mises à jour.',
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function desktop(): array
    {
        $repo = self::GITHUB_ACCOUNT . '/veldra-upload';

        return [
            'id' => 'pc',
            'name' => 'Veldra Upload',
            'tagline' => 'L’application PC pour publier un dossier entier de torrents.',
            'icon' => 'monitor',
            'summary' => 'Pour les uploaders : un dossier de fichiers .torrent devient une '
                . 'série de publications complètes (titre, catégorie, attributs, description, '
                . 'NFO, captures), envoyées par l’API officielle du site.',
            'repo' => $repo,
            'download' => $repo . '/releases/latest',
            'facts' => [
                ['label' => 'Langage', 'value' => 'Python, interface Qt'],
                ['label' => 'Licence', 'value' => self::LICENSE],
                ['label' => 'Systèmes', 'value' => 'Windows 10/11 et Linux, 64 bits'],
            ],
            'features' => [
                ['title' => 'Prudent par défaut', 'text' => 'Sans identification, il simule et '
                    . 'n’envoie rien. Chaque publication se confirme.'],
                ['title' => 'Interface bureau', 'text' => 'Le site intégré à droite, connexion '
                    . 'automatique sans copier de jeton.'],
                ['title' => 'Reprise', 'text' => 'Un import interrompu repart là où il s’était '
                    . 'arrêté, sans publier deux fois.'],
                ['title' => 'Ligne de commande', 'text' => 'Toutes les options sont scriptables, '
                    . 'pour automatiser ses envois.'],
            ],
            'stepsTitle' => 'L’installer sur PC',
            'steps' => [
                'Télécharger l’exécutable de votre système dans la dernière version publiée.',
                'Le placer dans un dossier de travail ; sous Linux, le rendre exécutable.',
                'Créer un jeton dans Réglages → Accès et API, avec la portée « Publier des torrents ».',
                'Lancer l’application, se connecter, puis choisir le dossier de torrents.',
            ],
            'code' => [
                'language' => 'bash',
                'label' => 'les commandes de lancement sous Linux',
                'content' => "chmod +x veldra-upload-linux-x86_64\n"
                    . "./veldra-upload-linux-x86_64 --version\n"
                    . './veldra-upload-linux-x86_64 --gui --dir ./torrents',
            ],
            'privacy' => [
                'Le jeton ne part que dans l’en-tête de la requête, jamais dans une adresse, '
                    . 'et uniquement en https.',
                'Le site s’affiche dans un navigateur privé et isolé : l’application ne lit '
                    . 'jamais votre mot de passe ni vos cookies.',
                'Les mises à jour ne s’installent qu’avec votre accord, après vérification '
                    . 'de leur empreinte SHA-256.',
            ],
        ];
    }
}
