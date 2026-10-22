<?php

use App\Services\VereinsfliegerFuelPrices;
use Carbon\CarbonImmutable;
use Livewire\Attributes\Computed;
use Livewire\Component;

new class extends Component
{
    /** @return array{entries: array, fetched_at: int|null, stale: bool, failed: bool} */
    #[Computed]
    public function priceBoard(): array
    {
        return app(VereinsfliegerFuelPrices::class)->getPriceBoard();
    }

    #[Computed]
    public function priceBoardStand(): ?string
    {
        $fetchedAt = $this->priceBoard['fetched_at'];

        return $fetchedAt === null ? null : CarbonImmutable::createFromTimestamp($fetchedAt, config('app.timezone'))->format('d.m.Y H:i');
    }

    /**
     * @return array<string, int>
     */
    #[Computed]
    public function vatRateMarkers(): array
    {
        return collect($this->priceBoard['entries'])
            ->pluck('vat_rate')
            ->filter(fn (mixed $rate) => filled($rate))
            ->unique()
            ->values()
            ->mapWithKeys(fn (string $rate, int $index) => [$rate => $index + 1])
            ->all();
    }
};
?>

<div class="space-y-3" @if ($this->priceBoard['entries'] === []) wire:poll.10s.visible @endif>
    <x-ui.card title="Aktuelle Preise">
        <div class="bg-[#fffaf4] px-5 py-5 sm:px-6 sm:py-6">
            @forelse ($this->priceBoard['entries'] as $entry)
                @php($vatMarker = data_get($this->vatRateMarkers, data_get($entry, 'vat_rate')))

                <div wire:key="fuel-price-{{ $loop->index }}" class="grid grid-cols-[minmax(0,1fr)_auto] items-end gap-4 border-b border-primary/15 py-4 first:pt-0 last:border-b-0 last:pb-0 sm:py-5">
                    <div class="min-w-0">
                        <p class="text-[11px] font-medium uppercase tracking-[0.1em] text-neutral-500">Kraftstoff</p>
                        <p class="mt-1 truncate text-xl font-semibold tracking-tight text-neutral-900 sm:text-2xl">
                            {{ strtoupper($entry['fuel']) }}
                        </p>
                    </div>

                    <div class="flex items-end gap-1.5">
                        <p class="font-mono text-4xl leading-none font-bold text-neutral-900 tabular-nums sm:text-5xl">
                            {{ $entry['amount'] }}
                        </p>
                        <span class="mb-1.5 text-xs font-semibold uppercase tracking-[0.08em] text-primary sm:text-sm">
                            Euro
                            @if (filled($vatMarker))
                                <sup class="align-top text-[9px] leading-none sm:text-[10px]">{{ $vatMarker }}</sup>
                            @endif
                        </span>
                    </div>
                </div>
            @empty
                <div class="py-5 text-center text-sm text-neutral-500 sm:py-6" role="status">
                    @if ($this->priceBoard['failed'])
                        Preise vorübergehend nicht verfügbar.
                    @elseif ($this->priceBoard['stale'])
                        Preise werden geladen …
                    @else
                        Keine Preise
                    @endif
                </div>
            @endforelse
        </div>
    </x-ui.card>

    @if ($this->priceBoard['entries'] && $this->priceBoard['stale'])
        <p class="text-xs text-neutral-500" role="status">
            {{ $this->priceBoard['failed'] ? 'Aktualisierung derzeit nicht möglich. Letzter verfügbarer Stand.' : 'Preise werden aktualisiert …' }}
        </p>
    @endif

    <div class="flex items-end justify-between gap-4 text-[11px] text-neutral-500 sm:text-xs">
        <div class="min-w-0 space-y-0.5 text-left">
            @foreach ($this->vatRateMarkers as $rate => $marker)
                <p wire:key="vat-rate-{{ $rate }}">{{ $marker }}) Inkl. {{ $rate }} % MwSt.</p>
            @endforeach
        </div>

        @if ($this->priceBoardStand)
            <div class="shrink-0 text-right">
                Stand {{ $this->priceBoardStand }}
            </div>
        @endif
    </div>
</div>
