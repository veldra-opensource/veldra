<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Torrent;

use AtlasTorrent\Services\NotificationService;
use AtlasTorrent\Core\Bencode\BencodeEncoder;
use AtlasTorrent\Core\Config;
use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Exceptions\ForbiddenException;
use AtlasTorrent\Core\Exceptions\NotFoundException;
use AtlasTorrent\Repositories\TorrentCommentRepository;
use AtlasTorrent\Repositories\TorrentCommentVoteRepository;
use AtlasTorrent\Repositories\TorrentFavoriteRepository;
use AtlasTorrent\Repositories\TorrentFileRepository;
use AtlasTorrent\Repositories\TorrentRepository;
use AtlasTorrent\Repositories\UserCredentialRepository;
use AtlasTorrent\Repositories\UserRepository;
use AtlasTorrent\Services\Forum\ForumRenderer;
use AtlasTorrent\Services\HitAndRunService;
use AtlasTorrent\Services\PreferenceService;
use AtlasTorrent\Services\TrackerSyncService;

/**
 * Actions des torrents : téléchargement du fichier .torrent, favoris, commentaires.
 *
 * Le fichier .torrent est reconstruit depuis les données du site (fichiers,
 * tailles, info_hash) avec les URLs d'announce du tracker complétées de la
 * passkey du membre : c'est elle qui identifie le compte au moment de l'annonce.
 * Tout échec tracker est avalé — le téléchargement ne dépend pas du tracker.
 */
final class TorrentActionService
{
    /** Taille des pièces du .torrent généré, en octets. */
    private const PIECE_LENGTH = 262144;

    public function __construct(
        private readonly Config $config,
        private readonly Connection $connection,
        private readonly TorrentRepository $torrents,
        private readonly TorrentFileRepository $files,
        private readonly TorrentFavoriteRepository $favorites,
        private readonly TorrentCommentRepository $comments,
        private readonly TorrentCommentVoteRepository $votes,
        private readonly UserRepository $users,
        private readonly UserCredentialRepository $credentials,
        private readonly AnnounceUrlBuilder $announceUrls,
        private readonly ForumRenderer $renderer,
        private readonly TrackerSyncService $sync,
        private readonly PreferenceService $preferences,
        private readonly NotificationService $notifications,
        // Optionnel et dernier : les tests construisent ce service avec des
        // arguments positionnels ; absent, le H&R est simplement inactif
        // (les jeux de tests d'upload/download ne créent pas d'obligations).
        private readonly ?HitAndRunService $hitAndRun = null,
        private readonly ?\AtlasTorrent\Repositories\TorrentPublishRepository $publications = null,
        private readonly ?TorrentMetainfoStore $metainfoStore = null,
    ) {
    }

    /**
     * Fichier .torrent à télécharger, prêt pour une réponse binaire.
     *
     * @return array{content: string, filename: string}
     * @throws NotFoundException
     */
    public function metainfo(int $torrentId, int $userId): array
    {
        // Le masquage adulte vaut aussi pour le téléchargement : sans quoi un
        // membre qui le refuse dans le catalogue récupérerait le fichier par
        // l'URL directe.
        $torrent = $this->torrents->findActiveById(
            $torrentId,
            $userId > 0 && $this->preferences->enabled($userId, 'display.hide_adult'),
        ) ?? throw new NotFoundException();

        return $this->assemble($torrent, $torrentId, $userId, true);
    }

    /**
     * Fichier .torrent d'un envoi encore en attente, pour son auteur seul.
     *
     * Sans lui, un membre dont le torrent est bloqué faute de seed n'a aucun
     * moyen de récupérer le fichier depuis le site : il doit le retrouver sur
     * sa propre machine, et la validation reste bloquée s'il l'a perdu.
     *
     * Aucune obligation de seed n'est ouverte : on ne se doit rien à soi-même.
     *
     * @return array{content: string, filename: string}
     * @throws NotFoundException
     */
    public function pendingMetainfo(int $torrentId, int $userId): array
    {
        $torrent = $this->torrents->findPendingById($torrentId);

        // Même réponse qu'un identifiant inexistant : le contraire révélerait
        // l'existence des envois des autres membres.
        if ($torrent === null || (int) ($torrent['uploader_id'] ?? 0) !== $userId || $userId <= 0) {
            throw new NotFoundException();
        }

        return $this->assemble($torrent, $torrentId, $userId, false);
    }

