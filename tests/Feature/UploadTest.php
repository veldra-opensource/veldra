<?php

declare(strict_types=1);

use AtlasTorrent\Core\Bencode\BencodeDecoder;
use AtlasTorrent\Core\Bencode\BencodeEncoder;
use AtlasTorrent\Core\Bencode\BencodeException;
use AtlasTorrent\Core\Cache\ArrayCache;
use AtlasTorrent\Core\Config;
use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Env;
use AtlasTorrent\Core\Exceptions\DatabaseException;
use AtlasTorrent\Core\Exceptions\DuplicateTorrentException;
use AtlasTorrent\Core\Exceptions\ForbiddenException;
use AtlasTorrent\Core\Exceptions\UploadException;
use AtlasTorrent\Core\Log\Logger;
use AtlasTorrent\Core\Text\Markdown;
use AtlasTorrent\Repositories\PermissionRepository;
use AtlasTorrent\Repositories\RoleRepository;
use AtlasTorrent\Repositories\TeamRepository;
use AtlasTorrent\Repositories\TorrentAttributeRepository;
use AtlasTorrent\Repositories\TorrentCategoryRepository;
use AtlasTorrent\Repositories\TorrentPublishRepository;
use AtlasTorrent\Services\PermissionService;
use AtlasTorrent\Services\Torrent\TorrentFileReader;
use AtlasTorrent\Services\Torrent\TorrentPublishService;

/**
 * Publication d'un torrent.
 *
 * Deux propriétés à tenir : un .torrent hostile ne doit jamais atteindre la
 * base, et un membre ordinaire ne doit jamais publier directement.
 */
