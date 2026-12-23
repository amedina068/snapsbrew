<?php

namespace Tests\Feature;

use Illuminate\Console\Scheduling\Schedule;
use Tests\TestCase;

class PruneFailedJobsScheduleTest extends TestCase
{
    public function test_the_prune_of_failed_jobs_runs_every_day_and_keeps_30_days(): void
    {
        $events = collect(app(Schedule::class)->events())
            ->filter(fn ($event) => str_ends_with((string) $event->command, ' queue:prune-failed --hours=720'));

        $this->assertCount(1, $events);
        $this->assertSame('0 7 * * *', $events->first()->expression);
    }
}
