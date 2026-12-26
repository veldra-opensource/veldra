<?php

declare(strict_types=1);

namespace AtlasTorrent\Core\Exceptions;

/**
 * Refus d'un dépôt dont la place est déjà prise.
 *
 * Une place, c'est une œuvre (et son découpage pour une série) avec une
 * résolution, une source et une langue. Porte la version qui l'occupe pour
 * que l'uploader sache vers quelle fiche aller.
 */
final class VersionSlotTakenException extends UploadException
{
    public function __construct(
        private readonly int $torrentId,
        private readonly string $title,
        private readonly string $status,
        string $message,
    ) {
        parent::__construct($message);
    }

    public function torrentId(): int
    {
        return $this->torrentId;
    }

    public function title(): string
    {
        return $this->title;
    }

    public function torrentStatus(): string
    {
        return $this->status;
    }
}
