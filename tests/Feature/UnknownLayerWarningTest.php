<?php

namespace Tests\Feature;

use App\Contracts\SnapRenderer;
use App\Mcp\Servers\SnapsbrewServer;
use App\Mcp\Tools\CreateSnapTool;
use App\Mcp\Tools\GetSnapsBatchTool;
use App\Models\Company;
use App\Models\Template;
use App\Models\User;
use App\Services\TemplateVersioning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FakeRenderer;
use Tests\TestCase;

/**
 * A wrong layer name keeps the 201, because an integration can depend on it.
 * The answer names each wrong name, so a program can stop before it publishes
 * an image with the example text.
 */
class UnknownLayerWarningTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Template $template;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        $this->app->bind(SnapRenderer::class, FakeRenderer::class);
        $this->user = User::factory()->create(['company_id' => Company::factory()->create()->id]);
        $this->template = Template::factory()->create([
            'user_id' => $this->user->id,
            'company_id' => $this->user->company_id,
            'width' => '100',
            'height' => '100',
            'layers' => $this->layers('headline', 'logo'),
        ]);
        $this->withToken($this->user->createToken('test', ['api_requests'])->plainTextToken);
    }

    public function test_a_snap_names_each_unknown_layer_one_time_and_keeps_the_201(): void
    {
        $warnings = $this->createSnap(['headlin', 'headline', 'lgo', 'headlin'])->assertStatus(201)->json('warnings');

        $this->assertSame(['layer_not_found', 'layer_not_found'], array_column($warnings, 'code'));
        $this->assertSame(['headlin', 'lgo'], array_column($warnings, 'layer'));
        $this->assertStringContainsString('"headlin"', $warnings[0]['message']);
    }

    public function test_a_snap_with_correct_names_has_no_warning(): void
    {
        $this->createSnap(['headline', 'logo'])->assertStatus(201)->assertJsonPath('warnings', []);
        $this->postJson('/api/v1/snaps', ['template_id' => $this->template->uuid])->assertStatus(201)->assertJsonPath('warnings', []);
    }

    public function test_an_async_snap_has_the_warning_in_the_first_answer(): void
    {
        Queue::fake();

        $this->createSnap(['headlin'], ['async' => true, 'webhook_url' => 'https://93.184.216.34/hook'])
            ->assertStatus(202)
            ->assertJsonPath('warnings.0.layer', 'headlin');
    }

    /** The render reads the published version, so the warning must read it too. */
    public function test_a_layer_that_only_the_draft_has_gets_the_warning(): void
    {
        app(TemplateVersioning::class)->publish($this->template);
        $this->template->forceFill(['layers' => $this->layers('headline', 'new_layer')])->save();

        $this->createSnap(['new_layer', 'logo'])
            ->assertStatus(201)
            ->assertJsonCount(1, 'warnings')
            ->assertJsonPath('warnings.0.layer', 'new_layer');
    }

    public function test_each_item_of_a_batch_has_its_warnings(): void
    {
        $uuid = $this->postJson('/api/v1/snaps/batches', ['template_id' => $this->template->uuid, 'items' => [
            ['identifier' => 'good', 'variants' => [['layer' => 'headline', 'text' => 'A']]],
            ['identifier' => 'bad', 'variants' => [['layer' => 'headlin', 'text' => 'B']]],
        ]])->assertStatus(202)->json('uuid');

        $this->getJson("/api/v1/snaps/batches/{$uuid}")
            ->assertOk()
            ->assertJsonPath('items.0.warnings', [])
            ->assertJsonPath('items.1.warnings.0.layer', 'headlin');

        SnapsbrewServer::actingAs($this->user)
            ->tool(GetSnapsBatchTool::class, ['batch_id' => $uuid])
            ->assertOk()
            ->assertSee('layer_not_found');
    }

    public function test_the_mcp_tool_names_the_unknown_layer(): void
    {
        SnapsbrewServer::actingAs($this->user)
            ->tool(CreateSnapTool::class, ['template_id' => $this->template->uuid, 'variants' => [['layer' => 'headlin', 'text' => 'A']]])
            ->assertOk()
            ->assertSee(['layer_not_found', 'headlin', 'ignored_layers matched no layer']);
    }

    /** @param  list<string>  $names */
    private function createSnap(array $names, array $fields = [])
    {
        return $this->postJson('/api/v1/snaps', [
            'template_id' => $this->template->uuid,
            'variants' => array_map(fn ($name) => ['layer' => $name, 'text' => 'Hello'], $names),
        ] + $fields);
    }

    private function layers(string ...$keys): string
    {
        return json_encode(array_map(fn ($key) => ['key' => $key, 'type' => 'text', 'properties' => [['name' => 'textContent', 'value' => 'Example']]], $keys));
    }
}
