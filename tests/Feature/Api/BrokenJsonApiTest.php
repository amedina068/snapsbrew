<?php

namespace Tests\Feature\Api;

use App\Contracts\SnapRenderer;
use App\Models\Company;
use App\Models\Tag;
use App\Models\Template;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakeRenderer;
use Tests\TestCase;

/**
 * A body that is not a JSON object must change nothing.
 *
 * Laravel reads broken JSON as an empty body. `POST /v1/templates/{uuid}/tags`
 * replaces the tags, so an empty body removed all the tags with a 200.
 */
class BrokenJsonApiTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Template $template;

    protected function setUp(): void
    {
        parent::setUp();

        // Publish renders a preview. Do not start a browser here.
        Storage::fake('public');
        $this->app->bind(SnapRenderer::class, FakeRenderer::class);

        $this->user = User::factory()->create(['company_id' => Company::factory()->create()->id]);
        $this->template = Template::factory()->create(['user_id' => $this->user->id, 'company_id' => $this->user->company_id]);
        $this->template->tags()->sync(Tag::factory()->count(2)->create(['company_id' => $this->user->company_id]));
    }

    /** @return array<string, array{0: string}> */
    public static function bodiesThatAreNotAnObject(): array
    {
        return [
            'a cut body' => ['{"tag_ids": [1'],
            'a trailing comma' => ['{"tag_ids": [1],}'],
            'text' => ['tag_ids=1'],
            'null' => ['null'],
            'a number' => ['5'],
            'a string' => ['"tag_ids"'],
            'bytes that are not UTF-8' => ["{\"tag_ids\": [\"\xB1\"]}"],
        ];
    }

    #[DataProvider('bodiesThatAreNotAnObject')]
    public function test_a_broken_body_keeps_the_tags_and_answers_400(string $body): void
    {
        $this->send('POST', "/api/v1/templates/{$this->template->uuid}/tags", $body)
            ->assertStatus(400)
            ->assertJsonPath('code', 'invalid_json')
            ->assertJsonStructure(['message', 'code']);

        $this->assertCount(2, $this->template->fresh()->tags);
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function writeRoutes(): array
    {
        return [
            'create a tag' => ['POST', '/api/v1/tags'],
            'create a template' => ['POST', '/api/v1/templates'],
            'update a template' => ['PATCH', '/api/v1/templates/{uuid}'],
            'replace a document' => ['PUT', '/api/v1/templates/{uuid}/document'],
            'change a document' => ['PATCH', '/api/v1/templates/{uuid}/document'],
            'create a snap' => ['POST', '/api/v1/snaps'],
            'create a batch' => ['POST', '/api/v1/snaps/batches'],
            'create a screenshot' => ['POST', '/api/v1/screenshots'],
        ];
    }

    #[DataProvider('writeRoutes')]
    public function test_every_write_route_refuses_broken_json(string $method, string $path): void
    {
        $this->send($method, str_replace('{uuid}', $this->template->uuid, $path), '{"title": ')
            ->assertStatus(400)
            ->assertJsonPath('code', 'invalid_json');
    }

    public function test_a_body_with_no_tag_ids_keeps_the_tags(): void
    {
        foreach (['{}', '', '{"tags": [1]}', '{"tag_ids": null}'] as $body) {
            $this->send('POST', "/api/v1/templates/{$this->template->uuid}/tags", $body)
                ->assertStatus(422)
                ->assertJsonValidationErrors('tag_ids');
        }

        $this->assertCount(2, $this->template->fresh()->tags);
    }

    /** curl sends this content type when the caller forgets the header. */
    public function test_a_json_body_with_the_form_content_type_keeps_the_tags(): void
    {
        $body = '{"tag_ids":[1]}';

        $this->withToken($this->token())
            ->post("/api/v1/templates/{$this->template->uuid}/tags", [$body => ''])
            ->assertStatus(422);

        $this->assertCount(2, $this->template->fresh()->tags);
    }

    public function test_an_empty_list_removes_the_tags(): void
    {
        $this->send('POST', "/api/v1/templates/{$this->template->uuid}/tags", '{"tag_ids": []}')
            ->assertOk()
            ->assertJsonPath('tags', []);

        $this->assertCount(0, $this->template->fresh()->tags);
    }

    public function test_a_request_with_an_empty_body_still_works(): void
    {
        $this->send('POST', "/api/v1/templates/{$this->template->uuid}/publish", '')->assertOk();
        $this->send('GET', '/api/v1/tags', '')->assertOk();
    }

    public function test_broken_json_with_no_token_still_answers_401(): void
    {
        $this->call('POST', '/api/v1/tags', server: ['CONTENT_TYPE' => 'application/json'], content: '{"name": ')
            ->assertStatus(401);
    }

    private function send(string $method, string $path, string $body): TestResponse
    {
        return $this->withToken($this->token())->call($method, $path, server: $this->transformHeadersToServerVars([
            'Content-Type' => 'application/json',
        ]), content: $body);
    }

    private function token(): string
    {
        return $this->user->createToken('test', ['api_requests'])->plainTextToken;
    }
}
