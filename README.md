# LfV Intranet

Member services and administration for Luftfahrtvereinigung Greven e.V., built with Laravel, Livewire, and Filament. Member login uses Vereinsflieger.

## Local setup

Requires PHP 8.4 or 8.5, Composer 2, and Node.js 24 (`nvm use`).

```bash
cp .env.example .env
composer install
npm ci
php artisan key:generate
```

Configure the database and `VF_USERNAME`, `VF_PASSWORD`, `VF_APPKEY`, and `VF_CID` in `.env`, then run:

```bash
php artisan migrate
php artisan serve
```

In separate terminals:

```bash
npm run dev
php artisan queue:work --queue=default,vereinsflieger-low
```

## Development

```bash
php artisan test       # Isolated in-memory SQLite database
./vendor/bin/pint      # Format PHP
npm run build         # Production assets
```

## Deployment and operation

Install Composer dependencies with `--no-dev --optimize-autoloader`, build assets with `npm ci && npm run build`, then run:

```bash
php artisan migrate --force
php artisan optimize
php artisan queue:restart
```

- Use an asynchronous queue (`QUEUE_CONNECTION=database`). Workers must process both `default` and `vereinsflieger-low`; Docker config: [queue.conf](docker/supervisor/queue.conf).
- Run `php artisan schedule:run` every minute via cron or the hosting platform. The Docker container starts workers; the scheduler must be configured separately.
- Instances sharing Vereinsflieger access must use the same shared `VF_CACHE_STORE`, cache prefix, `VF_RATE_LIMIT_NAMESPACE`, and `APP_KEY`. The cache must support atomic locks; a shared database cache works.
- Fuel price refreshes are scheduled every six hours. Page requests can queue a refresh for missing or stale prices; successful retrievals are at least six hours apart. During API failures, last known prices remain available for up to 24 hours.

### Production container (Coolify)

```bash
docker build --pull -t lfv-intranet:production .
sh tests/docker-smoke.sh lfv-intranet:production
```

The multi-stage [Dockerfile](Dockerfile) uses PHP 8.5 FPM on Debian Bookworm and Node.js 24 for asset compilation. Only missing PHP extensions are compiled: BCMath, EXIF, GD (JPEG/PNG/WebP/FreeType), Intl, PCNTL, PDO MySQL, and ZIP. Composer installs the lockfile without development dependencies; the application autoloader and Filament assets are generated after copying the source. Tailwind scans both application classes and views. The final image contains no Composer, Node.js, compiler, local database, development server marker, or host storage files. Composer checks the actual runtime's platform requirements during the build.

Nginx, PHP-FPM, and two `default` workers plus one `vereinsflieger-low` worker run under Supervisor. Root is used only by the entrypoint to prepare mounted storage permissions and render the Nginx configuration; caches and all long-running processes run as `www-data` (UID/GID 33). This preserves compatibility with existing root-owned Docker volumes. Start the container with its default user; application commands should use `docker exec --user www-data <container> php artisan ...`.

Configure these settings in Coolify:

| Setting | Production value |
| --- | --- |
| Build pack / Dockerfile | Dockerfile / `/Dockerfile` |
| Port / health check | `8080` / HTTP `GET /up` (override the port with `PORT`) |
| Runtime environment | Existing `APP_KEY`, public HTTPS `APP_URL`, database credentials, mail and integration credentials |
| Defaults provided by image | `APP_ENV=production`, `APP_DEBUG=false`, `LOG_CHANNEL=stderr`, `ENABLE_QUEUE_WORKER=true` |
| Queue | `QUEUE_CONNECTION=database`, `DB_QUEUE_RETRY_AFTER=150` or greater (worker timeout: 120 seconds) |
| Persistent volume | `/var/www/html/storage` when using local files; keep database/cache services persistent separately |
| Container stop timeout | At least **150 seconds**, so Supervisor can allow active jobs to finish |
| Scheduled task | Every minute: `gosu www-data php artisan schedule:run` |

Keep secrets and application configuration **runtime-only** in Coolify. Set `APP_ENV`, `APP_DEBUG`, and `LOG_CHANNEL` to the production values above if existing environment variables override the image defaults. `ENABLE_QUEUE_WORKER=false` disables both queues for separately deployed worker containers. No scheduler or migrations run automatically inside the web container; run migrations once as a release step before sending traffic to the new version. `/up` checks Laravel boot through Nginx and PHP-FPM; it does not verify external services or queue health.

At every production start, the entrypoint caches configuration, events, routes, views, Filament components, and Blade icons using the runtime environment. Any cache command failure stops startup. It never runs `optimize:clear`, which would also flush the shared application cache. Do not mount `bootstrap/cache` or application code; each image owns its generated bootstrap files. OPcache timestamp validation is disabled, so deploy code by replacing containers. Vite's versioned assets receive immutable cache headers; application and PHP logs go to container stderr.

The smoke test uses disposable containers and a separate SQLite volume. It verifies production extensions and caches, HTTP and static assets, file protection, GD image processing, non-root processes, persistent storage, worker restart behavior, both queues, clean shutdown, and failure on an unwritable configuration cache. It does not connect to production services.

The design follows [Laravel deployment recommendations](https://laravel.com/docs/13.x/deployment), [Laravel queue shutdown requirements](https://laravel.com/docs/13.x/queues#supervisor-configuration), [Docker build best practices](https://docs.docker.com/build/building/best-practices/), and the [official PHP image extension guidance](https://github.com/docker-library/docs/tree/master/php#how-to-install-more-php-extensions). Nginx, FPM, and workers remain together to preserve the existing Coolify deployment; the scheduler stays with the hosting platform. PHP/Node minor-version tags receive patch updates on a fresh build; lockfiles pin application dependencies.

## PDF generation (Gotenberg 9)

Team descriptions and expense reports require Gotenberg **9.x**. Set `GOTENBERG_URL` and, when enabled, both `GOTENBERG_USERNAME` and `GOTENBERG_PASSWORD`. PDF assets require `npm run build` even when using the Vite dev server. Pause expense approvals, reconcile pending accounting jobs and replace the web and worker containers together. Keep the database queue on the same database connection as expenses.

See [Gotenberg integration](docs/gotenberg.md) for supported receipts, failed approvals, service configuration and integration tests. No database migration is required.

## Umami Event Tracking

Tracking runs only in production. Reuse existing event names from [views](resources/views) and [Livewire components](app/Livewire).

- Static clicks: `data-umami-event`.
- Dynamic interactions: `window.trackUmamiEvent(name, data)`; Livewire: `$this->dispatch('umami-track', name: 'event_name', data: [...])`.
- Use `snake_case` names and property keys, categorical values, and no personal data or free text. The shared handler is in [app.js](resources/js/app.js).

[Contributing](CONTRIBUTING.md) · [Report a vulnerability](SECURITY.md) · [License: AGPL-3.0-or-later](LICENSE)