    /**
     * @param array<string, mixed> $torrent
     * @return array{content: string, filename: string}
     */
    private function assemble(array $torrent, int $torrentId, int $userId, bool $registerHitAndRun): array
    {
        $passkey = $this->credentials->passkey($userId);

        if ($passkey === null) {
            throw new ForbiddenException('Impossible de générer un fichier sans clé d\'annonce.');
        }

        $isPublic = (int) ($torrent['is_public'] ?? 0) === 1;
        $siteUrls = $this->announceUrls->forPasskey($passkey);

        if ($siteUrls === []) {
            throw new ForbiddenException('Le tracker n\'est pas configuré pour le téléchargement.');
        }

        // Un torrent public garde ses trackers d'origine : c'est son swarm, et
        // sans eux le fichier reconstruit ne trouverait personne. Le tracker du
        // site s'y ajoute pour que le ratio du membre soit bien compté.
        $announceUrls = $isPublic
            ? [...$this->originalAnnounceUrls($torrent), ...$siteUrls]
            : $siteUrls;


        // Le dictionnaire d'origine, s'il a été conservé : lui seul porte les
        // empreintes de pièces, donc le contenu réel. On ne le réécrit jamais
        // — la moindre modification change l'info_hash, et le fichier n'est
        // alors plus le torrent qu'il prétend être.
        $rawInfo = $this->metainfoStore?->get((string) $torrent['info_hash']);

        if ($rawInfo !== null) {
            $contenu = $this->wrap($rawInfo, $announceUrls);
        } else {
            // Publications antérieures au stockage, et catalogue de
            // démonstration : rien de réel à servir, on reconstruit une
            // enveloppe cohérente faute de mieux.
            $files = $this->files->listForTorrent($torrentId);

            $metainfo = ['announce' => $announceUrls[0]];

            if (count($announceUrls) > 1) {
                $metainfo['announce-list'] = array_map(static fn (string $url): array => [$url], $announceUrls);
            }

            $metainfo['info'] = $this->buildInfo(
                (string) $torrent['title'],
                (string) $torrent['info_hash'],
                array_map(static fn (array $file): string => (string) $file['path'], $files),
                array_map(static fn (array $file): int => (int) $file['size_bytes'], $files),
                $isPublic,
            );

            $contenu = BencodeEncoder::encode($metainfo);
        }

        // Le téléchargement est effectif. La décision d'ouvrir (ou non) une
        // obligation de seed appartient au service H&R : torrent public,
        // torrent supprimé entre-temps, freeleech (global, personnel ou posé
        // sur le torrent) — le point d'appel n'a pas à re-trancher.
        if ($registerHitAndRun) {
            $this->hitAndRun?->registerOnDownload($torrentId, $userId);
        }

        return [
            'content' => $contenu,
            'filename' => $this->sanitizeName((string) $torrent['title']) . '.torrent',
        ];
    }

    /**
     * Enveloppe un dictionnaire `info` intact dans un fichier .torrent.
     *
     * Les octets du dictionnaire sont recopiés tels quels, sans passer par
     * l'encodeur : ré-encoder réordonnerait les clés et changerait
     * l'info_hash. Seule l'enveloppe — l'annonce — est écrite par nous.
     *
     * @param list<string> $announceUrls
     */
    private function wrap(string $rawInfo, array $announceUrls): string
    {
        $bencode = static fn (string $valeur): string => strlen($valeur) . ':' . $valeur;

        $sortie = 'd' . $bencode('announce') . $bencode($announceUrls[0]);

        if (count($announceUrls) > 1) {
            $sortie .= $bencode('announce-list') . 'l';

            foreach ($announceUrls as $url) {
                $sortie .= 'l' . $bencode($url) . 'e';
            }

            $sortie .= 'e';
        }

        // « created by » et « creation date » viendraient après « info » dans
        // l'ordre alphabétique : les omettre évite d'avoir à les insérer au
        // bon endroit, et aucun client n'en a besoin.
        return $sortie . $bencode('info') . $rawInfo . 'e';
    }

