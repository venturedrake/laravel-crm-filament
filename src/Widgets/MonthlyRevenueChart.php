<?php

namespace VentureDrake\LaravelCrmFilament\Widgets;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Filament\Widgets\ChartWidget;
use Illuminate\Database\Eloquent\Builder;
use VentureDrake\LaravelCrm\Models\Invoice;
use VentureDrake\LaravelCrm\Models\Order;
use VentureDrake\LaravelCrmFilament\Concerns\HasChartRangeFilter;
use VentureDrake\LaravelCrmFilament\Support\CurrencyTotals;

class MonthlyRevenueChart extends ChartWidget
{
    use HasChartRangeFilter;

    protected static ?int $sort = 4;

    protected int | string | array $columnSpan = 1;

    public ?string $filter = 'last_30_days';

    public function getHeading(): ?string
    {
        return __('laravel-crm-filament::labels.dashboard.revenue_trend');
    }

    protected function getType(): string
    {
        return 'line';
    }

    protected function getData(): array
    {
        [$start, $end, $bucket, $format] = $this->chartRange();

        $labels = [];
        $cursor = $start->copy();

        while ($cursor->lte($end)) {
            $labels[$cursor->copy()->getTimestamp()] = $cursor->format($format);
            $cursor = $this->advanceCursor($cursor, $bucket);
        }

        $empty = array_fill_keys(array_keys($labels), 0);

        $invoices = $this->seriesByCurrency(Invoice::query()->whereNotNull('fully_paid_at'), 'fully_paid_at', $empty, $start, $end, $bucket);
        $orders = $this->seriesByCurrency(Order::query(), 'created_at', $empty, $start, $end, $bucket);

        $currencies = array_keys(CurrencyTotals::sort($invoices + $orders));
        $showCurrency = CurrencyTotals::hasOther($currencies);

        // Colour tells invoices from orders, so a dash pattern tells the
        // currencies apart, as in core 2.8.0. It is the same one for both.
        $dashes = [[], [6, 4], [2, 3], [12, 4, 2, 4], [12, 6]];

        $datasets = [];

        foreach ([
            [__('laravel-crm-filament::labels.dashboard.paid_invoices'), $invoices, '#05b3a9', 'rgba(5,179,169,0.2)'],
            [__('laravel-crm-filament::labels.dashboard.orders'), $orders, '#6505B3', 'rgba(101,5,179,0.2)'],
        ] as [$label, $series, $color, $background]) {
            foreach ($series as $currency => $values) {
                $dash = $dashes[array_search($currency, $currencies, true) % count($dashes)];

                $datasets[] = [
                    'label' => $label . ($showCurrency ? ' (' . $currency . ')' : ''),
                    'data' => CurrencyTotals::chartAmounts($values),
                    'borderColor' => $color,
                    'backgroundColor' => $background,
                    'fill' => false,
                    'tension' => 0.3,
                    ...($dash === [] ? [] : ['borderDash' => $dash]),
                ];
            }
        }

        return [
            'datasets' => $datasets,
            'labels' => array_values($labels),
        ];
    }

    /**
     * The `total` of the records dated in the chart's range, summed per bucket
     * as one series per currency.
     *
     * @param  array<int, int>  $empty  zero per bucket timestamp
     * @return array<string, array<int, int>>
     */
    protected function seriesByCurrency(Builder $query, string $dateColumn, array $empty, CarbonInterface $start, CarbonInterface $end, string $bucket): array
    {
        $records = $query->whereBetween($dateColumn, [$start, $end])
            ->toBase()
            ->get([$dateColumn, 'total', 'currency']);

        $series = [];

        foreach ($records as $record) {
            $key = $this->bucketKey(Carbon::parse($record->{$dateColumn}), $start, $bucket);

            if ($key !== null && isset($empty[$key])) {
                $currency = CurrencyTotals::code($record->currency);
                $series[$currency] ??= $empty;
                $series[$currency][$key] += (int) $record->total;
            }
        }

        return CurrencyTotals::series($series, $empty);
    }

    protected function allTimeStart(CarbonInterface $now): CarbonInterface
    {
        $earliestInvoice = Invoice::query()
            ->whereNotNull('fully_paid_at')
            ->min('fully_paid_at');

        $earliestOrder = Order::query()->min('created_at');

        $candidates = array_filter([$earliestInvoice, $earliestOrder]);

        if (empty($candidates)) {
            return $now->copy()->subMonth();
        }

        $earliest = collect($candidates)
            ->map(fn ($ts) => Carbon::parse($ts))
            ->sort()
            ->first();

        return $earliest;
    }
}
