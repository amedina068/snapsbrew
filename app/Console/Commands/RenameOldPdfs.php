<?php

namespace App\Console\Commands;

use App\Support\OldPublicFiles;
use Illuminate\Console\Command;

/** Gives the PDF files of old versions a random name. See OldPublicFiles. */
class RenameOldPdfs extends Command
{
    protected $signature = 'snaps:rename-old-pdfs
        {--force : Rename the files. Without this option the command is a dry run.}';

    protected $description = 'Give the old PDF files a random name. The links that people have to these files stop working.';

    public function handle(OldPublicFiles $files): int
    {
        $this->info('Found '.OldPublicFiles::pdfs()->count().' old PDF file(s).');

        if (! $this->option('force')) {
            $this->warn('Dry run. The links that people have to these files stop working after the rename. The app and the API give the new links. To rename the files, run again with --force.');

            return self::SUCCESS;
        }

        $result = $files->renamePdfs();
        $this->info("Renamed {$result['renamed']} PDF file(s). {$result['failed']} failed.");

        if ($result['renamed'] > 0) {
            $this->warn('If you use a CDN, purge its cache now. Until then, the old addresses can stay open.');
        }

        if ($result['failed'] > 0) {
            $this->error((string) $result['error']);

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
