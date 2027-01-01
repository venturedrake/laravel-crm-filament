<?php

use Illuminate\Support\Str;
use VentureDrake\LaravelCrm\Http\Rules\CurrencyPrecision;
use VentureDrake\LaravelCrm\Models\Invoice;
use VentureDrake\LaravelCrm\Models\Product;
use VentureDrake\LaravelCrm\Models\Setting;
use VentureDrake\LaravelCrmFilament\Resources\Invoices\Pages\EditInvoice;
use VentureDrake\LaravelCrmFilament\Resources\Products\Pages\CreateProduct;
use VentureDrake\LaravelCrmFilament\Resources\Quotes\Pages\CreateQuote;

use function Pest\Livewire\livewire;

/**
 * Core 2.8.0 (#179): amounts are kept to 2 decimals, so a third one of a
 * dinar is refused where an amount is not a document's unit price. A fraction
 * of a yen is allowed there.
 */
beforeEach(function () {
    actingAsCrmAdmin();
});

it('refuses a product or variation price that cannot be stored', function () {
    $message = CurrencyPrecision::message('KWD');
    $page = livewire(CreateProduct::class)->fillForm([
        'name' => 'Widget', 'currency' => 'KWD', 'unit_price' => 3.456,
        'variations' => ['a' => ['name' => 'Large', 'unit_price' => 4.567]],
    ]);

    $page->call('create')->assertHasFormErrors(['unit_price' => $message, 'variations.a.unit_price' => $message]);
    expect(Product::query()->count())->toBe(0);

    // The variations are priced in the product's currency.
    $page->set('data.currency', 'JPY')->set('data.unit_price', 3.5)->set('data.variations.a.unit_price', 4.5)
        ->call('create')
        ->assertHasNoFormErrors();
    expect(Product::query()->count())->toBe(1);
});

it('refuses a payment that cannot be stored', function () {
    $invoice = Invoice::create([
        'external_id' => (string) Str::uuid(), 'currency' => 'KWD', 'issue_date' => now(), 'due_date' => now()->addWeek(),
        'subtotal' => 10, 'tax' => 0, 'total' => 10,
    ])->fresh();

    livewire(EditInvoice::class, ['record' => $invoice->external_id])
        ->callAction('markPaid', ['amount' => 3.456, 'paid_at' => '2026-05-27'])
        ->assertHasActionErrors(['amount' => CurrencyPrecision::message('KWD')])
        ->setActionData(['amount' => 3.45])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    expect((int) $invoice->fresh()->getRawOriginal('amount_paid'))->toBe(345);
});

it('refuses a price on the line item create-product modal that cannot be stored', function () {
    foreach (['dynamic_products' => '1', 'currency' => 'KWD'] as $name => $value) {
        Setting::updateOrCreate(['name' => $name], ['external_id' => (string) Str::uuid(), 'value' => $value]);
    }
    app('laravel-crm.settings')->forgetCache();

    $page = livewire(CreateQuote::class)->fillForm(['products' => [['quantity' => 1]]]);
    $row = array_key_first($page->get('data.products'));

    $page->mountFormComponentAction("products.{$row}.id", 'createOption')
        ->setFormComponentActionData(['name' => 'Widget', 'unit_price' => 3.456])
        ->callMountedFormComponentAction()
        ->assertHasFormComponentActionErrors(['unit_price' => CurrencyPrecision::message('KWD')]);
    expect(Product::query()->count())->toBe(0);
});
