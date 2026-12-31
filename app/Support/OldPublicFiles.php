<?php

namespace App\Support;

use App\Models\Snap;
use Aws\Exception\AwsException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\LazyCollection;
use League\Flysystem\StorageAttributes;
use RuntimeException;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Throwable;

/**
 * Corrects the files that version 0.1.0 left on the public media disk.
 *
 * - The HTML of each snap. No render reads an old file, because each render
 *   writes its own text first. So this class deletes these files.
 * - The PDF files with a name that is a time. This class gives them a new
 *   name, only when a person asks for it, because the old links then stop.
 *
 * It never touches an image. The row changes after the file, so a run that
 * stops leaves the row, and the next run completes the work.
 */
class OldPublicFiles
{
    private const STATE_KEY = 'old-public-files:state';

    private const CHUNK = 200;

    /** Seconds before the scheduled run tries the failed files again. */
    private const RETRY_AFTER = 3600;

    /**
     * Seconds before the scheduled run reads the full table again. A database
     * that a person restored has old rows below the stored position.
     */
    private const FULL_PASS_AFTER = 86400;

    /** @return Builder<Media> */
    public static function text(): Builder
    {
        return Media::query()->whereIn('collection_name', Snap::TEXT_COLLECTIONS);
    }

    /** @return Builder<Media> */
    public static function publicText(): Builder
    {
        return self::text()->where('disk', '!=', Snap::TEXT_DISK);
    }

    /** @return Builder<Media> */
    public static function pdfs(): Builder
    {
        return Media::query()
            ->where('collection_name', 'image')
            ->where('file_name', 'like', 'certificate-'.str_repeat('_', 12).'.pdf');
    }

    /**
     * Deletes the text files in the order of their ids. It also takes a file
     * on the private disk that a stopped render left.
     *
     * With a limit, the run starts where the last run with a limit stopped.
     * The media table has no index for this query, so the position keeps the
     * scheduled run fast after the last old file.
     *
     * @param  int  $limit  0 reads every file
     * @param  int  $olderThan  Minutes. A render that runs now needs its file.
     * @return array{deleted: int, failed: int, error: string|null}
     */
    public function deleteText(int $limit = 0, int $olderThan = 10): array
    {
        $result = ['deleted' => 0, 'failed' => 0, 'error' => null];
        $state = $limit > 0 ? $this->state() : ['position' => 0, 'full_pass_at' => now()->getTimestamp() + self::FULL_PASS_AFTER];
        $position = $state['position'];
        $end = (int) Media::query()
            ->where('created_at', '<=', now()->subMinutes($olderThan))
            ->orderByDesc('id')
            ->value('id');
        $left = $limit > 0 ? $limit : PHP_INT_MAX;

        while ($left > 0 && $position < $end) {
            $rows = self::text()
                ->where('id', '>', $position)
                ->where('id', '<=', $end)
                ->orderBy('id')
                ->limit(min(self::CHUNK, $left))
                ->get();

            if ($rows->isEmpty()) {
                $position = $end;
                break;
            }

            foreach ($rows->groupBy('disk') as $disk => $group) {
                try {
                    $this->remove((string) $disk, $group->map(fn (Media $media) => $media->getPathRelativeToRoot())->values()->all());
                    Media::query()->whereIn('id', $group->pluck('id'))->delete();
                    $result['deleted'] += $group->count();
                } catch (Throwable $exception) {
                    $result['failed'] += $group->count();
                    $result['error'] ??= $exception->getMessage();
                }
            }

            $position = (int) $rows->last()->id;
            $left -= $rows->count();
        }

        $fullPassAt = $state['full_pass_at'];

        if ($result['failed'] > 0) {
            $fullPassAt = min($fullPassAt, now()->getTimestamp() + self::RETRY_AFTER);
        }

        Cache::forever(self::STATE_KEY, ['position' => $position, 'full_pass_at' => $fullPassAt]);

        return $result;
    }

