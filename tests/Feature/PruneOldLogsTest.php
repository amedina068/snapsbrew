<?php

namespace Tests\Feature;

use App\Models\ApiLog;
use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class PruneOldLogsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-23 12:00:00');
    }

    public function test_it_deletes_only_the_logs_past_the_retention_window(): void
    {
        $user = User::factory()->create();
        $oldUsage = $this->usage($user, 91);
        $recentUsage = $this->usage($user, 89);
        $oldActivity = $this->activity('default', 91);
        $recentActivity = $this->activity('default', 89);

        $this->artisan('logs:prune')
            ->expectsOutputToContain('Deleted 1 usage log(s) and 1 activity log(s) older than 90 days.')
            ->assertSuccessful();

        $this->assertModelMissing($oldUsage);
        $this->assertModelExists($recentUsage);
        $this->assertModelMissing($oldActivity);
        $this->assertModelExists($recentActivity);
    }

    public function test_it_keeps_the_audit_trail_of_the_administrators(): void
    {
        $audit = $this->activity('instance-admin', 400);

        $this->artisan('logs:prune')->assertSuccessful();

        $this->assertModelExists($audit);
    }

    public function test_it_deletes_more_rows_than_one_batch_holds(): void
    {
        $user = User::factory()->create();
        $row = $this->usage($user, 91)->getAttributes();
        unset($row['id']);

        foreach (array_chunk(range(1, 1100), 100) as $chunk) {
            ApiLog::query()->insert(array_map(fn ($i) => ['uuid' => "row-{$i}"] + $row, $chunk));
        }

        $this->artisan('logs:prune')->assertSuccessful();

        $this->assertSame(0, ApiLog::query()->count());
    }

    public function test_a_retention_of_zero_keeps_every_log(): void
    {
        config(['snapsbrew.log_retention_days' => 0]);
        $usage = $this->usage(User::factory()->create(), 400);

        $this->artisan('logs:prune')->assertSuccessful();

        $this->assertModelExists($usage);
    }

    public function test_the_prune_runs_every_day(): void
    {
        $events = collect(app(Schedule::class)->events())
            ->filter(fn ($event) => str_ends_with((string) $event->command, ' logs:prune'));

        $this->assertCount(1, $events);
        $this->assertSame('30 7 * * *', $events->first()->expression);
    }

    private function usage(User $user, int $daysOld): ApiLog
    {
        return ApiLog::factory()->create(['user_id' => $user->id, 'created_at' => now()->subDays($daysOld)]);
    }

    private function activity(string $log, int $daysOld): Activity
    {
        $activity = activity($log)->log('created');
        $activity->forceFill(['created_at' => now()->subDays($daysOld)])->save();

        return $activity;
    }
}
