<?php

namespace Tests\Unit\Rendering;

use App\Rendering\RenderProxy;
use App\Rules\SafeUrl;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class RenderProxyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('app.url', 'https://Snaps.example');
        config()->set('app.previous_urls', []);
        config()->set('services.render.asset_url', null);
        config()->set('services.render.internal_hosts', []);
        config()->set('media-library.disk_name', 'public');
        config()->set('filesystems.disks.public.url', 'https://snaps.example/storage');
    }

    public function test_only_the_origins_of_the_app_are_allowed_by_default()
    {
        $this->assertSame(['snaps.example:443'], RenderProxy::allowedOrigins());

        config()->set('services.render.asset_url', 'http://web:8080');
        $this->assertSame(['snaps.example:443', 'web:8080'], RenderProxy::allowedOrigins());
    }

    public function test_the_storage_of_the_media_is_allowed()
    {
        config()->set('media-library.disk_name', 's3');
        config()->set('filesystems.disks.s3.url', null);
        config()->set('filesystems.disks.s3.endpoint', 'http://minio:9000');

        $this->assertContains('minio:9000', RenderProxy::allowedOrigins());

        config()->set('filesystems.disks.s3.url', 'https://cdn.example/bucket');

        $this->assertContains('cdn.example:443', RenderProxy::allowedOrigins());
        $this->assertNotContains('minio:9000', RenderProxy::allowedOrigins());
    }

    public function test_an_internal_host_with_no_port_opens_the_web_ports_only()
    {
        config()->set('services.render.internal_hosts', ['Wiki.Internal', '10.0.0.5:8443', '[fd00::1]:80']);

        $this->assertSame(
            ['snaps.example:443', 'wiki.internal:80', 'wiki.internal:443', '10.0.0.5:8443', '[fd00::1]:80'],
            RenderProxy::allowedOrigins(),
        );
    }

    public static function internalUrls(): array
    {
        return [
            'web port' => ['http://wiki.invalid/a', true],
            'tls port' => ['https://WIKI.invalid/a', true],
            'another port' => ['http://wiki.invalid:6379/', false],
            'the port in the setting' => ['http://10.0.0.5:8443/', true],
            'another port of that host' => ['http://10.0.0.5/', false],
            'another internal host' => ['http://10.0.0.6:8443/', false],
            'the Azure host agent' => ['http://168.63.129.16/', false],
        ];
    }

    #[DataProvider('internalUrls')]
    public function test_the_url_rule_reads_the_same_setting(string $url, bool $passes)
    {
        config()->set('services.render.internal_hosts', ['wiki.invalid', '10.0.0.5:8443']);

        $this->assertSame($passes, (new SafeUrl)->passes('url', $url));
    }

    public function test_the_url_rule_refuses_internal_hosts_by_default()
    {
        $this->assertFalse((new SafeUrl)->passes('url', 'http://10.0.0.5:8443/'));
    }

    public function test_the_chrome_flags_leave_no_direct_connection()
    {
        $this->assertSame([
            '--proxy-server=http://127.0.0.1:3128',
            // Chrome connects to a loopback address with no proxy, unless this rule removes the exception.
            '--proxy-bypass-list=<-loopback>',
            '--webrtc-ip-handling-policy=disable_non_proxied_udp',
            '--force-webrtc-ip-handling-policy=disable_non_proxied_udp',
        ], RenderProxy::chromeArguments('127.0.0.1:3128'));
    }

    public function test_it_starts_a_proxy_for_one_render_and_stops_it()
    {
        $proxy = RenderProxy::start(config('services.browsershot.node_path') ?: 'node');

        $this->assertMatchesRegularExpression('~^http://127\.0\.0\.1:\d+$~', $proxy->url);
        $this->assertSame("Snapsbrew render proxy\n", Http::get($proxy->url)->body());

        $proxy->stop();

        $this->assertFalse(@fsockopen('127.0.0.1', parse_url($proxy->url, PHP_URL_PORT)));
    }

    public function test_a_node_that_does_not_start_stops_the_render_with_an_error()
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The render proxy did not start');

        RenderProxy::start('/no/such/node');
    }
}
