<?php

namespace App\Services;

use App\Enums\VereinsfliegerPriority;
use App\Jobs\Vf\RefreshFuelPrices;
use App\Models\GasStation;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\Repository;
use RuntimeException;

class VereinsfliegerFuelPrices
{
    public function __construct(
        private readonly Repository $cache,
        private readonly VereinsfliegerRequestGate $requestGate,
    ) {}

    /** @return array{entries: array, fetched_at: int|null, stale: bool, failed: bool} */
    public function getPriceBoard(): array
    {
        $snapshot = $this->snapshot();
        $stale = $snapshot === null || $snapshot['fetched_at'] <= now()->subHours(6)->timestamp;
        $failed = $this->cache->has($this->requestGate->key('fuel-prices:failed'));

        if ($stale && ! $failed) {
            RefreshFuelPrices::dispatch();
        }

        return [
            'entries' => $this->priceBoardEntries($snapshot['articles'] ?? []),
            'fetched_at' => $snapshot['fetched_at'] ?? null,
            'stale' => $stale,
            'failed' => $failed,
        ];
    }

    public function refresh(): void
    {
        $snapshot = $this->snapshot();

        if ($snapshot !== null && $snapshot['fetched_at'] > now()->subHours(6)->timestamp) {
            return;
        }

        $articles = $this->fetchArticlesById();

        $this->cache->put($this->requestGate->key('fuel-prices'), [
            'articles' => $articles,
            'fetched_at' => now()->timestamp,
        ], now()->addDay());
        $this->cache->forget($this->requestGate->key('fuel-prices:failed'));
    }

    public function markRefreshFailed(): void
    {
        $this->cache->put($this->requestGate->key('fuel-prices:failed'), true, now()->addHours(6));
    }

    private function snapshot(): ?array
    {
        $snapshot = $this->cache->get($this->requestGate->key('fuel-prices'));

        if (! is_array($snapshot)
            || ! is_int($snapshot['fetched_at'] ?? null)
            || ! $this->isValidCachedArticleMap($snapshot['articles'] ?? null)) {
            return null;
        }

        return $snapshot;
    }

    /**
     * @return array<int, array{fuel: string, amount: string, vat_rate: string|null}>
     */
    private function priceBoardEntries(array $articles): array
    {
        return GasStation::query()
            ->whereNotNull('vf_articleid')
            ->where('vf_articleid', '!=', '')
            ->orderBy('name')
            ->get()
            ->map(function (GasStation $station) use ($articles): ?array {
                $article = data_get($articles, $station->vf_articleid);
                if (! is_array($article)) {
                    return null;
                }

                $price = $this->findCurrentPrice(data_get($article, 'prices', []));
                if ($price === null) {
                    return null;
                }

                return [
                    'fuel' => $station->name,
                    'amount' => number_format($price['unit_price'], 2, ',', ''),
                    'vat_rate' => $price['sales_tax'],
                ];
            })
            ->filter()
            ->values()
            ->all();
    }

    /**
     * @return array<array-key, array<string, mixed>>
     */
    private function fetchArticlesById(): array
    {
        $client = app(VereinsfliegerClient::class);
        [$success, $status, $response] = $client->callWithRetry(VereinsfliegerPriority::LOW, fn ($vf) => $vf->GetArticles());

        if (! $success || $status !== 200 || ! is_array($response)) {
            throw new RuntimeException('Vereinsflieger article refresh failed (HTTP '.$status.').');
        }

        $articlesById = [];

        foreach ($response as $article) {
            if (! is_array($article)) {
                continue;
            }

            $articleId = data_get($article, 'articleid');
            if ((! is_int($articleId) && ! is_string($articleId)) || blank($articleId)) {
                continue;
            }

            $articlesById[$articleId] = $article;
        }

        if ($articlesById === []) {
            throw new RuntimeException('Vereinsflieger article refresh returned no usable articles.');
        }

        return $articlesById;
    }

    /**
     * @return array{unit_price: float, sales_tax: string|null}|null
     */
    private function findCurrentPrice(mixed $prices): ?array
    {
        if (! is_array($prices)) {
            return null;
        }

        $today = CarbonImmutable::today();
        $current = collect($prices)
            ->filter(fn ($price) => is_array($price))
            ->map(function (array $price): ?array {
                $validFrom = $this->parseDate(data_get($price, 'validfrom'));
                $validTo = $this->parseDate(data_get($price, 'validto'));
                $unitPrice = data_get($price, 'unitprice');

                if (! $validFrom || ! $validTo || ! is_numeric($unitPrice)) {
                    return null;
                }

                $salesTax = $this->normalizeSalesTax(data_get($price, 'salestax'));

                return [
                    'valid_from' => $validFrom,
                    'valid_to' => $validTo,
                    'unit_price' => (float) $unitPrice,
                    'sales_tax' => $salesTax,
                ];
            })
            ->filter();

        $activePrice = $current
            ->filter(fn (array $price) => $price['valid_from']->lte($today) && $price['valid_to']->gte($today))
            ->sortByDesc(fn (array $price) => $price['valid_from']->timestamp)
            ->first();

        if (is_array($activePrice)) {
            return [
                'unit_price' => $activePrice['unit_price'],
                'sales_tax' => $activePrice['sales_tax'],
            ];
        }

        $latestPrice = $current
            ->sortByDesc(fn (array $price) => $price['valid_from']->timestamp)
            ->first();

        if (! is_array($latestPrice)) {
            return null;
        }

        return [
            'unit_price' => $latestPrice['unit_price'],
            'sales_tax' => $latestPrice['sales_tax'],
        ];
    }

    private function parseDate(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || blank($value)) {
            return null;
        }

        try {
            return CarbonImmutable::parse($value)->startOfDay();
        } catch (\Throwable) {
            return null;
        }
    }

    private function normalizeSalesTax(mixed $value): ?string
    {
        if (! is_numeric($value)) {
            return null;
        }

        $normalized = rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.');

        return str_replace('.', ',', $normalized);
    }

    private function isValidCachedArticleMap(mixed $cached): bool
    {
        if (! is_array($cached)) {
            return false;
        }

        foreach ($cached as $article) {
            if (! is_array($article)) {
                return false;
            }
        }

        return true;
    }
}
