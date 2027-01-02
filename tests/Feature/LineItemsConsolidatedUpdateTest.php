<?php

use Illuminate\Support\Str;
use VentureDrake\LaravelCrm\Models\Product;
use VentureDrake\LaravelCrm\Models\ProductPrice;
use VentureDrake\LaravelCrm\Models\Quote;
use VentureDrake\LaravelCrm\Models\Setting;
use VentureDrake\LaravelCrm\Models\TaxRate;
use VentureDrake\LaravelCrmFilament\Resources\Deals\Pages\CreateDeal;
use VentureDrake\LaravelCrmFilament\Resources\Invoices\Pages\EditInvoice;
use VentureDrake\LaravelCrmFilament\Resources\Quotes\Pages\CreateQuote;
use VentureDrake\LaravelCrmFilament\Resources\Quotes\Pages\EditQuote;

use function Pest\Livewire\livewire;

/**
 * Issue #13: two line quantities edited within the 500 ms debounce left the
 * line amounts, the tax and the total at their old values.
 *
 * When every row of the repeater has changed, Livewire 4 sends the rows as one
 * `data.products` update instead of one update per field, and Filament then
 * runs the repeater's hooks but not the fields'. `update(updates: [...])`
 * sends that payload as the browser does; `set()` with an array would send
 * one request per key.
 */
beforeEach(function () {
    actingAsCrmAdmin();
});

/**
 * Send the rows as Livewire does once every row has changed: whole, in one
 * update.
 *
 * @param  array<int, array<string, mixed>>  $changes  by row position
 */
function updateEveryRow($component, array $changes): void
{
    $rows = $component->get('data.products');

    foreach (array_keys($rows) as $position => $key) {
        $rows[$key] = [...$rows[$key], ...$changes[$position]];
    }

    // Through JSON, as from a browser: a price of 10.0 reaches the server as
    // the integer 10, both in the update and in the state it held before.
    $component->update(updates: ['data.products' => json_decode(json_encode($rows), true)]);
}

/**
 * @return array<int, mixed>
 */
function rowValues($component, string $field): array
{
    return array_column($component->get('data.products'), $field);
}

function assertReducedInvoiceTotals($component): void
{
    expect(rowValues($component, 'quantity'))->toBe(['1.125', '0.333'])
        ->and(rowValues($component, 'amount'))->toBe([28.07, 2.45])
        ->and(rowValues($component, 'tax_amount'))->toBe([2.81, 0.25])
        ->and($component->get('data.sub_total'))->toBe(30.52)
        ->and($component->get('data.tax'))->toBe(3.06)
        ->and($component->get('data.total'))->toBe(33.58);
}

it('recalculates an invoice when both quantities arrive as one update', function () {
    $invoice = twoLineInvoice();
    $component = livewire(EditInvoice::class, ['record' => $invoice->external_id]);

    expect(array_map(floatval(...), rowValues($component, 'amount')))->toBe([65.49, 15.93])
        ->and((float) $component->get('data.total'))->toBe(89.56);

    updateEveryRow($component, [['quantity' => '1.125'], ['quantity' => '0.333']]);

    assertReducedInvoiceTotals($component);

    // A refused save leaves them as they are.
    $component
        ->set('data.due_date', '2026-12-01')
        ->call('save')
        ->assertHasFormErrors(['due_date']);

    assertReducedInvoiceTotals($component);

    $component
        ->set('data.due_date', '2027-02-01')
        ->call('save')
        ->assertHasNoFormErrors();

    $invoice->refresh();

    expect((int) $invoice->getRawOriginal('total'))->toBe(3358)
        ->and((int) $invoice->getRawOriginal('tax'))->toBe(306)
        ->and($invoice->invoiceLines()->orderBy('order')->get()->map(fn ($line) => (int) $line->getRawOriginal('amount'))->all())->toBe([2807, 245]);
});

it('ends with the same form as the edits sent one at a time', function () {
    $invoice = twoLineInvoice();

    $together = livewire(EditInvoice::class, ['record' => $invoice->external_id]);
    updateEveryRow($together, [['quantity' => '1.125'], ['quantity' => '0.333']]);

    $separate = livewire(EditInvoice::class, ['record' => $invoice->external_id]);
    [$first, $second] = array_keys($separate->get('data.products'));
    $separate
        ->set("data.products.{$first}.quantity", '1.125')
        ->set("data.products.{$second}.quantity", '0.333');

    expect(array_values($together->get('data.products')))->toBe(array_values($separate->get('data.products')))
        ->and($together->get('data.sub_total'))->toBe($separate->get('data.sub_total'))
        ->and($together->get('data.tax'))->toBe($separate->get('data.tax'))
        ->and($together->get('data.total'))->toBe($separate->get('data.total'));
});

