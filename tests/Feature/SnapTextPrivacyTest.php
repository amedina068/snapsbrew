<?php

namespace Tests\Feature;

use App\Contracts\SnapRenderer;
use App\Jobs\ProcessSnap;
use App\Models\Snap;
use App\Support\Instance\InstanceDoctor;
use App\Support\OldPublicFiles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;
use Mockery;
use RuntimeException;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Tests\Support\FakeRenderer;
use Tests\Support\ThrowingRenderer;
use Tests\TestCase;

/** The text of a snap never stays on a public disk. Its image does. */
class SnapTextPrivacyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Storage::fake('local');
        Storage::fake('r2');
    }

    /** A snap as version 0.1.0 stored it: the text is next to the image. */
    private function oldSnap(string $disk = 'public'): Snap
    {
        $snap = Snap::factory()->create();
        $snap->addMediaFromBase64(FakeRenderer::FAKE_PNG)->usingFileName('image.png')->toMediaCollection('image', $disk);
        $snap->addContent('<p>private words</p>');
        $snap->addHead('<style></style>');

        foreach ($snap->media()->whereIn('collection_name', Snap::TEXT_COLLECTIONS)->get() as $media) {
            $path = $media->getPathRelativeToRoot();
            Storage::disk($disk)->put($path, Storage::disk('local')->get($path));
            Storage::disk('local')->delete($path);
            DB::table('media')->where('id', $media->id)->update(['disk' => $disk, 'conversions_disk' => $disk]);
        }

        DB::table('media')->update(['created_at' => now()->subHour()]);

        return $snap->fresh();
    }

    /** @return array<string, mixed> */
    private function doctorCheck(string $id = 'public_snap_text'): array
    {
        return collect(app(InstanceDoctor::class)->run())->firstWhere('id', $id);
    }

    /** @return list<string> */
    private function textFiles(string $disk): array
    {
        return array_values(array_filter(Storage::disk($disk)->allFiles(), fn (string $path) => str_ends_with($path, '.txt')));
    }

    public function test_the_text_of_a_new_snap_is_on_the_private_disk_for_each_media_disk(): void
    {
        foreach (['public', 'r2'] as $disk) {
            config(['media-library.disk_name' => $disk]);
            $snap = Snap::factory()->create();
            $snap->addContent('<p>private words</p>');
            $snap->addHead('<style></style>');

            $this->assertSame([], $this->textFiles($disk));
            $this->assertStringContainsString('private words', $snap->fresh()->renderDocument());
        }
    }

    public function test_the_render_deletes_the_text_also_when_it_fails(): void
    {
        $this->app->instance(SnapRenderer::class, new FakeRenderer);
        [$image, $pdf, $broken] = Snap::factory()->count(3)->create()->each(fn (Snap $snap) => $snap->addContent('<p>private words</p>'));

        $image->getImage();
        $pdf->getPdf();
        $this->app->instance(SnapRenderer::class, new ThrowingRenderer);
        rescue(fn () => $broken->getImage(), report: false);

        $this->assertSame([], [...$this->textFiles('public'), ...$this->textFiles('local')]);
        $this->assertSame(0, OldPublicFiles::text()->count());
        $this->assertSame(2, Media::query()->where('collection_name', 'image')->count());
    }

    public function test_a_text_that_cannot_be_deleted_does_not_lose_the_image_or_the_render_error(): void
    {
        Exceptions::fake();
        $this->app->instance(SnapRenderer::class, new FakeRenderer);
        [$good, $broken] = Snap::factory()->count(2)->create()->each(fn (Snap $snap) => $snap->addContent('<p>private words</p>'));
        Media::deleting(function (Media $media) {
            if (in_array($media->collection_name, Snap::TEXT_COLLECTIONS, true)) {
                throw new RuntimeException('database is locked');
            }
        });

        $this->assertNotSame('', $good->getImage());
        Exceptions::assertReported(fn (RuntimeException $error) => $error->getMessage() === 'database is locked');

        $this->app->instance(SnapRenderer::class, new ThrowingRenderer);

        $this->expectExceptionObject(new RuntimeException('render failed'));
        $broken->getImage();
    }

    public function test_the_command_deletes_the_old_text_and_keeps_the_image(): void
    {
        foreach (['public', 'r2'] as $disk) {
            $image = $this->oldSnap($disk)->getFirstMedia('image')->getPathRelativeToRoot();
            $this->assertCount(2, $this->textFiles($disk));

            $this->artisan('snaps:delete-public-text')->expectsOutputToContain('Deleted 2 text file(s). 0 failed')->expectsOutputToContain('0 text file(s) stay')->assertSuccessful();

            $this->assertSame([], $this->textFiles($disk));
            Storage::disk($disk)->assertExists($image);
        }

        $this->artisan('snaps:delete-public-text')->expectsOutputToContain('Deleted 0 text file(s)')->assertSuccessful();
        $this->assertSame(['image', 'image'], Media::query()->pluck('collection_name')->all());
    }

    public function test_a_limited_run_continues_where_the_last_run_stopped(): void
    {
        $this->oldSnap();
        $this->oldSnap();
        $files = new OldPublicFiles;

        $this->assertSame([3, 1, 0], [$files->deleteText(3)['deleted'], $files->deleteText(3)['deleted'], $files->deleteText(3)['deleted']]);
        $this->assertSame(0, OldPublicFiles::publicText()->count());

        // A worker of the old version can write one more file after the last run.
        $this->oldSnap();
        $this->assertSame(2, $files->deleteText(3)['deleted']);
    }

    /** A restored database has old rows with ids below the stored position. */
    public function test_the_scheduled_run_reads_the_full_table_each_day(): void
    {
        $this->oldSnap();
        $files = new OldPublicFiles;
        Cache::forever('old-public-files:state', ['position' => 100000, 'full_pass_at' => now()->addDay()->getTimestamp()]);

        $this->assertSame(0, $files->deleteText(10)['deleted']);
        $this->travel(25)->hours();
        $this->assertSame(2, $files->deleteText(10)['deleted']);
    }

    public function test_a_new_file_waits_because_a_render_can_read_it(): void
    {
        $this->oldSnap();
        DB::table('media')->update(['created_at' => now()]);

        $this->assertSame(0, (new OldPublicFiles)->deleteText()['deleted']);
        $this->assertSame(2, (new OldPublicFiles)->deleteText(olderThan: 0)['deleted']);
    }

    public function test_one_file_that_cannot_be_deleted_does_not_stop_the_others_and_is_tried_again(): void
    {
        $this->oldSnap('r2');
        [$first] = $this->textFiles('r2');
        $real = Storage::disk('r2');
        $locked = Mockery::mock($real)->makePartial();
        $locked->shouldReceive('delete')->with($first)->andReturn(false);
        $locked->shouldReceive('delete')->andReturnUsing(fn (string $path) => $real->delete($path));
        Storage::set('r2', $locked);

        $this->artisan('snaps:delete-public-text', ['--limit' => 10])->expectsOutputToContain('2 failed')->assertFailed();
        $this->assertSame([$first], $this->textFiles('r2'));
        $this->assertSame(2, OldPublicFiles::publicText()->count());

        Storage::set('r2', $real);
        $files = new OldPublicFiles;
        $this->assertSame(0, $files->deleteText(10)['deleted']);
        $this->travel(61)->minutes();
        $this->assertSame(2, $files->deleteText(10)['deleted']);
        $this->assertSame([], $this->textFiles('r2'));
    }

    public function test_it_finds_and_deletes_text_files_that_have_no_row(): void
    {
        $image = $this->oldSnap()->getFirstMedia('image')->getPathRelativeToRoot();
        Storage::disk('public')->put('990/text.txt', 'left over');
        Storage::disk('public')->put('991/notes.txt', 'not ours');

        $this->artisan('snaps:delete-public-text', ['--orphans' => true])->expectsOutputToContain('Found 1 text file(s)')->assertSuccessful();
        Storage::disk('public')->assertExists('990/text.txt');

        $this->artisan('snaps:delete-public-text', ['--orphans' => true, '--force' => true])->expectsOutputToContain('Deleted 1')->assertSuccessful();
        Storage::disk('public')->assertMissing('990/text.txt');
        Storage::disk('public')->assertExists(['991/notes.txt', $image]);
        $this->assertCount(3, $this->textFiles('public'));
    }

    /** The command can run while a snap of the old version waits in the queue. */
    public function test_a_snap_renders_after_its_old_text_is_deleted(): void
    {
        $this->app->instance(SnapRenderer::class, new FakeRenderer);
        $snap = $this->oldSnap();
        $snap->update(['status' => Snap::STATUS_PENDING]);
        $this->artisan('snaps:delete-public-text');

        ProcessSnap::dispatchSync($snap);

        $this->assertSame(Snap::STATUS_COMPLETED, $snap->fresh()->status);
        $this->assertSame([], $this->textFiles('public'));
    }

    public function test_the_name_of_a_new_pdf_is_random(): void
    {
        $this->app->instance(SnapRenderer::class, new FakeRenderer);
        Snap::factory()->create(['type' => 'pdf'])->getPdf();

        $this->assertMatchesRegularExpression('/^certificate-[0-9a-f-]{36}\.pdf$/', Media::query()->where('collection_name', 'image')->sole()->file_name);
        $this->assertSame(0, OldPublicFiles::pdfs()->count());
    }

    public function test_the_old_pdf_files_get_a_random_name_only_with_force(): void
    {
        foreach (['public', 'r2'] as $disk) {
            $snap = Snap::factory()->create();
            $old = $snap->addMediaFromString('%PDF-1.4 words')->usingFileName('certificate-261231023611.pdf')->toMediaCollection('image', $disk)->getPathRelativeToRoot();

            $this->artisan('snaps:rename-old-pdfs')->expectsOutputToContain('Found 1 old PDF')->assertSuccessful();
            Storage::disk($disk)->assertExists($old);
            $this->assertSame('warn', $this->doctorCheck('old_pdf_names')['status']);

            $this->artisan('snaps:rename-old-pdfs', ['--force' => true])->expectsOutputToContain('Renamed 1')->expectsOutputToContain('purge its cache')->assertSuccessful();
            Storage::disk($disk)->assertMissing($old);
            $new = $snap->fresh()->getFirstMedia('image')->getPathRelativeToRoot();
            $this->assertSame('%PDF-1.4 words', Storage::disk($disk)->get($new));
            $this->assertMatchesRegularExpression('#/certificate-[0-9a-f]{32}\.pdf$#', $new);
            $this->assertStringEndsWith($new, $snap->fresh()->pdfUrl);
            $this->assertSame('ok', $this->doctorCheck('old_pdf_names')['status']);
        }
    }

    public function test_a_stopped_rename_completes_in_the_next_run(): void
    {
        $snap = Snap::factory()->create();
        $media = $snap->addMediaFromString('%PDF-1.4')->usingFileName('certificate-261231023611.pdf')->toMediaCollection('image');
        (new OldPublicFiles)->renamePdfs();
        // The run stopped before the row changed.
        DB::table('media')->where('id', $media->id)->update(['file_name' => 'certificate-261231023611.pdf']);

        $this->assertSame(['renamed' => 1, 'failed' => 0, 'error' => null], (new OldPublicFiles)->renamePdfs());
        Storage::disk('public')->assertExists($snap->fresh()->getFirstMedia('image')->getPathRelativeToRoot());
    }

    public function test_the_doctor_warns_while_old_text_is_public(): void
    {
        $this->oldSnap();

        $this->assertSame(['warn', 2], [$this->doctorCheck()['status'], $this->doctorCheck()['count']]);
        $this->artisan('snaps:delete-public-text');
        $this->assertSame('ok', $this->doctorCheck()['status']);
    }
}
