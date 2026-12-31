<?php

namespace App\Console\Commands;

use App\Rendering\RenderProxy;
use Illuminate\Console\Command;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Runs the render proxy until a signal stops it. Use it as a service next to
 * a Chrome that is already running, or next to Browserless.
 */
class RenderProxyCommand extends Command
{
    protected $signature = 'snapsbrew:render-proxy
        {--listen=127.0.0.1:3128 : The host and the port. Only the render browser must reach them}';

    protected $description = 'Run the proxy that keeps the render browser away from internal addresses.';

    public function handle(): int
    {
        $node = config('services.browsershot.node_path') ?: (new ExecutableFinder)->find('node', 'node', ['/usr/local/bin', '/usr/bin']);
        ['command' => $command, 'env' => $env] = RenderProxy::command($node, (string) $this->option('listen'));

        // Node replaces the PHP process, so a service keeps one process and
        // its signals go to the proxy.
        if (function_exists('pcntl_exec') && is_executable($command[0])) {
            pcntl_exec($command[0], array_slice($command, 1), $env + getenv());
        }

        return (new Process($command, null, $env, null, null))->run(fn (string $type, string $output) => $this->output->write($output));
    }
}
