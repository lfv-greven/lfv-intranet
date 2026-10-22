<?php

namespace App\Jobs\Vf;

use App\Jobs\Concerns\UsesVereinsfliegerLowPriorityQueue;
use App\Services\VereinsfliegerFuelPrices;
use App\Services\VereinsfliegerRequestGate;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\UniqueFor;
use Illuminate\Support\Facades\Cache;
use Throwable;

#[UniqueFor(3600)]
class RefreshFuelPrices implements ShouldBeUnique, ShouldQueue
{
    use Queueable;
    use UsesVereinsfliegerLowPriorityQueue;

    public int $backoff = 30;

    public function __construct()
    {
        $this->configureVereinsfliegerLowPriorityQueue();
    }

    public function handle(VereinsfliegerFuelPrices $prices): void
    {
        $prices->refresh();
    }

    public function failed(?Throwable $exception): void
    {
        app(VereinsfliegerFuelPrices::class)->markRefreshFailed();
    }

    public function uniqueId(): string
    {
        return app(VereinsfliegerRequestGate::class)->key('fuel-prices');
    }

    public function uniqueVia(): Repository
    {
        return Cache::store(config('services.vereinsflieger.rate_limit.cache_store'));
    }
}
