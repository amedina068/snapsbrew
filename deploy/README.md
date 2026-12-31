# Deploy files

This folder holds the files that run Snapsbrew on a server. The Docker image uses `docker/`. The other folders are examples for a server. Copy an example, then replace the example values with your values.

| File | What it does |
|---|---|
| `docker/entrypoint.d/60-snapsbrew-setup.sh` | The Docker image runs this script at start. It creates the Passport keys and prints the setup URL. |
| `browserless/docker-compose.yml` | Runs Browserless for an install without Docker or for local development. Read `browserless/README.md`. |
| `nginx/snapsbrew-docker.conf` | NGINX terminates TLS in front of the Docker stack (`127.0.0.1:8080`). |
| `nginx/snapsbrew-php-fpm.conf` | NGINX serves the app with PHP-FPM, for an install without Docker. |
| `caddy/Caddyfile` | Caddy terminates TLS in front of the Docker stack. |
| `caddy/Caddyfile.php-fpm` | Caddy serves the app with PHP-FPM, for an install without Docker. |
| `systemd/snapsbrew-horizon.service` | systemd keeps Horizon, the queue worker, running. |
| `systemd/snapsbrew-scheduler.service` | systemd keeps the scheduler (`php artisan schedule:work`) running. |
| `supervisor/snapsbrew.conf` | Supervisor keeps Horizon and the scheduler running. Use it instead of the systemd units. |
| `php/snapsbrew.ini` | Sets the PHP upload and memory limits for PHP-FPM. |

## The example values

The examples use these values. Replace each one:

| Value | What it is |
|---|---|
| `snapsbrew.example` | The host of `APP_URL`. |
| `/var/www/snapsbrew` | The folder of the app. |
| `www-data` | The user that runs PHP-FPM, Horizon and the scheduler. |
| `/usr/bin/php` | The PHP CLI. |
| `/run/php/php8.4-fpm.sock` | The socket of PHP-FPM. |
| `/etc/letsencrypt/live/snapsbrew.example/` | The certificate folder for NGINX. Caddy gets its own certificate. |

## The render proxy

A page can send the render browser to an internal address of the server, for example with a redirect. So the browser opens every connection through the render proxy. The proxy refuses private and reserved addresses, and it connects only to the address that it checked.

| Renderer | What to do |
|---|---|
| The Docker image | Nothing. The image runs the proxy and Chromium uses it. |
| Browserless in Docker Compose | Use the Compose files of this version. They set `BROWSERLESS_PROXY`. |
| Browsershot with no `BROWSERSHOT_INSTANCE` | Nothing. Each render starts its own proxy with Node. |
| Browsershot with `BROWSERSHOT_INSTANCE` | Run the proxy as a service. Set `BROWSERSHOT_PROXY`. Start Chrome with the flags below. |
| Browserless without Docker Compose | Run the proxy as a service. Set `BROWSERLESS_PROXY` to an address that Browserless can reach. |

To run the proxy, use this command with systemd or Supervisor:

```bash
php artisan snapsbrew:render-proxy --listen=127.0.0.1:3128
```

Start the Chrome of `BROWSERSHOT_INSTANCE` with these flags:

```
--proxy-server=http://127.0.0.1:3128
--proxy-bypass-list=<-loopback>
--webrtc-ip-handling-policy=disable_non_proxied_udp
--force-webrtc-ip-handling-policy=disable_non_proxied_udp
```

If the variable is set and the proxy does not run, snaps render with no images and with no error. So use this order when you update an instance that needs a proxy service:

1. Deploy the new version. Page screenshots return `503` until step 5. Snaps still render.
2. Start the proxy.
3. Make sure that the proxy answers: `curl http://127.0.0.1:3128/` prints `Snapsbrew render proxy`.
4. With `BROWSERSHOT_INSTANCE`, start Chrome again with the flags above.
5. Set `BROWSERSHOT_PROXY` or `BROWSERLESS_PROXY`. If you cache the configuration, run `php artisan config:cache`. Then restart Horizon.
6. Run `php artisan snapsbrew:doctor`. The check `render_proxy` must be `ok`.

CAUTION: Do not publish the port of the proxy to the internet. The proxy has no password.

If a proxy is necessary and its setting is empty, a page screenshot returns `503`. Snaps still render. To make sure that the browser uses the proxy, run `php artisan snapsbrew:doctor` and read the check `render_proxy`.

The proxy opens the origins of `APP_URL`, `APP_PREVIOUS_URLS`, `RENDER_ASSET_URL` and the media disk with no address check. To open another private host, add it to `SNAPSBREW_INTERNAL_HOSTS`. Then restart the proxy.

The render proxy connects directly to the internet. The browser no longer uses the system variables `http_proxy` and `https_proxy`. If the server reaches the internet only through a company proxy, page screenshots and external images do not load.

In a container, the proxy does not know the public address of the server. If a port must stay private, close it in the firewall of the server too, not only in the firewall of the provider.

## The background processes

An install without Docker needs two processes next to the web server:

- Horizon (`php artisan horizon`) runs the queues `renders`, `imports`, `mail` and `default`.
- The scheduler runs the commands of `app/Console/Kernel.php` each minute.

Use systemd or Supervisor for both. Do not run the scheduler unit and the cron entry `schedule:run` together.

After each deploy, run `php artisan horizon:terminate`. Horizon stops after the current jobs, and the process manager starts it again with the new code. The stop timeout is 130 seconds, because a creative package item can run for 120 seconds.
