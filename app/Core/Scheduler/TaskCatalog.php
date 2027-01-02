<?php

declare(strict_types=1);

namespace AtlasTorrent\Core\Scheduler;

use AtlasTorrent\Tasks\AttachmentCleanupTask;
use AtlasTorrent\Tasks\BackupTask;
use AtlasTorrent\Tasks\ChatPurgeTask;
use AtlasTorrent\Tasks\EventClosureTask;
use AtlasTorrent\Tasks\ForumCountersTask;
use AtlasTorrent\Tasks\FreeleechExpiryTask;
use AtlasTorrent\Tasks\HitAndRunTask;
use AtlasTorrent\Tasks\PromotionTask;
use AtlasTorrent\Tasks\PublicScrapeTask;
use AtlasTorrent\Tasks\RatioAlertTask;
use AtlasTorrent\Tasks\RestrictionDecayTask;
use AtlasTorrent\Tasks\SeedReminderTask;
use AtlasTorrent\Tasks\SeedPublicationTask;
use AtlasTorrent\Tasks\SessionPurgeTask;
use AtlasTorrent\Tasks\StaffChatPurgeTask;
use AtlasTorrent\Tasks\SwarmHistoryTask;
use AtlasTorrent\Tasks\SwarmRescueTask;
use AtlasTorrent\Tasks\ExclusiveExpiryTask;
use AtlasTorrent\Tasks\MusicCoverTask;
use AtlasTorrent\Tasks\TitleNormalizationTask;
use AtlasTorrent\Tasks\TmdbBackfillTask;
use AtlasTorrent\Tasks\TmdbPosterTask;
use AtlasTorrent\Tasks\TorrentSwarmTask;
use AtlasTorrent\Tasks\TrackerReconcileTask;
use AtlasTorrent\Tasks\TrackerRetryTask;
use AtlasTorrent\Tasks\TrackerStatsTask;
use AtlasTorrent\Tasks\UnseededRejectionTask;
use AtlasTorrent\Tasks\WarningExpiryTask;

/**
 * Liste des tâches planifiées, de la plus fréquente à la moins fréquente.
 *
 * Source unique : `bin/cron` les inscrit, l'écran d'état du staff les relit.
 * Deux listes tenues à la main finissaient par diverger — et une tâche oubliée
 * d'un côté est une tâche qu'on croit surveillée alors qu'elle ne tourne plus.
 */
final class TaskCatalog
{
    /** @var list<class-string<Task>> */
    public const CLASSES = [
        TrackerRetryTask::class,
        TrackerReconcileTask::class,
        TrackerStatsTask::class,
        TorrentSwarmTask::class,
        EventClosureTask::class,
        WarningExpiryTask::class,
        FreeleechExpiryTask::class,
        PublicScrapeTask::class,
        SwarmHistoryTask::class,
        SwarmRescueTask::class,
        HitAndRunTask::class,
        SeedPublicationTask::class,
        SeedReminderTask::class,
        UnseededRejectionTask::class,
        RestrictionDecayTask::class,
        RatioAlertTask::class,
        PromotionTask::class,
        AttachmentCleanupTask::class,
        StaffChatPurgeTask::class,
        ChatPurgeTask::class,
        SessionPurgeTask::class,
        ForumCountersTask::class,
        TmdbBackfillTask::class,
        TmdbPosterTask::class,
        MusicCoverTask::class,
        TitleNormalizationTask::class,
        ExclusiveExpiryTask::class,
        BackupTask::class,
    ];
}
