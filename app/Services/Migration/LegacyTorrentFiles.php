<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Migration;

use AtlasTorrent\Core\Exceptions\UploadException;
use AtlasTorrent\Core\Media\ImageOptimizer;
use AtlasTorrent\Repositories\TorrentScreenshotRepository;
use AtlasTorrent\Services\Torrent\TorrentFileReader;
use Throwable;

/**
 * Fichiers gardés de l'ancien site : le .torrent d'une fiche et son image.
 *
 * Les noms de fichier viennent de la base de l'ancien site : seul leur nom
 * de base est utilisé, dans le dossier configuré.
 */
final class LegacyTorrentFiles
{
    public function __construct(
        private readonly TorrentScreenshotRepository $screenshots,
        private readonly ImageOptimizer $posters,
        private readonly string $torrentsPath,
        private readonly string $imagesPath,
    ) {
    }

    /**
     * Image de la fiche de l'ancien site, en première capture. Un bonus : son
     * absence ne fait jamais échouer la reprise.
     *
     * @param array<string, mixed> $legacy
     */
    public function attachPoster(int $torrentId, array $legacy): void
    {
        $file = basename(trim((string) ($legacy['image_path'] ?? '')));

        if ($file === '' || $this->imagesPath === '') {
            return;
        }

        $path = rtrim($this->imagesPath, '/') . '/' . $file;

        if (!is_file($path)) {
            return;
        }

        try {
            $this->screenshots->attach($torrentId, $this->posters->optimize($path), 0);
        } catch (Throwable) {
            // Image illisible : la fiche reste sans affiche.
        }
    }

    /**
     * @param array<string, mixed> $legacy
     * @throws UploadException
     */
    public function read(array $legacy, string $label): string
    {
        $file = basename(trim((string) ($legacy['file'] ?? '')));

        if ($file === '' || $file === '.' || $this->torrentsPath === '') {
            throw new UploadException("Fichier .torrent introuvable pour « {$label} ».");
        }

        $path = rtrim($this->torrentsPath, '/') . '/' . $file;
        $contents = is_file($path)
            ? @file_get_contents($path, length: TorrentFileReader::MAX_LEGACY_BYTES + 1)
            : false;

        if ($contents === false || $contents === '') {
            throw new UploadException("Fichier .torrent introuvable pour « {$label} ».");
        }

        return $contents;
    }
}
