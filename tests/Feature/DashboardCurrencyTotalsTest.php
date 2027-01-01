<?php

use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Str;
use VentureDrake\LaravelCrm\Models\Deal;
use VentureDrake\LaravelCrm\Models\Invoice;
use VentureDrake\LaravelCrm\Models\Order;
use VentureDrake\LaravelCrm\Models\Pipeline;
use VentureDrake\LaravelCrm\Models\PipelineStage;
use VentureDrake\LaravelCrm\Models\Setting;
use VentureDrake\LaravelCrmFilament\Support\CurrencyTotals;
use VentureDrake\LaravelCrmFilament\Widgets\CrmStatsOverview;
use VentureDrake\LaravelCrmFilament\Widgets\DealsPipelineValueChart;
use VentureDrake\LaravelCrmFilament\Widgets\DealsValueStat;
use VentureDrake\LaravelCrmFilament\Widgets\MonthlyRevenueChart;

use function Pest\Livewire\livewire;

/**
 * Core 2.8.0 (#176): the CRM has no exchange rates, so the dashboard shows
 * one amount per currency instead of adding them together.
 */
beforeEach(function () {
    actingAsCrmAdmin();
    totalsSetCrmCurrency('EUR');
});

function totalsSetCrmCurrency(string $currency): void
{
    Setting::updateOrCreate(['name' => 'currency'], ['external_id' => (string) Str::uuid(), 'value' => $currency]);
    app('laravel-crm.settings')->forgetCache();
}

function totalsInvoice(?string $currency, float $total, ?float $due, bool $paid = false): Invoice
{
    return tap(Invoice::create([
        'external_id' => (string) Str::uuid(), 'currency' => $currency, 'total' => $total,
        'issue_date' => now(), 'due_date' => now()->addWeek(),
        'fully_paid_at' => $paid ? now()->subHour() : null,
    ]), fn (Invoice $invoice) => Invoice::query()->whereKey($invoice->getKey())->toBase()->update(['amount_due' => $due === null ? null : $due * 100]));
}

function totalsDeal(?string $currency, float $amount, array $attributes = []): Deal
{
    return Deal::create(['external_id' => (string) Str::uuid(), 'title' => 'Deal', 'currency' => $currency, 'amount' => $amount, ...$attributes]);
}

function totalsStat(string $widget, string $label)
{
    return collect((new ReflectionMethod($widget, 'getStats'))->invoke(new $widget))
        ->first(fn ($stat): bool => $stat->getLabel() === __("laravel-crm-filament::labels.dashboard.{$label}"));
}

function totalsDatasets(string $widget): array
{
    return collect((new ReflectionMethod($widget, 'getData'))->invoke(new $widget)['datasets'])
        ->mapWithKeys(fn (array $dataset): array => [$dataset['label'] => $dataset])
        ->all();
}

it('sums per currency, the CRM currency first and a blank one counted as it', function () {
    totalsDeal('USD', 10);
    totalsDeal('AUD', 20);
    totalsDeal('EUR', 30);
    totalsDeal('', 5);
    totalsDeal('usd', 1);
    totalsDeal('GBP', 0);

    expect(CurrencyTotals::sum(Deal::query(), 'amount'))->toBe(['EUR' => 3500, 'AUD' => 2000, 'USD' => 1100]);
});

it('is zero in the CRM currency when there is nothing to sum', function () {
    expect(CurrencyTotals::sum(Deal::query(), 'amount'))->toBe(['EUR' => 0])
        ->and(totalsStat(CrmStatsOverview::class, 'pipeline_value')->getValue())->toBe('€0.00');
});

it('shows one invoice amount per currency, counting only what is owed', function () {
    totalsInvoice('EUR', 100, 100);
    totalsInvoice('EUR', 100, -40);
    totalsInvoice('JPY', 5000, 5000);
    totalsInvoice('USD', 70, 0, paid: true);

    $outstanding = totalsStat(DealsValueStat::class, 'outstanding_invoices');
    expect($outstanding->getValue())->toBeInstanceOf(Htmlable::class)
        ->and($outstanding->getValue()->toHtml())->toBe('€100.00<br>¥5,000')
        ->and(totalsStat(DealsValueStat::class, 'invoices_paid')->getValue())->toBe('$70.00');

    livewire(DealsValueStat::class)->assertSeeHtml('€100.00<br>¥5,000');
});

it('shows one deal amount per currency', function () {
    totalsDeal('EUR', 10);
    totalsDeal('USD', 20);
    totalsDeal('EUR', 30, ['closed_status' => 'won', 'closed_at' => now()->subHour()]);
    totalsDeal('USD', 40, ['closed_status' => 'won', 'closed_at' => now()->subHour()]);

    expect(totalsStat(CrmStatsOverview::class, 'pipeline_value')->getValue()->toHtml())->toBe('€10.00<br>$20.00')
        ->and(totalsStat(CrmStatsOverview::class, 'deals_won')->getDescription()->toHtml())->toBe('€30.00<br>$40.00');

    livewire(CrmStatsOverview::class)->assertSeeHtml('€30.00<br>$40.00');
});

it('escapes a currency that is not a known code', function () {
    expect(CurrencyTotals::display(['EUR' => 100, '<B>' => 200])->toHtml())->toBe('€1.00<br>2.00 &lt;B&gt;');
});

it('draws a revenue line per currency, named only when one is not the CRM currency', function () {
    totalsInvoice('EUR', 100, 0, paid: true);
    Order::create(['external_id' => (string) Str::uuid(), 'currency' => 'EUR', 'total' => 50]);

    $paid = __('laravel-crm-filament::labels.dashboard.paid_invoices');
    $orders = __('laravel-crm-filament::labels.dashboard.orders');
    expect(array_keys(totalsDatasets(MonthlyRevenueChart::class)))->toBe([$paid, $orders]);

    Order::create(['external_id' => (string) Str::uuid(), 'currency' => 'JPY', 'total' => 900]);

    $datasets = totalsDatasets(MonthlyRevenueChart::class);
    expect(array_map(fn (array $dataset): float => array_sum($dataset['data']), $datasets))->toBe([
        "{$paid} (EUR)" => 100.0, "{$orders} (EUR)" => 50.0, "{$orders} (JPY)" => 900.0,
    ])
        ->and($datasets["{$orders} (EUR)"])->not->toHaveKey('borderDash')
        ->and($datasets["{$orders} (JPY)"]['borderDash'])->toBe([6, 4]);
});

it('draws pipeline bars per currency', function () {
    $pipeline = Pipeline::create(['external_id' => (string) Str::uuid(), 'name' => 'Deals', 'model' => Deal::class]);
    $stage = PipelineStage::create(['external_id' => (string) Str::uuid(), 'name' => 'New', 'pipeline_id' => $pipeline->id, 'order' => 1]);
    $label = __('laravel-crm-filament::labels.dashboard.pipeline_value');

    totalsDeal('EUR', 10, ['pipeline_stage_id' => $stage->id]);
    expect(array_keys(totalsDatasets(DealsPipelineValueChart::class)))->toBe([$label]);

    totalsDeal('USD', 20, ['pipeline_stage_id' => $stage->id]);
    $datasets = totalsDatasets(DealsPipelineValueChart::class);

    expect(array_keys($datasets))->toBe(["{$label} (EUR)", "{$label} (USD)"])
        ->and($datasets["{$label} (EUR)"]['data'])->toBe([10.0])
        ->and($datasets["{$label} (USD)"]['data'])->toBe([20.0])
        ->and($datasets["{$label} (EUR)"]['backgroundColor'])->not->toBe($datasets["{$label} (USD)"]['backgroundColor']);
});