    /**
     * Annonceurs publics d'origine, relus depuis ce que la publication avait
     * conservé.
     *
     * @param array<string, mixed> $torrent
     * @return list<string>
     */
    private function originalAnnounceUrls(array $torrent): array
    {
        $decoded = json_decode((string) ($torrent['announce_urls'] ?? '[]'), true);

        if (!is_array($decoded)) {
            return [];
        }

        return array_values(array_filter(
            array_map('strval', $decoded),
            static fn (string $url): bool => $url !== '',
        ));
    }

    public function toggleFavorite(int $torrentId, int $userId): bool
    {
        if ($this->torrents->findActiveById($torrentId) === null) {
            throw new NotFoundException();
        }

        return $this->favorites->toggle($userId, $torrentId);
    }

    /**
     * @return int Identifiant du commentaire créé.
     * @throws NotFoundException
     */
    public function comment(int $torrentId, int $userId, string $content): int
    {
        $torrent = $this->torrents->findActiveById($torrentId) ?? throw new NotFoundException();

        $id = $this->comments->add($torrentId, $userId, $content, $this->renderer->render($content));

        // Celui qui publie a le plus de raisons de suivre ce qu'on dit de sa
        // mise en ligne : une question sans réponse décourage le suivant.
        $this->notifications->notify(
            (int) $torrent['uploader_id'],
            'torrent.comment',
            sprintf('Nouveau commentaire sur « %s »', (string) $torrent['title']),
            '/torrents/' . $torrentId,
            $userId,
            'torrent',
            $torrentId,
        );

        return $id;
    }

    /**
     * Répond à un commentaire racine du torrent.
     *
     * L'imbrication est limitée à un niveau : on ne répond qu'à un commentaire,
     * jamais à une réponse, pour que le fil reste lisible.
     *
     * @return int Identifiant de la réponse créée.
     * @throws NotFoundException
     */
    public function replyToComment(int $torrentId, int $parentId, int $userId, string $content): int
    {
        if ($this->torrents->findActiveById($torrentId) === null) {
            throw new NotFoundException();
        }

        $parent = $this->comments->findForTorrent($parentId, $torrentId) ?? throw new NotFoundException();

        if ($parent['parent_id'] !== null) {
            throw new ForbiddenException('Une réponse se fait à un commentaire, pas à une réponse.');
        }

        return $this->comments->addReply(
            $torrentId,
            $parentId,
            $userId,
            $content,
            $this->renderer->render($content),
        );
    }

    /**
     * Bascule le vote « Utile » sur un commentaire du torrent.
     *
     * Voter son propre commentaire n'aurait aucun sens — comme pour les
     * réactions du forum, c'est interdit. Le vote et le compteur du
     * commentaire évoluent dans la même transaction.
     *
     * @return bool true si le vote est posé, false s'il est retiré.
     * @throws NotFoundException
     */
    public function toggleCommentVote(int $torrentId, int $commentId, int $userId): bool
    {
        if ($this->torrents->findActiveById($torrentId) === null) {
            throw new NotFoundException();
        }

        $comment = $this->comments->findForTorrent($commentId, $torrentId) ?? throw new NotFoundException();

        if ((int) $comment['user_id'] === $userId) {
            throw new ForbiddenException('Vous ne pouvez pas voter votre propre commentaire.');
        }

        return $this->connection->transaction(function () use ($commentId, $userId): bool {
            if ($this->votes->has($commentId, $userId)) {
                $this->votes->remove($commentId, $userId);
                $this->votes->adjustVoteCount($commentId, -1);

                return false;
            }

            $this->votes->add($commentId, $userId);
            $this->votes->adjustVoteCount($commentId, 1);

            return true;
        });
    }

