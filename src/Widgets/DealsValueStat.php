<?php

namespace VentureDrake\LaravelCrmFilament\Widgets;

use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use VentureDrake\LaravelCrm\Models\Invoice;
use VentureDrake\LaravelCrm\Models\Order;
use VentureDrake\LaravelCrm\Models\Quote;
use VentureDrake\LaravelCrm\Support\Modules;
use VentureDrake\LaravelCrmFilament\LaravelCrmPlugin;
use VentureDrake\LaravelCrmFilament\Support\CurrencyTotals;

class DealsValueStat extends StatsOverviewWidget
{
    protected static ?int $sort = 2;

    protected ?string $heading = null;

    public function getHeading(): ?string
    {
        return __('laravel-crm-filament::labels.dashboard.heading_finance')
            . ' ' . __('laravel-crm-filament::labels.dashboard.heading_period_suffix', [
                'period' => __('laravel-crm-filament::labels.sales.last_30_days'),
            ]);
    }

    protected function getColumns(): int
    {
        return 4;
    }

    protected function getStats(): array
    {
        $stats = [];
        $windowStart = now()->subDays(30)->startOfDay();
        $windowEnd = now();

        if ($this->moduleEnabled('invoices')) {
            // Only what is still owed: an overpaid invoice does not take its
            // credit off what the others owe.
            $outstanding = CurrencyTotals::sum(
                Invoice::query()->whereNull('fully_paid_at')->where('amount_due', '>', 0),
                'amount_due',
            );
            $unpaidCount = Invoice::query()->whereNull('fully_paid_at')->count();

            $stats[] = Stat::make(
                __('laravel-crm-filament::labels.dashboard.outstanding_invoices'),
                CurrencyTotals::display($outstanding),
            )->description(__('laravel-crm-filament::labels.dashboard.unpaid_count', ['count' => $unpaidCount]))
                ->color('warning');

            $paid = CurrencyTotals::sum(
                Invoice::query()->whereBetween('fully_paid_at', [$windowStart, $windowEnd]),
                'total',
            );
            $paidCount = Invoice::query()
                ->whereBetween('fully_paid_at', [$windowStart, $windowEnd])
                ->count();

            $stats[] = Stat::make(
                __('laravel-crm-filament::labels.dashboard.invoices_paid'),
                CurrencyTotals::display($paid),
            )->description(__('laravel-crm-filament::labels.dashboard.paid_count', ['count' => $paidCount]))
                ->color('success');
        }

        if ($this->moduleEnabled('quotes')) {
            $quotesCount = Quote::query()
                ->whereBetween('created_at', [$windowStart, $windowEnd])
                ->count();

            $stats[] = Stat::make(
                __('laravel-crm-filament::labels.dashboard.quotes_created'),
                (string) $quotesCount,
            )->color('primary');
        }

        if ($this->moduleEnabled('orders')) {
            $ordersCount = Order::query()
                ->whereBetween('created_at', [$windowStart, $windowEnd])
                ->count();

            $stats[] = Stat::make(
                __('laravel-crm-filament::labels.dashboard.orders_created'),
                (string) $ordersCount,
            )->color('primary');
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
