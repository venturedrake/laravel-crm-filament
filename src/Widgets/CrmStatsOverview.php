<?php

namespace VentureDrake\LaravelCrmFilament\Widgets;

use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use VentureDrake\LaravelCrm\Models\Deal;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Support\Modules;
use VentureDrake\LaravelCrmFilament\LaravelCrmPlugin;
use VentureDrake\LaravelCrmFilament\Support\CurrencyTotals;

class CrmStatsOverview extends StatsOverviewWidget
{
    protected static ?int $sort = 1;

    protected ?string $heading = null;

    public function getHeading(): ?string
    {
        return __('laravel-crm-filament::labels.dashboard.heading_sales')
            . ' ' . __('laravel-crm-filament::labels.dashboard.heading_period_suffix', [
                'period' => __('laravel-crm-filament::labels.sales.last_30_days'),
            ]);
    }

    protected function getColumns(): int
    {
        return 3;
    }

    protected function getStats(): array
    {
        $stats = [];
        $windowStart = now()->subDays(30)->startOfDay();
        $windowEnd = now();

        if ($this->moduleEnabled('leads')) {
            $newLeads = Lead::query()
                ->whereBetween('created_at', [$windowStart, $windowEnd])
                ->count();

            $converted = Lead::query()
                ->whereBetween('created_at', [$windowStart, $windowEnd])
                ->whereNotNull('converted_at')
                ->count();

            $rate = $newLeads > 0 ? (int) round(($converted / $newLeads) * 100) : 0;

            $stats[] = Stat::make(
                __('laravel-crm-filament::labels.dashboard.new_leads'),
                (string) $newLeads,
            )->description(__('laravel-crm-filament::labels.dashboard.convert_rate', ['rate' => $rate]))
                ->color('primary');
        }

        if ($this->moduleEnabled('deals')) {
            $pipelineValue = CurrencyTotals::sum(Deal::query()->whereNull('closed_at'), 'amount');
            $openDealsCount = Deal::query()->whereNull('closed_at')->count();

            $stats[] = Stat::make(
                __('laravel-crm-filament::labels.dashboard.pipeline_value'),
                CurrencyTotals::display($pipelineValue),
            )->description(__('laravel-crm-filament::labels.dashboard.open_deals_count', ['count' => $openDealsCount]))
                ->color('warning');

            $wonCount = Deal::query()
                ->where('closed_status', 'won')
                ->whereBetween('closed_at', [$windowStart, $windowEnd])
                ->count();

            $wonValue = CurrencyTotals::sum(
                Deal::query()
                    ->where('closed_status', 'won')
                    ->whereBetween('closed_at', [$windowStart, $windowEnd]),
                'amount',
            );

            $stats[] = Stat::make(
                __('laravel-crm-filament::labels.dashboard.deals_won'),
                (string) $wonCount,
            )->description(CurrencyTotals::display($wonValue))
                ->color('success');
        }

        return $stats;
    }

    protected function moduleEnabled(string $module): bool
    {
        try {
            return LaravelCrmPlugin::get()->isModuleEnabled($module);
        } catch (\Throwable $e) {
            return Modules::enabled($module);
        }
    }
}