return static function (TestRunner $test): void {
    $basePath = dirname(__DIR__, 2);

    Env::load($basePath . '/.env');
    $config = new Config($basePath . '/config');
    $config->load();

    // --- Bencode : lecture d'une donnée non fiable -------------------------------
    $test->suite('Bencode');

    $test->same('entier', 42, BencodeDecoder::decode('i42e'));
    $test->same('entier négatif', -7, BencodeDecoder::decode('i-7e'));
    $test->same('chaîne', 'salut', BencodeDecoder::decode('5:salut'));
    $test->same('liste', ['a', 1], BencodeDecoder::decode('l1:ai1ee'));
    $test->same('dictionnaire', ['a' => 1, 'b' => 'x'], BencodeDecoder::decode('d1:ai1e1:b1:xe'));
    $test->same('chaîne vide', '', BencodeDecoder::decode('0:'));

    $malformes = [
        'entier à zéro signé' => 'i-0e',
        'entier à zéro initial' => 'i03e',
        'chaîne tronquée' => '10:court',
        'fin manquante' => 'l1:a',
        'octets superflus' => 'i1eX',
        'clés non triées' => 'd1:bi1e1:ai2ee',
        'clés dupliquées' => 'd1:ai1e1:ai2ee',
        'longueur négative' => '-1:a',
    ];

    foreach ($malformes as $libelle => $source) {
        $test->throws($libelle . ' est refusé', BencodeException::class, static fn () => BencodeDecoder::decode($source));
    }

    // Le hash porte sur les octets reçus : c'est la propriété qui permet à un
    // client de reconnaître le torrent.
    $info = ['length' => 12, 'name' => 'demo.bin', 'piece length' => 16384, 'pieces' => str_repeat("\x01", 20)];
    $torrent = BencodeEncoder::encode(['announce' => 'http://exemple.invalid/announce', 'info' => $info]);
    [, $rawInfo] = BencodeDecoder::decodeWithInfo($torrent);

    $test->same('le dictionnaire info est extrait tel quel', BencodeEncoder::encode($info), $rawInfo);

    // --- Lecture d'un .torrent ----------------------------------------------------
    $test->suite('Lecture d’un .torrent');

    $reader = new TorrentFileReader();
    $lu = $reader->read($torrent);

    $test->same('le hash est le SHA-1 de la section info', sha1(BencodeEncoder::encode($info)), $lu['info_hash']);
    $test->same('le nom est repris', 'demo.bin', $lu['name']);
    $test->same('la taille est reprise', 12, $lu['size']);
    $test->same('un fichier unique donne une entrée', 1, count($lu['files']));

    $multi = BencodeEncoder::encode(['info' => [
        'files' => [
            ['length' => 10, 'path' => ['dossier', 'a.bin']],
            ['length' => 20, 'path' => ['dossier', 'b.bin']],
        ],
        'name' => 'Ma release',
        'piece length' => 16384,
        'pieces' => str_repeat("\x02", 20),
    ]]);
    $luMulti = $reader->read($multi);

    $test->same('la taille est la somme des fichiers', 30, $luMulti['size']);
    $test->same('les chemins sont assemblés', 'dossier/a.bin', $luMulti['files'][0]['path']);

    $hostiles = [
        'un chemin remontant' => ['files' => [['length' => 1, 'path' => ['..', 'passwd']]], 'name' => 'x',
            'piece length' => 1, 'pieces' => 'p'],
        'un séparateur dans un segment' => ['files' => [['length' => 1, 'path' => ['a/b']]], 'name' => 'x',
            'piece length' => 1, 'pieces' => 'p'],
        'un nom vide' => ['length' => 1, 'name' => '', 'piece length' => 1, 'pieces' => 'p'],
        'une taille absente' => ['name' => 'x', 'piece length' => 1, 'pieces' => 'p'],
    ];

    foreach ($hostiles as $libelle => $section) {
        $test->throws(
            $libelle . ' est rejeté',
            UploadException::class,
            static fn () => $reader->read(BencodeEncoder::encode(['info' => $section])),
        );
    }

    $test->throws(
        'un fichier qui n’est pas du bencode est rejeté',
        UploadException::class,
        static fn () => $reader->read('ceci est un texte'),
    );

    // --- Fiche technique --------------------------------------------------------
    $test->suite('Fiche technique (NFO)');

    $nfoReader = new \AtlasTorrent\Services\Torrent\NfoReader();

    // Un NFO d'origine est en CP437 : lu comme de l'UTF-8, son encadré devient
    // illisible. 0xC9 0xCD 0xBB sont les coins et traits doubles du jeu DOS.
    $cp437 = "\xC9" . str_repeat("\xCD", 10) . "\xBB\n\xBA Release \xBA\n";
    $lu = $nfoReader->read($cp437);

    $test->assert('un NFO CP437 est converti en UTF-8', mb_check_encoding($lu, 'UTF-8'));
    $test->assert('les traits d’encadré sont préservés', str_contains($lu, '╔') && str_contains($lu, '║'));

    $utf8 = "╔══════════╗\n║ Déjà UTF-8 ║\n";
    $test->assert(
        'un NFO déjà en UTF-8 n’est pas re-converti',
        str_contains($nfoReader->read($utf8), 'Déjà UTF-8'),
    );

    $test->throws(
        'un NFO vide est refusé',
        UploadException::class,
        static fn () => $nfoReader->read("   \n\n"),
    );

    $test->throws(
        'un NFO démesuré est refusé',
        UploadException::class,
        static fn () => $nfoReader->read(str_repeat('a', 300_000)),
    );

    $generateur = new \AtlasTorrent\Services\Torrent\NfoGenerator();
    $fiche = $generateur->generate(
        [
            'name' => 'Ma Release',
            'info_hash' => str_repeat('a', 40),
            'size' => 1_500_000_000,
            'files' => [['path' => 'film.mkv', 'size' => 1_500_000_000]],
            'private' => true,
        ],
        [
            'title' => 'Ma Release 1080p',
            'category' => 'Films',
            'uploader' => 'quelquun',
            'team' => 'Team Test',
            'exclusive' => true,
            'attributes' => [['group' => 'Résolution', 'values' => [['name' => '1080p']]]],
            'description' => 'Une description de test.',
        ],
    );

    foreach ([
        'le titre' => 'MA RELEASE 1080P',
        'la catégorie' => 'Films',
        'l’uploader' => 'quelquun',
        'la team' => 'Team Test',
        'l’exclusivité' => 'Exclusivité',
        'le hash' => str_repeat('a', 40),
        'les attributs' => '1080p',
        'la liste des fichiers' => 'film.mkv',
        'la description' => 'Une description de test.',
        'sa propre provenance' => 'Fiche reconstituée automatiquement',
    ] as $quoi => $attendu) {
        $test->assert('la fiche générée porte ' . $quoi, str_contains($fiche, $attendu));
    }

    // L'alignement est tout ce qui rend un NFO lisible : les accents ne doivent
    // pas décaler les deux-points d'une ligne à l'autre.
    $colonnes = [];

    foreach (explode("\n", $fiche) as $ligne) {
        if (str_contains($ligne, ' : ')) {
            $colonnes[] = mb_strpos($ligne, ' : ');
        }
    }

    $test->same('les colonnes de la fiche sont alignées', 1, count(array_unique($colonnes)));

    // Une description faite de traits « ─ » sans espace (déco copiée d'un
    // autre NFO) doit être coupée entre deux caractères, jamais au milieu :
    // MySQL refuse l'UTF-8 invalide et la publication tombait en erreur 500.
    $decoree = $generateur->generate(
        ['name' => 'X', 'info_hash' => str_repeat('b', 40), 'size' => 1, 'files' => [['path' => 'x', 'size' => 1]], 'private' => true],
        ['title' => 'X', 'category' => 'Jeux vidéo', 'description' => str_repeat('─', 200) . "\n" . str_repeat('é', 150) . ' fin'],
    );

    $test->assert('une description en traits « ─ » reste de l’UTF-8 valide', mb_check_encoding($decoree, 'UTF-8'));
    $test->assert('les traits « ─ » survivent à la coupure', str_contains($decoree, str_repeat('─', 74)));

    $test->assert(
        'un torrent du site (non public) est marqué privé',
        str_contains(
            $generateur->generate(
                ['name' => 'x', 'info_hash' => 'y', 'size' => 1, 'files' => [], 'private' => false, 'is_public' => false],
                [],
            ),
            'Origine',
        ),
    );

    $test->assert(
        'un torrent public garde ses trackers dans la fiche',
        str_contains(
            $generateur->generate(
                ['name' => 'x', 'info_hash' => 'y', 'size' => 1, 'files' => [], 'private' => false, 'is_public' => true],
                [],
            ),
            'trackers d\'origine conservés',
        ),
    );

    // --- Captures d'écran ---------------------------------------------------------
    $test->suite('Captures d’écran');

    if (!function_exists('imagewebp')) {
        $test->assert('GD/WebP indisponible — encodage non vérifié', true);
    } else {
        $dossierShots = sys_get_temp_dir() . '/atlas-shots-' . bin2hex(random_bytes(4));
        @mkdir($dossierShots, 0700, true);

        $optimizer = new \AtlasTorrent\Core\Media\ImageOptimizer($dossierShots, [
            'max_bytes' => 8 * 1024 * 1024,
            'mimes' => ['image/jpeg', 'image/png', 'image/webp'],
            'max_dimension' => 1600,
            'quality' => 82,
        ]);

        // Une image plus large que la limite : elle doit ressortir réduite et
        // en WebP, quel que soit le format d'entrée.
        $sourcePng = $dossierShots . '/source.png';
        $image = imagecreatetruecolor(1920, 1080);
        imagefill($image, 0, 0, imagecolorallocate($image, 20, 40, 80));
        imagepng($image, $sourcePng);
        imagedestroy($image);

        $produit = $optimizer->optimize($sourcePng);
        $chemin = $dossierShots . '/' . $produit['filename'];

        $test->assert('le nom produit suit le motif 32 hex + .webp', (bool) preg_match(
            '/^[a-f0-9]{32}\\.webp$/',
            $produit['filename'],
        ));
        $test->assert('le fichier existe sur disque', is_file($chemin));
        $test->same('un PNG ressort en WebP', 'image/webp', (string) (@getimagesize($chemin)['mime'] ?? ''));
        $test->same('la largeur est ramenée à la limite', 1600, $produit['width']);
        $test->same('le ratio est conservé', 900, $produit['height']);

        // Un fichier qui n'est pas une image doit être refusé, même renommé.
        $faux = $dossierShots . '/faux.png';
        file_put_contents($faux, 'ceci est du texte, pas une image');

        $test->throws(
            'un fichier déguisé en image est refusé',
            \AtlasTorrent\Core\Exceptions\UploadException::class,
            static fn () => $optimizer->optimize($faux),
        );

        foreach (glob($dossierShots . '/*') ?: [] as $fichier) {
            @unlink($fichier);
        }

        @rmdir($dossierShots);
    }

    // --- Publication ----------------------------------------------------------------
    $logger = new Logger($basePath . '/storage/logs', 'critical');
    $connection = new Connection((array) $config->get('database.connections.migration', []), $logger);

    try {
        $connection->scalar('SELECT 1');
    } catch (DatabaseException) {
        $test->suite('Publication (ignoré — base injoignable)');

        return;
    }

    $test->suite('Publication');

    $permissions = new PermissionService(
        new PermissionRepository($connection),
        new RoleRepository($connection),
        new ArrayCache(),
        $config,
    );

    $publications = new TorrentPublishRepository($connection);
    $categories = new TorrentCategoryRepository($connection);
    $attributs = new TorrentAttributeRepository($connection);

    $notifications = new \AtlasTorrent\Services\NotificationService(
        new \AtlasTorrent\Repositories\NotificationRepository($connection),
        new \AtlasTorrent\Services\PreferenceService(
            new \AtlasTorrent\Repositories\UserPreferenceRepository($connection),
        ),
    );
    $journal = new \AtlasTorrent\Services\Staff\ModerationLogService(
        new \AtlasTorrent\Repositories\ModerationLogRepository($connection),
        $config,
    );
    $validation = new \AtlasTorrent\Services\Torrent\TorrentValidationService(
        $publications,
        $permissions,
        $notifications,
        $journal,
    );
    $removal = new \AtlasTorrent\Services\Torrent\TorrentRemovalService($publications, $permissions, $journal);

    $publisher = new TorrentPublishService(
        $connection,
        $publications,
        $categories,
        $attributs,
        new TeamRepository($connection),
        $reader,
        new \AtlasTorrent\Services\Torrent\NfoReader(),
        new \AtlasTorrent\Services\Torrent\TorrentSubmissionValidator(
            $categories,
            $attributs,
            new TeamRepository($connection),
            new \AtlasTorrent\Repositories\UserRepository($connection),
            new \AtlasTorrent\Services\Torrent\NfoReader(),
            new \AtlasTorrent\Services\Torrent\NfoGenerator(),
            $permissions,
        ),
        $validation,
        $permissions,
        new \AtlasTorrent\Repositories\SettingRepository($connection),
        new Markdown(),
        $journal,
    );

    $roleId = static fn (string $name): int => (int) $connection->scalar(
        'SELECT `id` FROM `roles` WHERE `name` = :n',
        ['n' => $name],
    );

    $creerMembre = static function (string $role) use ($connection, $roleId): int {
        $nom = 'up_' . bin2hex(random_bytes(4));
        $connection->execute(
            'INSERT INTO `users` (`username`, `username_canonical`, `password_hash`, `secret_code_hash`,
                                  `passkey`, `primary_role_id`)
             VALUES (:n, :c, :h, :h2, :p, :r)',
            [
                'n' => $nom, 'c' => $nom, 'h' => 'x', 'h2' => 'x',
                'p' => bin2hex(random_bytes(32)), 'r' => $roleId($role),
            ],
        );

        return $connection->lastInsertId();
    };

    $membre = $creerMembre('member');
    $uploader = $creerMembre('uploader');

    // « Autres » ne déclare aucun attribut obligatoire : le test porte sur la
    // publication, pas sur le classement, couvert plus bas.
    $categorieId = (int) $connection->scalar(
        'SELECT `id` FROM `torrent_categories` WHERE `slug` = \'autres\''
    );

    $reservee = (int) $connection->scalar(
        'SELECT `id` FROM `torrent_categories` WHERE `upload_permission` IS NOT NULL LIMIT 1'
    );

    // Chaque exécution produit des hashs neufs : un test qui laisse une trace
    // ferait échouer le suivant sur un doublon.
    $graineCommune = bin2hex(random_bytes(4));

    $unTorrent = static fn (string $graine): string => BencodeEncoder::encode(['info' => [
        'length' => 1024,
        'name' => 'Release ' . $graine . ' ' . $graineCommune,
        'piece length' => 16384,
        'pieces' => str_repeat("\x03", 20),
    ]]);

    $champs = [
        'title' => '',
        'category_id' => $categorieId,
        'team_id' => null,
        'description' => 'Une description suffisamment longue pour passer la validation.',
        'is_freeleech' => false,
        'is_exclusive' => false,
    ];

    $crees = [];

    try {
        $test->assert('une catégorie publiable existe', $categorieId > 0);

        // --- Un membre passe par la validation ------------------------------------
        $fichier = $unTorrent('membre');
        $resultat = $publisher->publish($membre, $fichier, $champs);
        $crees[] = $resultat['id'];

        $test->assert('la publication d’un membre est mise en attente', $resultat['pending']);
        $test->same(
            'elle porte le statut « pending »',
            'pending',
            (string) $connection->scalar('SELECT `status` FROM `torrents` WHERE `id` = :id', ['id' => $resultat['id']]),
        );

        $test->same(
            'elle n’apparaît pas dans le catalogue',
            0,
            (int) $connection->scalar(
                'SELECT COUNT(*) FROM `torrents` WHERE `id` = :id AND `status` = \'active\'',
                ['id' => $resultat['id']],
            ),
        );

        $test->same('ses fichiers sont enregistrés', 1, (int) $connection->scalar(
            'SELECT COUNT(*) FROM `torrent_files` WHERE `torrent_id` = :id',
            ['id' => $resultat['id']],
        ));

        $test->same(
            'le titre reprend le nom du .torrent',
            'Release membre ' . $graineCommune,
            (string) $connection->scalar('SELECT `title` FROM `torrents` WHERE `id` = :id', ['id' => $resultat['id']]),
        );

        // --- Un doublon est refusé --------------------------------------------------
        $test->throws(
            'le même hash ne peut pas être redéposé',
            UploadException::class,
            static fn () => $publisher->publish($uploader, $fichier, $champs),
        );

        // Le refus porte l'identité de l'existant : le membre doit pouvoir être
        // dirigé vers la fiche, ou rejoindre le swarm avec son client.
        $attrape = false;

        try {
            $publisher->publish($uploader, $fichier, $champs);
        } catch (DuplicateTorrentException $doublon) {
            $attrape = true;
            $test->same('le refus porte l’id de l’existant', $resultat['id'], $doublon->torrentId());
            $test->same('le refus porte le titre de l’existant', 'Release membre ' . $graineCommune, $doublon->title());
            $test->same('le refus porte le statut de l’existant', 'pending', $doublon->torrentStatus());
            $test->same('le refus porte l’auteur de l’existant', $membre, $doublon->uploaderId());
            $test->same(
                'le refus porte l’info_hash commun',
                (string) $connection->scalar('SELECT `info_hash` FROM `torrents` WHERE `id` = :id', ['id' => $resultat['id']]),
                $doublon->infoHash(),
            );
        }

        $test->assert('le doublon est refusé avec la description de l’existant', $attrape);

        // --- Une catégorie réservée est refusée --------------------------------------
        if ($reservee > 0) {
            $test->throws(
                'un membre ne peut pas publier dans une catégorie réservée',
                ForbiddenException::class,
                static fn () => $publisher->publish(
                    $membre,
                    $unTorrent('reservee'),
                    ['category_id' => $reservee] + $champs,
                ),
            );
        }

        // --- Un uploader publie directement -------------------------------------------
        $direct = $publisher->publish($uploader, $unTorrent('uploader'), $champs);
        $crees[] = $direct['id'];

        $test->assert('un uploader publie sans attendre', !$direct['pending']);
        $test->same(
            'sa publication est active',
            'active',
            (string) $connection->scalar('SELECT `status` FROM `torrents` WHERE `id` = :id', ['id' => $direct['id']]),
        );

        // --- Le freeleech n'est pas concédé au formulaire --------------------------------
        $sansDroit = $publisher->publish(
            $membre,
            $unTorrent('freeleech'),
            ['is_freeleech' => true] + $champs,
        );
        $crees[] = $sansDroit['id'];

        $test->same(
            'un membre ne s’accorde pas le freeleech',
            0,
            (int) $connection->scalar(
                'SELECT `is_freeleech` FROM `torrents` WHERE `id` = :id',
                ['id' => $sansDroit['id']],
            ),
        );

        // --- Le freeleech coché au dépôt a une fin ------------------------------------
        // Sans échéance, le drapeau restait posé jusqu'à ce que quelqu'un pense
        // à le retirer : le catalogue se remplissait de torrents dont le
        // téléchargement ne comptait plus, et le ratio perdait son sens.
        $administrateur = $creerMembre('administrator');

        $offert = $publisher->publish(
            $administrateur,
            $unTorrent('freeleech-borne'),
            ['is_freeleech' => true] + $champs,
        );
        $crees[] = $offert['id'];

        $ligne = $connection->selectOne(
            'SELECT `is_freeleech`, `freeleech_until` FROM `torrents` WHERE `id` = :id',
            ['id' => $offert['id']],
        );

        $test->same('le freeleech est bien posé', 1, (int) ($ligne['is_freeleech'] ?? 0));
        $test->assert('il porte une échéance', ($ligne['freeleech_until'] ?? null) !== null);

        $heures = (int) round((strtotime((string) $ligne['freeleech_until']) - time()) / 3600);
        $test->assert(
            sprintf('elle est plafonnée à 72 h (mesuré : %d h)', $heures),
            $heures > 0 && $heures <= 72,
        );

        // Corriger sa fiche ne doit pas repousser l'échéance : sinon il
        // suffirait de réenregistrer pour prolonger indéfiniment.
        $publisher->update($offert['id'], $administrateur, ['is_freeleech' => true] + $champs);

        $test->same(
            'réenregistrer la fiche ne prolonge pas le freeleech',
            (string) $ligne['freeleech_until'],
            (string) $connection->scalar(
                'SELECT `freeleech_until` FROM `torrents` WHERE `id` = :id',
                ['id' => $offert['id']],
            ),
        );

        // --- Une modification de l'auteur repasse en validation ----------------------
        // Ce qui a été validé une fois peut être détourné ensuite (titre,
        // catégorie, description) : le staff doit revoir ce qui change. Une
        // modification du staff, elle, n'a pas à se valider elle-même.
        $miseAJour = $publisher->update($direct['id'], $uploader, $champs);

        $test->assert(
            'modifier sa publication en ligne la fait repasser en validation',
            $miseAJour['pending'],
        );
        $test->same(
            'elle est en attente après modification',
            'pending',
            (string) $connection->scalar(
                'SELECT `status` FROM `torrents` WHERE `id` = :id',
                ['id' => $direct['id']],
            ),
        );

        // Une seconde modification alors que le dépôt est déjà en attente :
        // `pending` ne dit que « vient de repasser en validation » (faux ici),
        // `status` dit où il est. Le contrôleur s'en sert pour ne pas renvoyer
        // l'auteur vers une fiche de catalogue qui répond 404.
        $connection->execute(
            'UPDATE `torrents` SET `correction_requested_at` = NOW() WHERE `id` = :id',
            ['id' => $direct['id']],
        );
        $secondeMiseAJour = $publisher->update($direct['id'], $uploader, $champs);
        $test->same(
            'la modification par l\'auteur lève la demande de correction',
            null,
            $connection->scalar('SELECT `correction_requested_at` FROM `torrents` WHERE `id` = :id', ['id' => $direct['id']]),
        );
        $test->assert(
            'le staff est prévenu de la correction',
            (int) $connection->scalar(
                "SELECT COUNT(*) FROM `notifications` WHERE `type` = 'torrent.correction_done' AND `subject_id` = :id",
                ['id' => $direct['id']],
            ) > 0,
        );
        $connection->execute("DELETE FROM `notifications` WHERE `type` = 'torrent.correction_done' AND `subject_id` = :id", ['id' => $direct['id']]);
        $test->assert(
            'une seconde modification ne repasse pas un dépôt déjà en attente',
            !$secondeMiseAJour['pending'],
        );
        $test->same(
            'mais son statut reste « en attente »',
            'pending',
            $secondeMiseAJour['status'],
        );

        $validation->approve($direct['id'], $uploader);
        $test->same(
            'la relecture du staff la remet en ligne',
            'active',
            (string) $connection->scalar(
                'SELECT `status` FROM `torrents` WHERE `id` = :id',
                ['id' => $direct['id']],
            ),
        );

        $test->same(
            'une modification du staff ne repasse pas en validation',
            'active',
            (string) $connection->scalar(
                'SELECT `status` FROM `torrents` WHERE `id` = :id',
                ['id' => $offert['id']],
            ),
        );

        // --- Retrait : conservé au catalogue si d'autres seedent ----------------------
        // L'uploader veut se retirer, pas priver la communauté : tant que
        // d'autres seedent, la release reste et seul le lien d'auteur tombe.
        $conserve = $publisher->publish($uploader, $unTorrent('conserve'), $champs);
        $crees[] = $conserve['id'];

        // Sans tracker joignable, il faut aussi qu'un membre ait fini le
        // téléchargement : un seeder qui n'est que l'auteur ne compte pas.
        $connection->execute(
            'UPDATE `torrents` SET `seeders` = 4, `times_completed` = 2 WHERE `id` = :id',
            ['id' => $conserve['id']],
        );

        $desengagement = $removal->remove($conserve['id'], $uploader);

        $test->assert('le retrait d\'un torrent encore seedé ne le retire pas', !$desengagement['retired']);
        $test->assert('il est conservé', $desengagement['kept']);
        $test->same('il reste actif', 4, $desengagement['seeders']);
        $test->same(
            'il est toujours actif au catalogue',
            'active',
            (string) $connection->scalar(
                'SELECT `status` FROM `torrents` WHERE `id` = :id',
                ['id' => $conserve['id']],
            ),
        );
        $test->assert(
            'l\'uploader est désengagé',
            $connection->scalar(
                'SELECT `uploader_retired_at` FROM `torrents` WHERE `id` = :id',
                ['id' => $conserve['id']],
            ) !== null,
        );

        $test->throws(
            'l\'uploader désengagé ne peut plus modifier',
            ForbiddenException::class,
            static fn () => $publisher->update($conserve['id'], $uploader, $champs),
        );
        $test->throws(
            'l\'uploader désengagé ne peut plus retirer',
            ForbiddenException::class,
            static fn () => $removal->remove($conserve['id'], $uploader),
        );

        // --- Retrait : l'auteur est le seul seeder, la release tombe --------------------
        // Seedée uniquement par son auteur (personne ne l'a jamais complétée) :
        // la garder « au nom de la communauté » laisserait une fiche morte dès
        // qu'il coupe son client.
        $seulSeeder = $publisher->publish($uploader, $unTorrent('seul-seeder'), $champs);
        $crees[] = $seulSeeder['id'];

        $connection->execute(
            'UPDATE `torrents` SET `seeders` = 1, `times_completed` = 0 WHERE `id` = :id',
            ['id' => $seulSeeder['id']],
        );

        $seul = $removal->remove($seulSeeder['id'], $uploader);

        $test->assert('auteur seul seeder : la release est retirée', $seul['retired']);
        $test->assert('auteur seul seeder : pas de conservation', !$seul['kept']);

        // --- Retrait : plus personne ne seede, la release tombe -----------------------
        $sansSeed = $publisher->publish($uploader, $unTorrent('sans-seed'), $champs);
        $crees[] = $sansSeed['id'];

        $retire = $removal->remove($sansSeed['id'], $uploader);

        $test->assert('sans seed, le retrait retire du catalogue', $retire['retired']);
        $test->same(
            'elle est marquée retirée',
            'removed',
            (string) $connection->scalar(
                'SELECT `status` FROM `torrents` WHERE `id` = :id',
                ['id' => $sansSeed['id']],
            ),
        );

        // --- Retrait par le staff : décision de modération, retrait toujours ----------
        $modere = $publisher->publish($uploader, $unTorrent('modere'), $champs);
        $crees[] = $modere['id'];

        $connection->execute(
            'UPDATE `torrents` SET `seeders` = 3 WHERE `id` = :id',
            ['id' => $modere['id']],
        );

        $decision = $removal->remove($modere['id'], $administrateur);

        $test->assert('le staff retire même un torrent encore seedé', $decision['retired']);
        $test->same(
            'il est marqué retiré',
            'removed',
            (string) $connection->scalar(
                'SELECT `status` FROM `torrents` WHERE `id` = :id',
                ['id' => $modere['id']],
            ),
        );

        // --- Validation ---------------------------------------------------------------
        $test->assert('la file contient la publication en attente', $publications->countPending() > 0);

        // Déposé il y a deux jours, validé maintenant : c'est la mise en ligne
        // qui le place en tête du catalogue, pas la date de dépôt.
        $connection->execute(
            'UPDATE `torrents` SET `created_at` = NOW() - INTERVAL 2 DAY WHERE `id` = :id',
            ['id' => $resultat['id']],
        );
        $connection->execute(
            'UPDATE `torrents` SET `published_at` = NOW() - INTERVAL 1 DAY WHERE `id` = :id',
            ['id' => $conserve['id']],
        );
        $test->assert(
            'une publication en attente n\'a pas de date de mise en ligne',
            $connection->scalar('SELECT `published_at` FROM `torrents` WHERE `id` = :id', ['id' => $resultat['id']]) === null,
        );

        $validation->approve($resultat['id'], $uploader);
        $test->assert(
            'la validation date la mise en ligne à maintenant',
            (int) $connection->scalar(
                'SELECT TIMESTAMPDIFF(SECOND, `published_at`, NOW()) FROM `torrents` WHERE `id` = :id',
                ['id' => $resultat['id']],
            ) < 60,
        );
        $test->same(
            'validé à l\'instant, il passe devant un torrent publié hier',
            $resultat['id'],
            (int) $connection->scalar(
                "SELECT `id` FROM `torrents`
                 WHERE `status` = 'active' AND `id` IN (:a, :b)
                 ORDER BY COALESCE(`published_at`, `created_at`) DESC, `id` DESC LIMIT 1",
                ['a' => $resultat['id'], 'b' => $conserve['id']],
            ),
        );
        $test->same(
            'la validation met le torrent en ligne',
            'active',
            (string) $connection->scalar('SELECT `status` FROM `torrents` WHERE `id` = :id', ['id' => $resultat['id']]),
        );

        $validation->reject($sansDroit['id'], $uploader);
        $test->same(
            'le refus retire le torrent',
            'removed',
            (string) $connection->scalar('SELECT `status` FROM `torrents` WHERE `id` = :id', ['id' => $sansDroit['id']]),
        );
    } finally {
        foreach ($crees as $id) {
            $connection->execute('DELETE FROM `torrents` WHERE `id` = :id', ['id' => $id]);
        }

        foreach ([$membre, $uploader] as $id) {
            $connection->execute('DELETE FROM `users` WHERE `id` = :id', ['id' => $id]);
        }
    }
};
