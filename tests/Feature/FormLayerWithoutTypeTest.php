<?php

namespace Tests\Feature;

use App\Contracts\SnapRenderer;
use App\Models\Company;
use App\Models\Form;
use App\Models\Snap;
use App\Models\Template;
use App\Models\TemplateCollection;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Tests\Support\FakeRenderer;
use Tests\TestCase;

/**
 * The API accepts a layer with no `type`, and the renderer draws it from its
 * properties. Each form page must open for such a template, and the form must
 * be able to change the layer.
 */
class FormLayerWithoutTypeTest extends TestCase
{
    use RefreshDatabase;

    private const KEYS = ['headline', 'photo', 'box', 'plain', 'no_properties', 'text_no_content'];

    private User $user;

    private Template $template;

    private FakeRenderer $renderer;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        $this->renderer = $this->app->instance(SnapRenderer::class, new FakeRenderer);

        $this->user = User::factory()->create(['company_id' => Company::factory()->create()->id]);
        // The factory writes the row directly, as a template that an older
        // version saved.
        $this->template = Template::factory()->create([
            'user_id' => $this->user->id,
            'company_id' => $this->user->company_id,
            'layers' => json_encode([
                ['key' => 'headline', 'properties' => [['name' => 'backgroundColor', 'value' => '#ffffff'], ['name' => 'textContent', 'value' => 'Example']]],
                ['key' => 'photo', 'properties' => [['name' => 'backgroundImage', 'value' => 'https://example.com/a.png']]],
                ['key' => 'box', 'properties' => [['name' => 'backgroundColor', 'value' => '#ff0000']]],
                ['key' => 'plain', 'properties' => [['name' => 'width', 'value' => 10]]],
                ['key' => 'no_properties'],
                ['key' => 'text_no_content', 'type' => 'text', 'properties' => []],
            ]),
        ]);
    }

    public function test_each_page_of_a_template_form_opens(): void
    {
        $form = $this->templateForm();
        $base = "/templates/{$this->template->uuid}/forms";

        foreach (["{$base}/new", "{$base}/{$form->uuid}", "{$base}/{$form->uuid}/edit"] as $url) {
            $this->actingAs($this->user)->get($url)->assertOk()->assertSee('headline');
        }
    }

    public function test_the_public_form_has_a_field_for_each_layer_that_it_can_change(): void
    {
        $layers = $this->get($this->pageUrl($this->templateForm()))->assertOk()->viewData('layers');

        $this->assertSame(
            ['headline' => 'text', 'photo' => 'image', 'box' => 'empty', 'plain' => null, 'no_properties' => null, 'text_no_content' => 'text'],
            collect($layers)->pluck('type', 'key')->all(),
        );
        $this->assertSame(
            ['Example', 'https://example.com/a.png', '#ff0000', null, null, null],
            collect($layers)->pluck('default_value')->all(),
        );
    }

    public function test_a_submit_changes_the_layers_with_no_type(): void
    {
        $this->post($this->submitUrl($this->templateForm()), ['layers' => [
            'headline' => 'My text',
            'photo' => UploadedFile::fake()->image('a.png', 10, 10),
            'box' => '#00ff00',
            'plain' => 'ignored',
        ]], ['Accept' => 'application/json'])->assertCreated();

        $snap = Snap::query()->sole();
        $variants = collect(json_decode($snap->variants, true))->keyBy('layer');

        $this->assertEqualsCanonicalizing(['headline', 'photo', 'box'], $variants->keys()->all());
        $this->assertSame('My text', $variants['headline']['text']);
        $this->assertArrayHasKey('image_url', $variants['photo']);
        $this->assertSame('#00ff00', $variants['box']['background_color']);
        $this->assertStringContainsString('My text', $this->renderer->lastDocument());
        $this->assertStringContainsString('#00ff00', $this->renderer->lastDocument());
    }

    public function test_a_collection_form_opens_and_takes_a_submit(): void
    {
        $collection = TemplateCollection::factory()->create(['user_id' => $this->user->id, 'company_id' => $this->user->company_id]);
        $collection->templates()->attach($this->template->id);
        $form = Form::factory()->forCollection($collection)->create([
            'user_id' => $this->user->id,
            'company_id' => $this->user->company_id,
            'available_layers' => json_encode(['layers' => [['template_uuid' => $this->template->uuid, 'layer_keys' => self::KEYS]]]),
        ]);

        $this->actingAs($this->user)->get("/collections/{$collection->uuid}/forms/{$form->uuid}")->assertOk();
        $this->get($this->pageUrl($form))->assertOk();
        $this->postJson($this->submitUrl($form), ['layers' => [$this->template->uuid.'__headline' => 'My text']])->assertCreated();

        $this->assertStringContainsString('My text', $this->renderer->lastDocument());
    }

    private function templateForm(): Form
    {
        return Form::factory()->forTemplate($this->template)->create([
            'user_id' => $this->user->id,
            'company_id' => $this->user->company_id,
            'available_layers' => json_encode(['layers' => self::KEYS]),
        ]);
    }

    private function pageUrl(Form $form): string
    {
        return URL::signedRoute('signedEmbeddedForm', ['formUuid' => $form->uuid]);
    }

    private function submitUrl(Form $form): string
    {
        return URL::signedRoute('submitSignedEmbeddedForm', ['formUuid' => $form->uuid]);
    }
}