    /**
     * Counts, and with `$delete` deletes, the text files on the media disk
     * that no media row names. A row that was deleted with SQL leaves one.
     *
     * @return array{found: int, deleted: int}
     */
    public function orphans(bool $delete): array
    {
        $name = (string) config('media-library.disk_name');
        $result = ['found' => 0, 'deleted' => 0];

        // Only the exact path that the media library gives to a text file.
        $paths = Storage::disk($name)->getDriver()->listContents('', true)
            ->filter(fn (StorageAttributes $item): bool => $item->isFile() && preg_match('#^\d+/text\.txt$#', $item->path()) === 1)
            ->map(fn (StorageAttributes $item): string => $item->path());

        foreach (LazyCollection::make(fn () => yield from $paths)->chunk(500) as $chunk) {
            $known = Media::query()
                ->whereIn('id', $chunk->map(fn (string $path): int => (int) $path))
                ->pluck('id')
                ->flip();

            $orphans = $chunk->reject(fn (string $path): bool => $known->has((int) $path))->values()->all();
            $result['found'] += count($orphans);

            if ($delete && $orphans !== []) {
                $this->remove($name, $orphans);
                $result['deleted'] += count($orphans);
            }
        }

        return $result;
    }

    /** @return array{renamed: int, failed: int, error: string|null} */
    public function renamePdfs(): array
    {
        $result = ['renamed' => 0, 'failed' => 0, 'error' => null];

        self::pdfs()->chunkById(self::CHUNK, function ($rows) use (&$result) {
            foreach ($rows as $media) {
                try {
                    $this->renamePdf($media);
                    $result['renamed']++;
                } catch (Throwable $exception) {
                    $result['failed']++;
                    $result['error'] ??= $exception->getMessage();
                }
            }
        });

        return $result;
    }

    /**
     * The new name comes from the app key, so a run that stopped after the
     * copy finds the same name again. The disk copies the content itself,
     * because a "move" on S3 reads the permission of the object, and
     * Cloudflare R2 does not support that request.
     */
    private function renamePdf(Media $media): void
    {
        $disk = Storage::disk($media->disk);
        $old = $media->getPathRelativeToRoot();
        $name = 'certificate-'.substr(hash_hmac('sha256', "old-pdf:{$media->id}", (string) config('app.key')), 0, 32).'.pdf';
        $new = dirname($old).'/'.$name;

        if ($disk->exists($old)) {
            $content = $disk->get($old);

            if (! is_string($content) || ! $disk->put($new, $content, ['ContentType' => 'application/pdf'])) {
                throw new RuntimeException("The file {$old} of the disk {$media->disk} cannot be copied.");
            }

            $this->remove($media->disk, [$old]);
        } elseif (! $disk->exists($new)) {
            throw new RuntimeException("The file {$old} is not on the disk {$media->disk}.");
        }

        // A direct update, because the media library moves the file when the model changes.
        Media::query()->whereKey($media->id)->update(['file_name' => $name]);
    }

    /**
     * Deletes the files, and fails when one of them stays. The disks do not
     * throw, so without this check a missing permission looks like a success.
     *
     * @param  list<string>  $paths
     */
    private function remove(string $name, array $paths): void
    {
        $disk = Storage::disk($name);

        if ($disk instanceof AwsS3V3Adapter && $this->removeGroup($disk, $name, $paths)) {
            return;
        }

        $stay = [];

        foreach ($paths as $path) {
            $disk->delete($path);

            if ($disk->exists($path)) {
                $stay[] = $path;
            } elseif (! $disk instanceof AwsS3V3Adapter && $disk->allFiles(dirname($path)) === []) {
                // Object storage has no folders.
                $disk->deleteDirectory(dirname($path));
            }
        }

        if ($stay !== []) {
            throw new RuntimeException("The file {$stay[0]} cannot be deleted from the disk {$name}. Make sure that the app can delete files there.");
        }
    }

    /**
     * One request for the full group. The answer is false when the storage
     * does not support this request, and the caller then deletes one by one.
     *
     * @param  list<string>  $paths
     */
    private function removeGroup(AwsS3V3Adapter $disk, string $name, array $paths): bool
    {
        try {
            $answer = $disk->getClient()->deleteObjects([
                'Bucket' => config("filesystems.disks.{$name}.bucket"),
                'Delete' => ['Quiet' => true, 'Objects' => array_map(fn (string $path) => ['Key' => $disk->path($path)], $paths)],
            ]);
        } catch (AwsException) {
            return false;
        }

        return empty($answer['Errors']);
    }

    /** @return array{position: int, full_pass_at: int} */
    private function state(): array
    {
        $state = Cache::get(self::STATE_KEY);
        $now = now()->getTimestamp();

        if (! is_array($state) || ! isset($state['position'], $state['full_pass_at']) || $state['full_pass_at'] <= $now) {
            return ['position' => 0, 'full_pass_at' => $now + self::FULL_PASS_AFTER];
        }

        return ['position' => (int) $state['position'], 'full_pass_at' => (int) $state['full_pass_at']];
    }
}