it('still caps each quantity at what is left on its order line', function () {
    $component = livewire(EditInvoice::class, ['record' => twoLineInvoice()->external_id]);

    updateEveryRow($component, [['quantity' => '5'], ['quantity' => '1']]);

    expect(array_map(floatval(...), rowValues($component, 'quantity')))->toBe([2.625, 1.0])
        ->and(rowValues($component, 'amount'))->toBe([65.49, 7.35])
        ->and($component->get('data.total'))->toBe(80.13);
});

it('keeps a custom saved amount on a row where only the comments changed', function () {
    Setting::create(['external_id' => (string) Str::uuid(), 'name' => 'currency', 'value' => 'USD']);
    $product = Product::create(['external_id' => (string) Str::uuid(), 'name' => 'Widget', 'active' => true]);

    // 2 x 10.00 sold at 15.00. tax_amount is stored as given, in cents.
    $quote = Quote::create(['external_id' => (string) Str::uuid(), 'title' => 'Widgets', 'currency' => 'USD']);
    foreach ([1, 2] as $order) {
        $quote->quoteProducts()->create([
            'product_id' => $product->id,
            'quantity' => 2,
            'price' => 10,
            'amount' => 15,
            'tax_amount' => 0,
            'currency' => 'USD',
            'order' => $order,
        ]);
    }

    $component = livewire(EditQuote::class, ['record' => $quote->external_id]);
    updateEveryRow($component, [['comments' => 'Discounted'], ['comments' => 'Discounted too']]);

    expect(array_map(floatval(...), rowValues($component, 'amount')))->toBe([15.0, 15.0]);

    // The quantity of one row reprices that row only.
    updateEveryRow($component, [['comments' => 'Still discounted'], ['quantity' => '3']]);

    expect(array_map(floatval(...), rowValues($component, 'amount')))->toBe([15.0, 30.0])
        ->and($component->get('data.total'))->toBe(45.0);
});

describe('two products picked together', function () {
    beforeEach(function () {
        Setting::create(['external_id' => (string) Str::uuid(), 'name' => 'currency', 'value' => 'USD']);
        TaxRate::create(['external_id' => (string) Str::uuid(), 'name' => 'GST', 'rate' => 10, 'default' => true]);

        $this->widget = Product::create(['external_id' => (string) Str::uuid(), 'name' => 'Widget', 'active' => true]);
        ProductPrice::create(['product_id' => $this->widget->id, 'unit_price' => 15, 'currency' => 'USD']);

        $this->gadget = Product::create(['external_id' => (string) Str::uuid(), 'name' => 'Gadget', 'active' => true]);
        ProductPrice::create(['product_id' => $this->gadget->id, 'unit_price' => 30, 'currency' => 'USD']);

        // Rows as the form's Add button makes them.
        $this->blank = fn (string $priceField): array => [
            'price_typed' => null,
            'id' => null,
            'product_variation_id' => null,
            $priceField => null,
            'quantity' => 1,
            'amount' => null,
            'comments' => null,
        ];
    });

    it('fills in both prices and totals them', function () {
        $component = livewire(CreateQuote::class)
            ->fillForm(['title' => 'Widgets', 'currency' => 'USD'])
            ->set('data.products', ['row1' => ($this->blank)('unit_price'), 'row2' => ($this->blank)('unit_price')]);

        updateEveryRow($component, [['id' => $this->widget->id], ['id' => $this->gadget->id, 'quantity' => '2']]);

        expect(rowValues($component, 'unit_price'))->toBe([15.0, 30.0])
            ->and(rowValues($component, 'amount'))->toBe([15.0, 60.0])
            ->and($component->get('data.sub_total'))->toBe(75.0)
            ->and($component->get('data.tax'))->toBe(7.5)
            ->and($component->get('data.total'))->toBe(82.5);
    });

    it('keeps a price typed on one of them', function () {
        $component = livewire(CreateQuote::class)
            ->fillForm(['title' => 'Widgets', 'currency' => 'USD'])
            ->set('data.products', ['row1' => ($this->blank)('unit_price'), 'row2' => ($this->blank)('unit_price')]);

        updateEveryRow($component, [
            ['id' => $this->widget->id, 'unit_price' => '17.50', 'price_typed' => 'tok-1'],
            ['id' => $this->gadget->id],
        ]);

        expect(rowValues($component, 'unit_price'))->toBe(['17.50', 30.0])
            ->and(rowValues($component, 'amount'))->toBe([17.5, 30.0])
            ->and($component->get('data.total'))->toBe(52.25);
    });

    it('recalculates a deal, which has no totals to update', function () {
        $component = livewire(CreateDeal::class)
            ->set('data.products', ['row1' => ($this->blank)('price'), 'row2' => ($this->blank)('price')]);

        updateEveryRow($component, [['id' => $this->widget->id], ['id' => $this->gadget->id, 'quantity' => '2']]);

        expect(rowValues($component, 'price'))->toBe([15.0, 30.0])
            ->and(rowValues($component, 'amount'))->toBe([15.0, 60.0])
            ->and($component->get('data'))->not->toHaveKeys(['sub_total', 'tax', 'total']);
    });
});
