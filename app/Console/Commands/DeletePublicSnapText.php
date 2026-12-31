<?php

namespace App\Console\Commands;

use App\Support\OldPublicFiles;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Deletes the stored text of old snaps. See OldPublicFiles.
 *
 * The scheduler runs it with a limit until no old file stays. A person runs
 * it with no limit to complete the work now.
 */
class DeletePublicSnapText extends Command
{
    protected $signature = 'snaps:delete-public-text
        {--limit=0 : The maximum number of files in this run. 0 reads all of them.}
        {--older-than=10 : Only files older than this number of minutes.}
        {--orphans : Look for text files that have no database row. With --force, delete them.}
        {--force : Delete the files that --orphans finds.}';

    protected $description = 'Delete the stored text of old snaps. The images stay.';

    public function handle(OldPublicFiles $files): int
    {
        if ($this->option('orphans')) {
            $orphans = $files->orphans((bool) $this->option('force'));
            $this->info("Found {$orphans['found']} text file(s) with no database row. Deleted {$orphans['deleted']}.");

            if ($orphans['found'] > $orphans['deleted']) {
                $this->warn('To delete them, run this command again with --orphans --force.');
            }

            return self::SUCCESS;
        }

        $limit = max(0, (int) $this->option('limit'));
        $result = $files->deleteText($limit, max(0, (int) $this->option('older-than')));

        $this->info("Deleted {$result['deleted']} text file(s). {$result['failed']} failed.");

        // The count reads the full media table, so the scheduled run skips it.
        if ($limit === 0) {
            $this->info(OldPublicFiles::publicText()->count().' text file(s) stay on a public disk.');
        }

        if ($result['failed'] === 0) {
            return self::SUCCESS;
        }

        $this->error((string) $result['error']);
        Log::warning('The text of some old snaps cannot be deleted.', ['failed' => $result['failed'], 'error' => $result['error']]);

        return self::FAILURE;
    }
}
