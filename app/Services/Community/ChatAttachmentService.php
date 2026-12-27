<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Community;

use AtlasTorrent\Core\Config;
use AtlasTorrent\Core\Exceptions\NotFoundException;
use AtlasTorrent\Core\Exceptions\UploadException;
use AtlasTorrent\Core\Media\ImageOptimizer;
use AtlasTorrent\Repositories\ChatAttachmentRepository;

/**
 * Images du chat global.
 *
 * Même chaîne que le forum et le chat staff : l'image déposée est recompressée
 * en WebP (ImageOptimizer), ce qui retire les métadonnées (position GPS
 * comprise) et garantit que le fichier servi est bien une image. Le dossier
 * est dédié au chat. Une image vit autant que son message : retirée à la
 * suppression, à la purge de rétention, ou si son compte a disparu.
 */
final class ChatAttachmentService
{
    private const FILENAME_PATTERN = '/^[a-f0-9]{32}\.webp$/';

    /** Un fichier jamais rattaché à un message est laissé un jour, puis balayé. */
    private const ORPHAN_AGE = 86400;

    public function __construct(
        private readonly ChatAttachmentRepository $attachments,
        private readonly ImageOptimizer $optimizer,
        private readonly Config $config,
        private readonly string $directory,
    ) {
    }

    /**
     * Valide et recompresse l'image déposée ; rien n'est rattaché encore.
     *
     * @param array<string, mixed> $file Entrée $_FILES, non fiable.
     * @return array{filename: string, width: int, height: int}
     * @throws UploadException
     */
    public function store(array $file): array
    {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw new UploadException('Aucune image reçue ou transfert interrompu.');
        }

        $max = (int) $this->config->get('site.uploads.chat.max_bytes', 5 * 1024 * 1024);

        if ((int) ($file['size'] ?? 0) > $max) {
            throw new UploadException(sprintf('L’image dépasse %d Mo.', intdiv($max, 1024 * 1024)));
        }

        $tmp = (string) ($file['tmp_name'] ?? '');

        if ($tmp === '' || !is_uploaded_file($tmp)) {
            throw new UploadException('Le fichier envoyé n’est pas valide.');
        }

        $image = $this->optimizer->optimize($tmp);

        return ['filename' => $image['filename'], 'width' => $image['width'], 'height' => $image['height']];
    }

    /**
     * @param array{filename: string, width: int, height: int} $image
     */
    public function attach(int $messageId, array $image): void
    {
        $this->attachments->add($messageId, $image);
    }

    /**
     * Images des messages donnés, indexées par message.
     *
     * @param array<int, int> $messageIds
     * @return array<int, array{filename: string, width: int, height: int}>
     */
    public function forMessages(array $messageIds): array
    {
        return $this->attachments->forMessages($messageIds);
    }

    /**
     * Chemin disque d'un fichier, vérifié contre la base.
     *
     * @throws NotFoundException
     */
    public function pathFor(string $filename): string
    {
        if (preg_match(self::FILENAME_PATTERN, $filename) !== 1 || !$this->attachments->hasFile($filename)) {
            throw new NotFoundException('Image introuvable.');
        }

        $path = $this->directory . '/' . $filename;

        if (!is_file($path) || !is_readable($path)) {
            throw new NotFoundException('Image introuvable.');
        }

        return $path;
    }

    /** Retire du disque l'image d'un message, avant que celui-ci soit supprimé. */
    public function removeFileOf(int $messageId): void
    {
        $nom = $this->attachments->filenameOf($messageId);

        if ($nom !== null) {
            $this->unlink($nom);
        }
    }

    /** Retire du disque les images des messages qui dépassent la rétention. */
    public function removeFilesOlderThan(int $days): int
    {
        $noms = $this->attachments->filenamesOlderThan($days);

        foreach ($noms as $nom) {
            $this->unlink($nom);
        }

        return count($noms);
    }

    /**
     * Balaye les fichiers sans ligne en base : envoi interrompu, ou compte
     * supprimé (ses messages partent en cascade, pas les fichiers).
     */
    public function purgeOrphans(): int
    {
        clearstatcache();
        $retires = 0;

        foreach (glob($this->directory . '/*.webp') ?: [] as $chemin) {
            $nom = basename($chemin);

            if (preg_match(self::FILENAME_PATTERN, $nom) !== 1
                || time() - (int) filemtime($chemin) < self::ORPHAN_AGE
                || $this->attachments->hasFile($nom)) {
                continue;
            }

            $this->unlink($nom);
            $retires++;
        }

        return $retires;
    }

    private function unlink(string $filename): void
    {
        if (preg_match(self::FILENAME_PATTERN, $filename) === 1 && is_file($this->directory . '/' . $filename)) {
            @unlink($this->directory . '/' . $filename);
        }
    }
}
