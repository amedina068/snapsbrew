<?php

namespace App\Rendering;

use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

/**
 * The proxy between the render browser and the network.
 *
 * `SafeUrl` checks only the first URL. A page can then send the browser to an
 * internal address, for example with a redirect. So the browser sends every
 * connection to `resources/render-proxy/render-proxy.mjs`, which checks the
 * address of each one.
 *
 * `snapsbrew:render-proxy` runs the proxy as a service, for a Chrome that is
 * already running and for Browserless. When Browsershot starts a new Chrome
 * for each render, `start()` runs one proxy for that render.
 */
final class RenderProxy
{
    /** The proxy answers this URL itself. Only a browser that uses the proxy can open it. */
    public const SELF_TEST_URL = 'http://render-proxy.invalid/';

    /** Chrome opens loopback addresses with no proxy, unless this flag removes that exception. */
    public const NO_BYPASS = '--proxy-bypass-list=<-loopback>';

    private function __construct(
        public readonly string $url,
        private readonly Process $process,
        private readonly InputStream $input,
    ) {}

    /**
     * The `host:port` list that the proxy opens with no address check: the
     * app, its media, and SNAPSBREW_INTERNAL_HOSTS. Only the operator of the
     * instance sets these values.
     *
     * @return list<string>
     */
    public static function allowedOrigins(): array
    {
        $disk = (array) config('filesystems.disks.'.config('media-library.disk_name'));

        return collect([
            config('app.url'),
            ...config('app.previous_urls', []),
            config('services.render.asset_url'),
            ($disk['url'] ?? null) ?: ($disk['endpoint'] ?? null),
        ])
            ->map(fn ($url) => self::origin((string) $url))
            ->filter()
            ->merge(self::internalOrigins())
            ->unique()
            ->values()
            ->all();
    }

    /**
     * SNAPSBREW_INTERNAL_HOSTS as `host:port`. An entry with no port opens
     * the ports 80 and 443.
     *
     * @return list<string>
     */
    public static function internalOrigins(): array
    {
        return collect(config('services.render.internal_hosts', []))
            ->map(fn ($host) => strtolower(trim((string) $host)))
            ->filter()
            ->flatMap(fn (string $host) => preg_match('/:\d+$/', $host) && ! preg_match('/^[^\[].*:.*:/', $host)
                ? [$host]
                : ["{$host}:80", "{$host}:443"])
            ->values()
            ->all();
    }

    /**
     * The flags that make Chrome use the proxy for every connection. WebRTC
     * opens its own sockets, so it needs its own flag. The headless shell and
     * the full Chrome read different names of that flag.
     *
     * @return list<string>
     */
    public static function chromeArguments(string $proxy): array
    {
        $proxy = Str::startsWith($proxy, ['http://', 'https://']) ? $proxy : "http://{$proxy}";

        return [
            "--proxy-server={$proxy}",
            self::NO_BYPASS,
            '--webrtc-ip-handling-policy=disable_non_proxied_udp',
            '--force-webrtc-ip-handling-policy=disable_non_proxied_udp',
        ];
    }

    /** @return array{command: list<string>, env: array<string, string>} */
    public static function command(string $node, string $listen): array
    {
        return [
            'command' => [$node, resource_path('render-proxy/render-proxy.mjs')],
            'env' => ['RENDER_PROXY_LISTEN' => $listen, 'RENDER_PROXY_ALLOW' => implode(',', self::allowedOrigins())],
        ];
    }

    /** Start a proxy on a free loopback port. Call `stop()` after the render. */
    public static function start(string $node): self
    {
        ['command' => $command, 'env' => $env] = self::command($node, '127.0.0.1:0');

        $input = new InputStream;
        $process = new Process($command, null, $env + ['RENDER_PROXY_UNTIL_STDIN_CLOSES' => '1'], $input, null);
        $process->start();

        // A wrong Node path must stop the render with an error, not hold it.
        // Process::waitUntil() waits with no end when Node does not start.
        $port = null;
        $deadline = microtime(true) + 10;

        while ($port === null && microtime(true) < $deadline) {
            $running = $process->isRunning();

            if (preg_match('/listening on port (\d+)/', $process->getOutput(), $match)) {
                $port = $match[1];
            } elseif (! $running) {
                break;
            } else {
                usleep(10_000);
            }
        }

        if ($port === null) {
            $input->close();
            $process->stop(0);

            throw new RuntimeException('The render proxy did not start: '.trim($process->getErrorOutput()));
        }

        return new self("http://127.0.0.1:{$port}", $process, $input);
    }

    public function stop(): void
    {
        $this->input->close();
        $this->process->stop(1);
    }

    private static function origin(string $url): ?string
    {
        $parts = parse_url($url);

        if (empty($parts['host']) || ! in_array($scheme = strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)) {
            return null;
        }

        return strtolower($parts['host']).':'.($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
    }
}
