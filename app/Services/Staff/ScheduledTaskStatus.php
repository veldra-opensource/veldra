<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Staff;

use AtlasTorrent\Core\Cache\CacheInterface;
use AtlasTorrent\Core\Container;
use AtlasTorrent\Core\Scheduler\Task;
use AtlasTorrent\Core\Scheduler\TaskCatalog;

/**
 * État des tâches planifiées, pour l'écran du staff.
 *
 * Le planificateur note la dernière exécution de chaque tâche dans le cache ;
 * cette lecture est la seule trace qu'un membre du staff puisse consulter.
 * Sans elle, un cron arrêté ne se voit qu'aux conséquences — des points de
 * seed qui ne tombent plus, des sauvegardes qui n'existent pas — et il faut
 * des jours pour s'en apercevoir.
 *
 * Chaque tâche est construite ici : celle qui refuse de se construire est le
 * signal le plus précoce qu'on puisse avoir, puisque le cron l'écarte en
 * silence.
 */
final class ScheduledTaskStatus
{
    /** Au-delà de ce multiple de son intervalle, une tâche est en retard. */
    private const LATE_FACTOR = 3;

    /** En deçà, une tâche très fréquente garde une marge de tolérance. */
    private const LATE_FLOOR_MINUTES = 5;

    public function __construct(
        private readonly CacheInterface $cache,
        private readonly Container $container,
    ) {
    }

    /**
     * Une ligne par tâche, dans l'ordre du cron.
     *
     * @return list<array{name: string, interval: int, last: ?int, late: bool, error: ?string}>
     */
    public function rows(): array
    {
        $rows = [];

        foreach (TaskCatalog::CLASSES as $class) {
            $rows[] = $this->row($class);
        }

        return $rows;
    }

    /**
     * Nombre de tâches en retard ou impossibles à construire.
     *
     * Lu à chaque ouverture du hub de modération pour décider d'une alerte :
     * construire les vingt et une tâches à chaque fois coûterait plus cher que
     * l'alerte ne rapporte. Une minute de cache suffit — une panne de cron se
     * compte en heures, pas en secondes.
     */
    public function problemCount(): int
    {
        return (int) $this->cache->remember('cron:problems', 60, function (): int {
            $count = 0;

            foreach ($this->rows() as $row) {
                if ($row['late'] || $row['error'] !== null) {
                    ++$count;
                }
            }

            return $count;
        });
    }

    /**
     * @param class-string<Task> $class
     *
     * @return array{name: string, interval: int, last: ?int, late: bool, error: ?string}
     */
    private function row(string $class): array
    {
        $short = substr((string) strrchr('\\' . $class, '\\'), 1);

        try {
            $task = $this->container->make($class);
        } catch (\Throwable $exception) {
            return [
                'name' => $short,
                'interval' => 0,
                'last' => null,
                'late' => true,
                'error' => $exception->getMessage(),
            ];
        }

        $name = $task->name();
        $interval = max(1, $task->interval());
        $stored = $this->cache->get('cron:last:' . $name);
        $last = $stored === null ? null : (int) $stored;

        return [
            'name' => $name,
            'interval' => $interval,
            'last' => $last,
            'late' => $this->isLate($interval, $last),
            'error' => null,
        ];
    }

    private function isLate(int $interval, ?int $last): bool
    {
        // Jamais exécutée : le cache ne garde la marque qu'un jour, donc une
        // absence vaut un retard — soit la tâche ne tourne pas, soit elle n'a
        // rien fait depuis plus longtemps que ce que l'on sait voir.
        if ($last === null) {
            return true;
        }

        $tolerance = max(self::LATE_FLOOR_MINUTES, $interval * self::LATE_FACTOR);

        return (time() - $last) > $tolerance * 60;
    }
}
