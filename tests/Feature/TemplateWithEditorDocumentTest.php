<?php

namespace Tests\Feature;

use App\Contracts\SnapRenderer;
use App\Models\Company;
use App\Models\Template;
use App\Models\User;
use App\Services\TemplateDocumentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FakeRenderer;
use Tests\TestCase;

/**
 * The browser editor cannot save a template that has a v2 editor document.
 */
class TemplateWithEditorDocumentTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'migrations/2026_12_31_000100_let_the_editor_save_the_starter_templates.php';

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(config('media-library.disk_name'), ['url' => 'http://127.0.0.1:9/storage']);
        // A save renders the preview image. No test starts Chrome.
        $this->app->instance(SnapRenderer::class, new FakeRenderer);

        $this->user = User::factory()->create(['company_id' => Company::factory()->create()->id]);
    }

    public function test_the_editor_page_says_it_first_and_offers_a_copy_that_the_editor_saves()
    {
        // A colleague made the template.
        $colleague = User::factory()->create(['company_id' => $this->user->company_id]);
        $template = $this->templateWithDocument('Promo', 'layer-1', user: $colleague);
        $template->addMedia(UploadedFile::fake()->image('preview.png', 4, 4))->toMediaCollection('preview');

        $this->actingAs($this->user)->get("/templates/{$template->uuid}/editor")
            ->assertOk()
            ->assertSee('Make a copy to edit this template here')
            ->assertDontSee('<sc-editor ', false);

        $response = $this->post('/templates', ['template_id' => $template->id, 'editor' => 1]);

        $copy = Template::query()->where('user_id', $this->user->id)->sole();
        $response->assertRedirect("/templates/{$copy->uuid}/editor");
        $this->assertSame($template->fresh()->layers, $copy->layers);
        // The server cannot open the public URL of the preview, because the
        // address in APP_URL does not answer.
        $this->assertNotSame('', stream_get_contents($copy->getFirstMedia('preview')->stream()));
        $this->assertTrue($template->fresh()->hasMedia('preview'));
        $this->get("/templates/{$copy->uuid}/editor")->assertOk()->assertSee('<sc-editor ', false);
        $this->patchJson("/api/v1/templates/{$copy->id}", ['title' => 'My copy'])->assertOk();
        $this->assertSame(1, $template->fresh()->editor_revision);
    }

    public function test_a_person_cannot_copy_a_template_of_another_company()
    {
        $other = User::factory()->create(['company_id' => Company::factory()->create()->id]);
        $template = $this->templateWithDocument('Secret', 'layer-1', user: $other);

        $this->actingAs($this->user)->post('/templates', ['template_id' => $template->id])->assertSessionHasErrors('template_id');

        $this->assertSame(1, Template::query()->whereNotNull('user_id')->count());
    }

    public function test_the_migration_changes_only_the_starter_templates_that_nobody_changed()
    {
        $untouched = $this->templateWithDocument('Starter: Quote card', 'starter-quote-card-background', published: true);
        $changed = $this->templateWithDocument('Starter: Certificate', 'starter-certificate-background', writes: 2);
        $own = $this->templateWithDocument('Starter: my own', 'layer-1');
        $layers = $untouched->fresh()->layers;

        (require database_path(self::MIGRATION))->up();

        $untouched = $untouched->fresh();
        $this->assertNull($untouched->editor_document);
        $this->assertNull($untouched->editor_schema_version);
        $this->assertSame($layers, $untouched->layers);
        $this->assertFalse($untouched->hasUnpublishedEdits());
        $this->assertSame(2, $changed->fresh()->editor_revision);
        $this->assertNotNull($changed->fresh()->editor_document);
        $this->assertNotNull($own->fresh()->editor_document);
    }

    private function templateWithDocument(string $title, string $layerId, ?User $user = null, int $writes = 1, bool $published = false): Template
    {
        $user ??= $this->user;
        $template = Template::factory()->create(['title' => $title, 'user_id' => $user->id, 'company_id' => $user->company_id]);
        $layer = ['id' => $layerId, 'key' => 'background', 'type' => 'empty', 'title' => 'Background', 'locked' => false, 'visible' => true, 'properties' => [['name' => 'width', 'value' => 10]]];

        for ($revision = 0; $revision < $writes; $revision++) {
            app(TemplateDocumentService::class)->replace($template, $revision, ['schema_version' => 2, 'layers' => [$layer], 'groups' => []]);
        }

        if ($published) {
            $template = $template->fresh();
            $version = $template->versions()->create($template->only(['layers', 'groups', 'width', 'height', 'editor_document', 'editor_schema_version', 'editor_revision']) + ['version_number' => 1, 'published' => true]);
            $template->forceFill(['published_version_id' => $version->id])->save();
        }

        return $template;
    }
}
