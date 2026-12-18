<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Torrent;

use AtlasTorrent\Core\Config;
use AtlasTorrent\Core\Exceptions\UploadException;
use AtlasTorrent\Core\Media\ImageOptimizer;
use AtlasTorrent\Repositories\TorrentScreenshotRepository;

/**
 * Captures d'écran des torrents : dépôt et diffusion.
 *
 * Toute image déposée est réencodée en WebP par ImageOptimizer — le fichier
 * envoyé n'est jamais servi tel quel, ce qui écarte d'un coup les charges
 * cachées dans les métadonnées EXIF et les formats déguisés.
 *
 * À la diffusion, le nom disque est borné au motif 32 hex + .webp et son
 * existence vérifiée en base : aucun chemin ne peut être construit depuis une
 * entrée utilisateur.
 */
final class TorrentScreenshotService
{
    /** Motif des noms disque produits par ImageOptimizer. */
    private const FILENAME_PATTERN = '/^[a-f0-9]{32}\.webp$/';

    public function __construct(
        private readonly TorrentScreenshotRepository $screenshots,
        private readonly ImageOptimizer $optimizer,
        private readonly Config $config,
        private readonly string $directory,
    ) {
    }

    /**
     * Nombre maximal de captures acceptées par torrent.
     */
    public function maxPerTorrent(): int
    {
        return max(1, (int) $this->config->get('site.uploads.screens.max_per_torrent', 8));
    }

    /**
     * Refuse d'avance des captures qui ne pourraient pas être enregistrées.
     *
     * Les captures sont traitées après la publication : sans cette vérification
     * préalable, un serveur incapable de produire du WebP publiait le torrent
     * sans ses images, et le membre ne l'apprenait qu'après coup.
     *
     * @param array<int, array<string, mixed>> $files Entrées $_FILES normalisées.
     * @throws UploadException
     */
    public function assertAcceptable(array $files): void
    {
        $envoyees = array_filter(
            $files,
            static fn (array $file): bool => ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE,
        );

        if ($envoyees === []) {
            return;
        }

        $this->optimizer->assertAvailable();

        if (count($envoyees) > $this->maxPerTorrent()) {
            throw new UploadException(sprintf('Pas plus de %d captures d’écran.', $this->maxPerTorrent()));
        }
    }

    /**
     * Encode et ajoute des captures à la suite de celles du torrent.
     *
     * Les fichiers sont écrits avant l'insertion en base ; en cas d'échec en
     * cours de route, ceux déjà produits sont retirés du disque, faute de quoi
     * ils y resteraient orphelins pour toujours. Le plafond porte sur le total
     * du torrent, captures déjà présentes comprises.
     *
     * @param array<int, array<string, mixed>> $files Entrées $_FILES normalisées.
     * @throws UploadException
     */
    public function append(int $torrentId, array $files): void
    {
        $retenus = array_values(array_filter(
            $files,
            static fn (array $file): bool => ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE,
        ));

        if ($retenus === []) {
            return;
        }

        $existantes = count($this->screenshots->listForTorrent($torrentId));

        if ($existantes + count($retenus) > $this->maxPerTorrent()) {
            throw new UploadException(sprintf(
                'Pas plus de %d captures d’écran.',
                $this->maxPerTorrent(),
            ));
        }

        $produits = [];

        try {
            foreach ($retenus as $file) {
                if (($file['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) {
                    throw new UploadException('L’envoi d’une capture a échoué.');
                }

                $chemin = (string) ($file['tmp_name'] ?? '');

                if ($chemin === '' || !is_uploaded_file($chemin)) {
                    throw new UploadException('Capture d’écran introuvable.');
                }

                $produits[] = $this->optimizer->optimize($chemin);
            }
        } catch (UploadException $erreur) {
            foreach ($produits as $image) {
                @unlink($this->directory . '/' . $image['filename']);
            }

            throw $erreur;
        }

        $depart = $this->screenshots->nextPosition($torrentId);

        foreach ($produits as $rang => $image) {
            $this->screenshots->attach($torrentId, $image, $depart + $rang);
        }
    }

    /**
     * Ajoute des images obtenues par le serveur (affiche TMDB), dans la limite
     * des places restantes : une image en trop est laissée de côté, pas une
     * raison de refuser une publication déjà faite.
     *
     * @param array<int, string> $contents Octets bruts de chaque image.
     * @return int Nombre d'images ajoutées.
     * @throws UploadException
     */
    public function appendImages(int $torrentId, array $contents): int
    {
        $places = $this->maxPerTorrent() - count($this->screenshots->listForTorrent($torrentId));
        $contents = array_slice(array_values($contents), 0, max(0, $places));
        $depart = $this->screenshots->nextPosition($torrentId);
        $ajoutees = 0;

        foreach ($contents as $octets) {
            $temporaire = tempnam(sys_get_temp_dir(), 'veldra-img-');

            if ($temporaire === false) {
                throw new UploadException('Impossible de préparer l’image.');
            }

            try {
                file_put_contents($temporaire, $octets);
                $image = $this->optimizer->optimize($temporaire);
            } finally {
                @unlink($temporaire);
            }

            $this->screenshots->attach($torrentId, $image, $depart + $ajoutees);
            ++$ajoutees;
        }

        return $ajoutees;
    }

    /**
     * Ajoute l'affiche d'un film après les captures, sans tenir compte du
     * plafond : il borne ce que les membres envoient, pas l'affiche du film.
     * Elle passe en dernier, la première image restant celle du survol.
     *
     * @throws UploadException
     */
    public function appendPoster(int $torrentId, string $octets): void
    {
        $temporaire = tempnam(sys_get_temp_dir(), 'veldra-img-');

        if ($temporaire === false) {
            throw new UploadException('Impossible de préparer l’image.');
        }

        try {
            file_put_contents($temporaire, $octets);
            $image = $this->optimizer->optimize($temporaire);
        } finally {
            @unlink($temporaire);
        }

        $this->screenshots->attach($torrentId, $image, $this->screenshots->nextPosition($torrentId));
    }

    /**
     * Captures d'un torrent, dans l'ordre d'affichage.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listFor(int $torrentId): array
    {
        return $this->screenshots->listForTorrent($torrentId);
    }

    /**
     * Retire des captures d'un torrent, en base puis sur disque.
     *
     * Seuls les noms qui appartiennent bien à ce torrent sont supprimés : un
     * nom envoyé par le formulaire n'est jamais pris pour acquis.
     *
     * @param array<int, string> $filenames
     */
    public function remove(int $torrentId, array $filenames): void
    {
        foreach (array_unique($filenames) as $filename) {
            if (preg_match(self::FILENAME_PATTERN, $filename) !== 1) {
                continue;
            }

            if ($this->screenshots->detach($torrentId, $filename)) {
                @unlink($this->directory . '/' . $filename);
            }
        }
    }

    /**
     * Chemin disque d'une capture à diffuser, ou null si inconnue.
     */
    public function pathFor(string $filename): ?string
    {
        if (preg_match(self::FILENAME_PATTERN, $filename) !== 1) {
            return null;
        }

        $row = $this->screenshots->findBy(['filename' => $filename]);

        if ($row === null) {
            return null;
        }

        $path = $this->directory . '/' . $filename;

        return is_file($path) ? $path : null;
    }
}