    /**
     * Nombre de votes « Utile » d'un commentaire.
     */
    public function commentVoteCount(int $commentId): int
    {
        return $this->votes->countForComment($commentId);
    }

    /**
     * Retire un torrent du tracker.
     *
     * Sans cela, une release retirée du catalogue continuerait d'être annoncée
     * et son trafic de compter dans les ratios.
     */
    public function unregisterFromTracker(int $torrentId): void
    {
        $this->sync->removeTorrent($torrentId);
    }

    /**
     * Enregistre un torrent en ligne auprès du tracker ; vrai si le tracker a
     * confirmé. Un refus est repris par la tâche planifiée `tracker-retry`.
     */
    public function registerWithTracker(int $torrentId): bool
    {
        $torrent = $this->torrents->findActiveById($torrentId);

        if ($torrent === null) {
            return false;
        }

        return $this->sync->registerTorrent(
            (string) $torrent['info_hash'],
            $torrentId,
            (int) ($torrent['is_freeleech'] ?? 0) === 1,
            (int) ($torrent['is_public'] ?? 0) === 1,
        );
    }

    /**
     * Fait connaître un torrent **en attente** au tracker.
     *
     * La validation exige que l'auteur seede : impossible s'il ne peut pas
     * annoncer. Le torrent est donc poussé dès l'upload, avec son marquage
     * (freeleech, public) — le tracker accepte l'annonce de l'auteur sans
     * rien rendre public, puisque le hash n'est visible de personne tant que
     * la fiche n'est pas en ligne.
     */
    public function registerPendingWithTracker(int $torrentId): bool
    {
        $torrent = $this->publications?->find($torrentId);

        if ($torrent === null) {
            return false;
        }

        return $this->sync->registerTorrent(
            (string) $torrent['info_hash'],
            $torrentId,
            (int) ($torrent['is_freeleech'] ?? 0) === 1,
            (int) ($torrent['is_public'] ?? 0) === 1,
        );
    }

    /**
     * @param list<string> $paths
     * @param list<int> $sizes
     * @return array<string, mixed> Dictionnaire info prêt pour le bencode.
     */
    private function buildInfo(string $title, string $infoHash, array $paths, array $sizes, bool $isPublic): array
    {
        $info = [
            'name' => $title,
            'piece length' => self::PIECE_LENGTH,
            'pieces' => $this->pieces($infoHash, array_sum($sizes)),
            // Un torrent public reste ouvert : le drapeau privé fermerait le
            // client aux pairs des trackers publics, et à DHT/PEX quand ils
            // annoncent. Le tracker du site compte le ratio sans ce drapeau.
            'private' => $isPublic ? 0 : 1,
        ];

        if (count($paths) === 1) {
            $info['length'] = $sizes[0];
        } else {
            $info['files'] = array_map(
                static fn (string $path, int $size): array => [
                    'path' => explode('/', $path),
                    'length' => $size,
                ],
                $paths,
                $sizes,
            );
        }

        return $info;
    }

    /**
     * Empreintes de pièces déterministes dérivées de l'info_hash. Le contenu
     * réel n'existe pas côté site (le seed de démo est synthétique) : les
     * pièces doivent rester stables pour que le .torrent soit cohérent d'une
     * génération à l'autre, mais n'ont pas de valeur de contenu.
     */
    private function pieces(string $infoHash, int $totalBytes): string
    {
        $count = max(1, (int) ceil($totalBytes / self::PIECE_LENGTH));
        $pieces = '';

        for ($i = 0; $i < $count; ++$i) {
            $pieces .= sha1($infoHash . ':' . $i, true);
        }

        return $pieces;
    }

    /**
     * @return list<string>
     */
    private function sanitizeName(string $name): string
    {
        $name = preg_replace('/[^\p{L}\p{N} _.-]+/u', '-', $name) ?? $name;
        $name = trim($name, " \t\n\r\0\x0B-_");

        return $name === '' ? 'torrent' : mb_substr($name, 0, 120, 'UTF-8');
    }
}
