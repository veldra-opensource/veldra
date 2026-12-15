<?php

declare(strict_types=1);

use AtlasTorrent\Core\Cache\CacheInterface;
use AtlasTorrent\Core\Container;
use AtlasTorrent\Core\Scheduler\TaskCatalog;
use AtlasTorrent\Services\Staff\ScheduledTaskStatus;

/**
 * Voyant des tâches planifiées.
 *
 * Il a été écrit après deux jours de cron arrêté sans que rien ne le signale :
 * ce test vérifie surtout qu'une panne se voit, y compris celle d'une tâche
 * qui ne se construit pas.
 */
return static function (TestRunner $test): void {
    $test->suite('État des tâches planifiées');

    $cache = new class implements CacheInterface {
        /** @var array<string, string> */
        public array $values = [];

        public function get(string $key, mixed $default = null): mixed
        {
            return $this->values[$key] ?? $default;
        }

        public function put(string $key, mixed $value, int $ttl = 0): bool
        {
            $this->values[$key] = (string) $value;

            return true;
        }

        public function has(string $key): bool
        {
            return isset($this->values[$key]);
        }

        public function forget(string $key): bool
        {
            unset($this->values[$key]);

            return true;
        }

        public function flush(): bool
        {
            $this->values = [];

            return true;
        }

        public function remember(string $key, int $ttl, callable $callback): mixed
        {
            return $this->values[$key] ??= $callback();
        }

        public function increment(string $key, int $amount = 1, int $ttl = 0): int
        {
            $this->values[$key] = (string) ((int) ($this->values[$key] ?? 0) + $amount);

            return (int) $this->values[$key];
        }
    };

    $container = new Container();
    $status = new ScheduledTaskStatus($cache, $container);

    $rows = $status->rows();
    $test->same('une ligne par tâche du catalogue', count(TaskCatalog::CLASSES), count($rows));

    // Conteneur vide : aucune tâche ne se construit, tout doit être signalé.
    $test->same('tâches non constructibles signalées', count($rows), $status->problemCount());
    $test->assert('le motif de l\'échec est repris', is_string($rows[0]['error']) && $rows[0]['error'] !== '');

    // Une marque fraîche suffit à rendre une tâche « à jour ».
    $cache->values['cron:last:tracker-stats'] = (string) time();
    $container->singleton(
        AtlasTorrent\Tasks\TrackerStatsTask::class,
        static fn (): object => new class implements AtlasTorrent\Core\Scheduler\Task {
            public function name(): string
            {
                return 'tracker-stats';
            }

            public function interval(): int
            {
                return 15;
            }

            public function run(): string
            {
                return '';
            }
        },
    );

    // Repérée par son nom : la position dans le catalogue suit les intervalles
    // et bouge dès qu'une tâche plus fréquente s'ajoute.
    $ligneDe = static fn (): array => array_values(array_filter(
        $status->rows(),
        static fn (array $row): bool => $row['name'] === 'tracker-stats',
    ))[0] ?? ['name' => null, 'late' => true, 'error' => 'absente'];

    $ligne = $ligneDe();
    $test->same('tâche reconnue', 'tracker-stats', $ligne['name']);
    $test->assert('exécution fraîche → pas de retard', !$ligne['late'] && $ligne['error'] === null);

    // Une marque trop ancienne vaut un retard : trois intervalles de marge.
    $cache->values['cron:last:tracker-stats'] = (string) (time() - 60 * 60);
    $test->assert('exécution ancienne → retard', $ligneDe()['late']);
};
