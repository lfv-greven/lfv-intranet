<?php

namespace Tests\Feature;

use App\Enums\FuelType;
use App\Enums\VereinsfliegerPriority;
use App\Exceptions\VereinsfliegerDeferred;
use App\Exceptions\VereinsfliegerTransportException;
use App\Jobs\Vf\RefreshFuelPrices;
use App\Models\GasStation;
use App\Services\VereinsfliegerClient;
use App\Services\VereinsfliegerFuelPrices;
use App\Services\VereinsfliegerRequestGate;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Mockery;
use Mockery\MockInterface;
use RuntimeException;
use Tests\TestCase;

class VereinsfliegerFuelPricesTest extends TestCase
{
    use RefreshDatabase;

    private VereinsfliegerFuelPrices $prices;

    private Repository $cache;

    private MockInterface $client;

    private string $cacheKey;

    private array $articles;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('cache.stores.vf-test', ['driver' => 'array']);
        config()->set('services.vereinsflieger.rate_limit.cache_store', 'vf-test');
        $this->cache = Cache::store('vf-test');
        $this->cacheKey = app(VereinsfliegerRequestGate::class)->key('fuel-prices');
        $this->client = $this->mock(VereinsfliegerClient::class);
        $this->prices = app(VereinsfliegerFuelPrices::class);
        $this->freezeTime();
        Queue::fake();

        GasStation::create([
            'name' => 'Avgas',
            'fuel_type' => FuelType::avgas,
            'capacity' => 10000,
            'vf_articleid' => '12345',
        ]);

