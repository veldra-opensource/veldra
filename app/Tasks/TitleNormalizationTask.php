<?php

declare(strict_types=1);

namespace AtlasTorrent\Tasks;

use AtlasTorrent\Core\Scheduler\Task;
use AtlasTorrent\Services\Torrent\TitleNormalizationService;

/**
 * Remet les titres du catalogue à la convention du site.
 *
 * Par petits lots, et seulement quand la correction ne change rien au sens
 * du titre : le service refuse tout ce qui perdrait ou inventerait une
 * étiquette. Chaque correction est journalisée avec le titre précédent.
 */
final class TitleNormalizationTask implements Task
{
    public function __construct(
        private readonly TitleNormalizationService $titles,
    ) {
    }

    public function name(): string
    {
        return 'title-normalization';
    }

    public function interval(): int
    {
        return 30;
    }

    public function run(): string
    {
        $compte = $this->titles->run(25);

        return sprintf('%d titre(s) examiné(s), %d corrigé(s)', $compte['examinees'], $compte['corrigees']);
    }
}
