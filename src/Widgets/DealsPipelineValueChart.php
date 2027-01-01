<?php

namespace VentureDrake\LaravelCrmFilament\Widgets;

use Filament\Widgets\ChartWidget;
use VentureDrake\LaravelCrm\Models\Deal;
use VentureDrake\LaravelCrm\Models\Pipeline;
use VentureDrake\LaravelCrm\Models\PipelineStage;
use VentureDrake\LaravelCrmFilament\Support\CurrencyTotals;

class DealsPipelineValueChart extends ChartWidget
{
    /** One per currency, as in core 2.8.0's chart. */
    private const CURRENCY_COLORS = [
        '#05b3a9', '#6505B3', '#B34105', '#2563eb', '#d946ef',
        '#f59e0b', '#10b981', '#6366f1', '#ef4444', '#8b5cf6',
    ];

    protected static ?int $sort = 5;

    protected int | string | array $columnSpan = 1;

    public function getHeading(): ?string
    {
        return __('laravel-crm-filament::labels.dashboard.pipeline_by_stage_deals');
    }

    protected function getType(): string
    {
        return 'bar';
    }

    /**
     * Timeless chart per AC — no period filter dropdown.
     */
    protected function getFilters(): ?array
    {
        return null;
    }

    protected function getData(): array
    {
        // Deal pipelines only — every module (quotes, orders, invoices…) has
        // its own pipeline, and their stages would otherwise flood the axis.
        $stages = PipelineStage::query()
            ->whereIn('pipeline_id', Pipeline::query()->where('model', Deal::class)->select('id'))
            ->orderBy('order')
            ->get();

        $query = Deal::query()
            ->whereNull('closed_status')
            ->whereIn('pipeline_stage_id', $stages->pluck('id'));

        $rows = $query->toBase()
            ->select('pipeline_stage_id', 'currency')
            ->selectRaw(sprintf('SUM(%s) as stage_total', $query->getQuery()->getGrammar()->wrap('amount')))
            ->groupBy('pipeline_stage_id', 'currency')
            ->get();

        $empty = array_fill_keys($stages->pluck('id')->all(), 0);
        $series = [];

        foreach ($rows as $row) {
            $currency = CurrencyTotals::code($row->currency);
            $series[$currency] ??= $empty;
            $series[$currency][$row->pipeline_stage_id] += (int) $row->stage_total;
        }

        $series = CurrencyTotals::series($series, $empty);
        $showCurrency = CurrencyTotals::hasOther(array_keys($series));
        $datasets = [];

        foreach (array_keys($series) as $index => $currency) {
            $datasets[] = [
                'label' => __('laravel-crm-filament::labels.dashboard.pipeline_value') . ($showCurrency ? ' (' . $currency . ')' : ''),
                'data' => CurrencyTotals::chartAmounts($series[$currency]),
                'backgroundColor' => self::CURRENCY_COLORS[$index % count(self::CURRENCY_COLORS)],
            ];
        }

        return [
            'datasets' => $datasets,
            'labels' => $stages->pluck('name')->all(),
        ];
    }

    protected function getOptions(): array
    {
        return [
            'indexAxis' => 'y',
        ];
    }
}
