<?php

namespace Tests\Feature;

use App\Contracts\SnapRenderer;
use App\Models\ApiKey;
use App\Models\ApiLog;
use App\Models\Company;
use App\Models\Snap;
use App\Models\Template;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\FakeRenderer;
use Tests\TestCase;

/**
 * A signed URL is public. It renders one image, and only its query decides
 * which one. Each other form of the same URL gives the same image from the
 * cache or no image.
 */
class SignedUrlQueryOnlyTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'signing-key';

    private const PATH = '/signed-url/image.jpg';

    private Template $template;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        $this->app->instance(SnapRenderer::class, new FakeRenderer);

        $company = Company::factory()->create();
        $user = User::factory()->create(['company_id' => $company->id]);
        $this->template = Template::factory()->create(['user_id' => $user->id, 'company_id' => $company->id]);
        ApiKey::factory()->signedUrl()->create(['user_id' => $user->id, 'company_id' => $company->id, 'key' => self::KEY]);
    }

    /** @param array<string, string> $extra */
    private function signedLink(array $extra = [], string $text = 'Hello'): string
    {
        $fields = ['template_id' => $this->template->uuid, 'variants' => base64_encode((string) json_encode([['layer' => 'title', 'text' => $text]]))] + $extra;
        ksort($fields);
        $signed = implode('&', array_map(fn ($key, $value) => "{$key}={$value}", array_keys($fields), $fields));

        return http_build_query($fields + ['signature' => hash_hmac('sha256', $signed, self::KEY)]);
    }

    private function getWithJson(string $url, array $body): TestResponse
    {
        return $this->call('GET', $url, [], [], [], ['CONTENT_TYPE' => 'application/json'], (string) json_encode($body));
    }

    private function snaps(): int
    {
        return Snap::query()->where('template_id', $this->template->id)->count();
    }

    public function test_a_json_body_cannot_carry_the_signed_fields(): void
    {
        parse_str($this->signedLink(), $signed);

        foreach (range(1, 3) as $i) {
            // The body wins over a query parameter with the same name.
            foreach (["n={$i}", "variants=x{$i}", "template_id={$this->template->uuid}&variants=x{$i}"] as $query) {
                $this->getWithJson(self::PATH.'?'.$query, $signed)->assertOk()->assertHeader('Content-Type', 'image/png');
            }
        }

        $this->assertSame([0, 0], [$this->snaps(), ApiLog::query()->count()]);
    }

    public function test_a_json_body_cannot_change_the_image_of_a_valid_url(): void
    {
        $other = base64_encode((string) json_encode([['layer' => 'title', 'text' => 'Other words']]));

        $this->getWithJson(self::PATH.'?'.$this->signedLink(), ['variants' => $other, 'format' => 'webp', 'template' => 'x', 'n' => 1])->assertRedirect();

        $snap = Snap::query()->sole();
        $this->assertStringContainsString('Hello', $snap->variants);
        $this->assertSame('png', $snap->format);
        $this->assertStringNotContainsString($other, ApiLog::query()->sole()->request);

        $this->get(self::PATH.'?'.$this->signedLink())->assertRedirect();
        $this->assertSame(1, $this->snaps());
    }

    public function test_another_spelling_of_a_valid_url_uses_the_cached_image(): void
    {
        $query = $this->signedLink();
        $this->get(self::PATH.'?'.$query)->assertRedirect();

        foreach ([
            '/signed-url/image.jp%67?'.$query,
            '/signed%2Durl/image.jpg?'.$query,
            self::PATH.'?'.$query.'%20',
            self::PATH.'?'.$query.'%20%20',
            self::PATH.'?'.str_replace('variants=', 'variants=%20%09', $query),
            self::PATH.'?'.implode('&', array_reverse(explode('&', $query))),
            self::PATH.'?variants=old&'.$query,
        ] as $url) {
            $this->get($url)->assertRedirect();
        }

        $this->assertSame(1, $this->snaps());
    }

    public function test_joined_or_nested_parameters_render_nothing(): void
    {
        $query = $this->signedLink(['transparent' => 'true']);
        parse_str($query, $fields);

        $joined = ['template_id' => $fields['template_id'], 'transparent' => 'true&variants='.$fields['variants'], 'signature' => $fields['signature']];
        $name = ['template_id' => $fields['template_id'], 'transparent=true&variants' => $fields['variants'], 'signature' => $fields['signature']];

        $this->get(self::PATH.'?'.http_build_query($joined))->assertOk();
        $this->get(self::PATH.'?'.http_build_query($name))->assertOk();
        $this->get(self::PATH.'?'.$query.'&extra[]=1')->assertOk();
        $this->get(self::PATH.'?template_id[]=1')->assertOk();

        $this->assertSame(0, $this->snaps());
    }

    /** The key of an image from an old version. A change renders every image again. */
    public function test_the_cache_key_of_an_existing_image_does_not_change(): void
    {
        foreach ([[], ['format' => 'webp', 'transparent' => 'true'], ['utm' => 'a b&c+ñ', 'empty' => '']] as $extra) {
            $query = $this->signedLink($extra, 'Año ✦ ??>>');
            parse_str($query, $fields);
            ksort($fields);
            $old = md5('https://snapsbrew.com'.self::PATH.'?'.http_build_query($fields, '', '&', PHP_QUERY_RFC3986).'|v='.$this->template->published_version_id);

            $this->get(self::PATH.'?'.$query)->assertRedirect();
            $this->assertSame($old, Snap::query()->latest('id')->value('identifier'));
        }
    }

    /**
     * The links of Legendsverse (`App\Support\SnapsbrewSignedUrl`) and Comicade
     * (`App\Services\Snapsbrew\SnapsbrewSignedUrl`) sign the encoded query and
     * use base64url with no padding. Comicade sends no `variants` when it has none.
     */
    public function test_the_links_of_the_known_clients_work(): void
    {
        $variants = [['layer' => 'title', 'text' => 'Spider-Man: Año'], ['layer' => 'cover', 'hidden' => true]];

        foreach ([json_encode($variants), null] as $json) {
            $fields = ['template_id' => $this->template->uuid];

            if ($json !== null) {
                $fields['variants'] = rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
            }

            ksort($fields);
            $query = http_build_query($fields);
            $url = 'http://localhost'.self::PATH.'?'.$query.'&signature='.hash_hmac('sha256', $query, self::KEY);

            $this->get($url)->assertRedirect();
            $this->get($url)->assertRedirect();
        }

        $this->assertSame(2, $this->snaps());
    }
}
