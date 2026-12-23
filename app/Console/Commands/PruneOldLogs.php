<?php

namespace App\Console\Commands;

use App\Models\ApiLog;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Spatie\Activitylog\Models\Activity;

/**
 * Deletes the usage log and the activity log past the retention window of
 * `snapsbrew.log_retention_days`.
 *
 * Only the default activity log is deleted. The `instance-admin` log is the
 * audit trail of the administrators, so this command never touches it.
 *
 * The two tables have no index on `created_at`. One large DELETE locks each
 * row that it reads, and a render that writes its log then waits. The command
 * reads the ids first and deletes them in small batches by primary key.
 */
class PruneOldLogs extends Command
{
    private const BATCH_SIZE = 1000;

    protected $signature = 'logs:prune';

    protected $description = 'Delete usage logs and activity logs past the retention window.';

    public function handle(): int
    {
        $days = (int) config('snapsbrew.log_retention_days');

        if ($days <= 0) {
            $this->info('The log retention is off. Nothing is deleted.');

            return self::SUCCESS;
        }

        $usage = $this->prune(ApiLog::query(), $days);
        $activity = $this->prune(
            Activity::query()->where('log_name', config('activitylog.default_log_name', 'default')),
            $days,
        );

        $this->info("Deleted {$usage} usage log(s) and {$activity} activity log(s) older than {$days} days.");

        return self::SUCCESS;
    }

    /**
     * @param  Builder<covariant \Illuminate\Database\Eloquent\Model>  $logs
     */
    private function prune(Builder $logs, int $days): int
    {
        $logs->where('created_at', '<', now()->subDays($days));

        $deleted = 0;
        $lastId = 0;

        while (true) {
            $ids = (clone $logs)
                ->where('id', '>', $lastId)
                ->orderBy('id')
                ->limit(self::BATCH_SIZE)
                ->pluck('id');

            if ($ids->isEmpty()) {
                return $deleted;
            }

            $deleted += $logs->getModel()->newQuery()->whereKey($ids)->delete();
            $lastId = $ids->last();
        }
    }
}
