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

## Umami Event Tracking

Tracking runs only in production. Reuse existing event names from [views](resources/views) and [Livewire components](app/Livewire).

- Static clicks: `data-umami-event`.
- Dynamic interactions: `window.trackUmamiEvent(name, data)`; Livewire: `$this->dispatch('umami-track', name: 'event_name', data: [...])`.
- Use `snake_case` names and property keys, categorical values, and no personal data or free text. The shared handler is in [app.js](resources/js/app.js).

[Contributing](CONTRIBUTING.md) · [Report a vulnerability](SECURITY.md) · [License: AGPL-3.0-or-later](LICENSE)