        $this->articles = [[
            'articleid' => '12345',
            'prices' => [[
                'validfrom' => now()->subDay()->toDateString(),
                'validto' => now()->addMonth()->toDateString(),
                'unitprice' => '2.50',
                'salestax' => '19',
            ]],
        ]];
    }

    public function test_numeric_article_ids_remain_cached_in_the_shared_vf_store(): void
    {
        $this->client->shouldReceive('callWithRetry')
            ->once()->with(VereinsfliegerPriority::LOW, Mockery::type('callable'))
            ->andReturn([true, 200, $this->articles]);

        $this->prices->refresh();
        $this->prices->refresh();

        $board = $this->prices->getPriceBoard();

        $this->assertSame([['fuel' => 'Avgas', 'amount' => '2,50', 'vat_rate' => '19']], $board['entries']);
        $this->assertSame($board, $this->prices->getPriceBoard());
        $this->assertSame(now()->timestamp, $board['fetched_at']);
        $this->assertFalse($board['stale']);
        $this->assertNull(Cache::store('array')->get($this->cacheKey));
        Livewire::test('refueling-prices-page')
            ->assertSee('2,50')
            ->assertDontSee('wire:poll', escape: false);
        Queue::assertNothingPushed();
    }

    public function test_prices_are_only_refreshed_after_six_hours(): void
    {
        $this->client->shouldReceive('callWithRetry')->twice()->andReturn([true, 200, $this->articles]);
        $this->prices->refresh();

        $this->travelTo(now()->addHours(6)->subSecond());

        $this->assertFalse($this->prices->getPriceBoard()['stale']);
        (new RefreshFuelPrices)->handle($this->prices);
        Queue::assertNothingPushed();

        $this->travel(1)->seconds();

        $this->assertTrue($this->prices->getPriceBoard()['stale']);
        Queue::assertPushed(RefreshFuelPrices::class, 1);
        (new RefreshFuelPrices)->handle($this->prices);
        $this->assertFalse($this->prices->getPriceBoard()['stale']);
        $this->assertSame(now()->timestamp, $this->prices->getPriceBoard()['fetched_at']);
    }

    public function test_cold_cache_queues_one_refresh_and_prices_appear_on_the_next_livewire_update(): void
    {
        $component = Livewire::test('refueling-prices-page')
            ->assertSee('Preise werden geladen')
            ->assertDontSee('Stand ')
            ->assertSee('wire:poll.10s.visible', escape: false);

        $component->call('$refresh')->assertSee('Preise werden geladen');
        Queue::assertPushed(RefreshFuelPrices::class, 1);

        $this->client->shouldReceive('callWithRetry')->once()->andReturn([true, 200, $this->articles]);
        (new RefreshFuelPrices)->handle($this->prices);

        $component->call('$refresh')
            ->assertSee('2,50')
            ->assertSee('Stand '.now()->format('d.m.Y H:i'))
            ->assertDontSee('Preise werden geladen')
            ->assertDontSee('wire:poll', escape: false);
    }

    public function test_price_component_only_mounts_when_its_tab_is_opened(): void
    {
        $component = Livewire::test('refueling-page')
            ->assertSeeLivewire('refueling-entry-page')
            ->assertDontSeeLivewire('refueling-prices-page');

        Queue::assertNothingPushed();

        $this->assertSame(1, preg_match('/<form\b[^>]*wire:id="([^"]+)"/', $component->html(), $form));

        $component->set('tab', 'prices')->assertSeeLivewire('refueling-prices-page');
        $component->set('tab', 'create')
            ->assertSee('wire:id="'.$form[1].'"', escape: false)
            ->assertDontSeeLivewire('refueling-prices-page');
        $component->set('tab', 'prices')->assertSeeLivewire('refueling-prices-page');

        Queue::assertPushed(RefreshFuelPrices::class, 1);
    }

    public function test_cold_token_deferral_is_retried_without_reloading_the_page(): void
    {
        $component = Livewire::test('refueling-prices-page')->assertSee('Preise werden geladen');
        $this->client->shouldReceive('callWithRetry')->once()->andThrow(new VereinsfliegerDeferred(1, 'token_refresh'));
        $this->client->shouldReceive('callWithRetry')->once()->andReturn([true, 200, $this->articles]);
        $queueJob = Mockery::mock(Job::class);
        $queueJob->shouldReceive('release')->once()->with(Mockery::on(fn (int $delay) => $delay >= 1 && $delay <= 3));
        $job = new RefreshFuelPrices;
        $job->setJob($queueJob);

        $job->middleware()[0]->handle($job, fn ($job) => $job->handle($this->prices));
        $component->call('$refresh')->assertSee('Preise werden geladen');
        Queue::assertPushed(RefreshFuelPrices::class, 1);

        (new RefreshFuelPrices)->handle($this->prices);

        $component->call('$refresh')->assertSee('2,50')->assertDontSee('Preise werden geladen');
    }

    public function test_malformed_cached_data_triggers_a_refresh_instead_of_breaking_the_page(): void
    {
        $this->cache->put($this->cacheKey, ['articles' => [12345 => 'invalid'], 'fetched_at' => now()->timestamp], 86400);

        Livewire::test('refueling-prices-page')->assertSee('Preise werden geladen');

        Queue::assertPushed(RefreshFuelPrices::class, 1);
    }

    public function test_last_known_prices_expire_after_one_day(): void
    {
        $this->client->shouldReceive('callWithRetry')->once()->andReturn([true, 200, $this->articles]);
        $this->prices->refresh();

        $this->travel(25)->hours();

        $board = $this->prices->getPriceBoard();
        $this->assertSame([], $board['entries']);
        $this->assertNull($board['fetched_at']);
        Queue::assertPushed(RefreshFuelPrices::class, 1);
    }

    public function test_rate_limit_deferral_releases_the_job_and_keeps_last_known_prices(): void
    {
        $fetchedAt = now()->subHours(7)->timestamp;
        $this->cache->put($this->cacheKey, ['articles' => [12345 => $this->articles[0]], 'fetched_at' => $fetchedAt], 86400);
        $this->client->shouldReceive('callWithRetry')->once()->andThrow(new VereinsfliegerDeferred(180, 'upstream_429'));
        $queueJob = Mockery::mock(Job::class);
        $queueJob->shouldReceive('release')->once()->with(Mockery::on(fn (int $delay) => $delay >= 180 && $delay <= 182));
        $job = new RefreshFuelPrices;
        $job->setJob($queueJob);

        $job->middleware()[0]->handle($job, fn ($job) => $job->handle($this->prices));

        $board = $this->prices->getPriceBoard();
        $this->assertSame('2,50', $board['entries'][0]['amount']);
        $this->assertSame($fetchedAt, $board['fetched_at']);
        $this->assertTrue($board['stale']);
        $this->assertFalse($board['failed']);

        Livewire::test('refueling-prices-page')
            ->assertSee('2,50')
            ->assertSee('Preise werden aktualisiert')
            ->assertDontSee('wire:poll', escape: false);
    }

    public function test_transport_failure_preserves_the_snapshot(): void
    {
        $snapshot = ['articles' => [12345 => $this->articles[0]], 'fetched_at' => now()->subHours(7)->timestamp];
        $this->cache->put($this->cacheKey, $snapshot, 86400);
        $this->client->shouldReceive('callWithRetry')->once()->andThrow(new VereinsfliegerTransportException('articles/list', 'Timeout'));

        try {
            (new RefreshFuelPrices)->handle($this->prices);
            $this->fail('A transport failure must reach the queue retry handler.');
        } catch (VereinsfliegerTransportException) {
            $this->assertSame($snapshot, $this->cache->get($this->cacheKey));
        }
    }

    public function test_empty_or_failed_responses_do_not_replace_last_known_prices(): void
    {
        $snapshot = ['articles' => [12345 => $this->articles[0]], 'fetched_at' => now()->subHours(7)->timestamp];
        $this->cache->put($this->cacheKey, $snapshot, 86400);
        $this->client->shouldReceive('callWithRetry')->once()->andReturn([false, 503, null]);
        $this->client->shouldReceive('callWithRetry')->once()->andReturn([true, 200, []]);

        for ($attempt = 0; $attempt < 2; $attempt++) {
            try {
                $this->prices->refresh();
                $this->fail('An unsuccessful article refresh must be retried by the queue.');
            } catch (RuntimeException) {
                $this->assertSame($snapshot, $this->cache->get($this->cacheKey));
            }
        }
    }

    public function test_exhausted_retries_show_an_error_and_pause_new_dispatches(): void
    {
        (new RefreshFuelPrices)->failed(new RuntimeException('Unavailable'));

        Livewire::test('refueling-prices-page')->assertSee('Preise vorübergehend nicht verfügbar');
        Queue::assertNothingPushed();

        $this->travelTo(now()->addHours(6)->subSecond());

        $this->prices->getPriceBoard();
        Queue::assertNothingPushed();

        $this->travel(1)->seconds();

        $this->prices->getPriceBoard();
        Queue::assertPushed(RefreshFuelPrices::class, 1);
    }

    public function test_a_successful_refresh_replaces_stale_data_and_clears_the_error(): void
    {
        $this->cache->put($this->cacheKey, ['articles' => [12345 => $this->articles[0]], 'fetched_at' => now()->subHours(7)->timestamp], 86400);
        $this->prices->markRefreshFailed();
        $this->articles[0]['prices'][0]['unitprice'] = '2.75';
        $this->client->shouldReceive('callWithRetry')->once()->andReturn([true, 200, $this->articles]);

        $this->prices->refresh();

        $board = $this->prices->getPriceBoard();
        $this->assertSame('2,75', $board['entries'][0]['amount']);
        $this->assertFalse($board['failed']);
        $this->assertFalse($board['stale']);
    }
}
