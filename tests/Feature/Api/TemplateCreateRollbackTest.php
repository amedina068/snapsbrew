<?php

namespace Tests\Feature\Api;

use App\Builders\LayerBuilder;
use App\Builders\SnapBuilder;
use App\Contracts\SnapRenderer;
use App\Mcp\Servers\SnapsbrewServer;
use App\Mcp\Tools\CreateTemplateTool;
use App\Models\Company;
use App\Models\Snap;
use App\Models\Template;
use App\Models\User;
use App\Rules\ValidLayers;
use App\Support\LayerSchema;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Tests\Support\FakeRenderer;
use Tests\Support\ThrowingRenderer;
use Tests\TestCase;

/**
 * A create that fails saves nothing.
 *
 * The API docs tell a client to send the request again after a 500, so a row
 * that stayed behind became one more broken template for each retry.
 */
class TemplateCreateRollbackTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    /** A new account starts with the starter templates. */
    private int $templates;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        $this->app->bind(SnapRenderer::class, FakeRenderer::class);
        $this->user = User::factory()->create(['company_id' => Company::factory()->create()->id]);
        $this->templates = Template::query()->count();
        $this->withToken($this->user->createToken('test', ['api_requests'])->plainTextToken);
    }

    public function test_a_failed_render_saves_no_template(): void
    {
        $this->app->bind(SnapRenderer::class, ThrowingRenderer::class);

        $this->postJson('/api/v1/templates', $this->body([]))->assertStatus(500);

        $this->assertNothingWasSaved();
    }

    public function test_a_failed_render_of_the_mcp_tool_saves_no_template(): void
    {
        $this->app->bind(SnapRenderer::class, ThrowingRenderer::class);

        try {
            SnapsbrewServer::actingAs($this->user)->tool(CreateTemplateTool::class, $this->body([]));
        } catch (\Throwable) {
            // The rows are the subject of this test, not the form of the error.
        }

        $this->assertNothingWasSaved();
    }

    /** The preview is not an image, so the media library refuses it after the insert. */
    public function test_a_preview_that_cannot_be_stored_saves_no_template(): void
    {
        $this->app->bind(SnapRenderer::class, fn () => new class extends FakeRenderer
        {
            public function screenshotBase64(string $html, int $width, int $height, string $format = 'png', bool $transparent = false): string
            {
                return '*** not base64 ***';
            }
        });

        $this->postJson('/api/v1/templates', $this->body([]))->assertStatus(500);

        $this->assertNothingWasSaved();
    }

    /**
     * Each property that the renderer reads, with values of a wrong type. The
     * rule refuses the value, or the renderer can build it.
     */
    public function test_the_renderer_can_build_each_value_that_the_rule_accepts(): void
    {
        $values = [['x'], [['x']], ['steps' => 'x'], ['steps' => ['x']], ['x' => 1], ['design' => ['x'], 'color' => ['x']],
            ['x' => ['x'], 'y' => 1, 'blur' => 1, 'spread' => 1, 'color' => '#000'], 'x', '', 5, true, null];
        $names = array_unique([...LayerSchema::propertyNames(), ...array_keys(LayerBuilder::STYLE_PROPERTIES), 'inlineSvg', 'imageFit', 'imagePositionX', 'imageFocalX', 'imageMask']);
        $failed = [];

        foreach ($names as $name) {
            foreach (['text', 'image', 'qr_code', 'barcode', 'shape'] as $type) {
                foreach ($values as $value) {
                    // The background image makes the renderer read the image properties.
                    $layers = $this->body([['name' => $name, 'value' => $value], ['name' => 'backgroundImage', 'value' => '/a.png']], $type)['layers'];

                    try {
                        $refused = false;
                        (new ValidLayers)->validate('layers', $layers, function () use (&$refused) {
                            $refused = true;
                        });

                        if (! $refused) {
                            $builder = (new SnapBuilder)->setLayers(json_encode($layers))->setGroups(null)->setWidth(100)->setHeight(100);
                            $builder->buildContent();
                            $builder->buildHead();
                        }
                    } catch (\Throwable $exception) {
                        $failed[] = "{$name} ".json_encode($value).": {$exception->getMessage()}";
                    }
                }
            }
        }

        $this->assertSame([], array_values(array_unique($failed)));
    }

    public function test_a_wrong_value_gets_a_422_that_names_the_layer_and_the_property(): void
    {
        foreach (['textContent' => ['x'], 'fontFamily' => ['x'], 'fontSize' => ['x'], 'shadow' => 'x'] as $name => $value) {
            $response = $this->postJson('/api/v1/templates', $this->body([['name' => $name, 'value' => $value]]))
                ->assertStatus(422)
                ->assertJsonValidationErrors('layers');

            $this->assertStringContainsString("Layer `title` property `{$name}`", $response->json('message'));
        }

        $this->assertNothingWasSaved();
    }

    public function test_a_create_stores_the_template_and_its_preview(): void
    {
        $uuid = $this->postJson('/api/v1/templates', $this->body([
            ['name' => 'textContent', 'value' => 'Hello'],
            ['name' => 'shadow', 'value' => ['x' => 0, 'y' => 4, 'blur' => 8, 'spread' => 0, 'color' => '#000000']],
        ]))->assertOk()->json('data.uuid');

        $template = Template::query()->uuid($uuid)->firstOrFail();

        $this->assertCount(1, $template->getMedia('preview'));
        $this->assertSame(0, Snap::query()->count());
    }

    private function assertNothingWasSaved(): void
    {
        $this->assertSame($this->templates, Template::query()->count());
        $this->assertSame(0, Snap::query()->count());
        $this->assertSame(0, Media::query()->where('collection_name', 'preview')->count());
    }

    /** @param  list<array{name: string, value: mixed}>  $properties */
    private function body(array $properties, string $type = 'text'): array
    {
        return ['title' => 'Card', 'width' => 100, 'height' => 100, 'layers' => [
            ['key' => 'title', 'type' => $type, 'properties' => $properties],
        ]];
    }
}
