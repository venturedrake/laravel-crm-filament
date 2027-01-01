<?php

use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Str;
use VentureDrake\LaravelCrm\Models\Deal;
use VentureDrake\LaravelCrm\Models\Invoice;
use VentureDrake\LaravelCrm\Models\Order;
use VentureDrake\LaravelCrm\Models\Product;
use VentureDrake\LaravelCrm\Models\PurchaseOrder;
use VentureDrake\LaravelCrm\Models\Quote;
use VentureDrake\LaravelCrm\Models\Setting;
use VentureDrake\LaravelCrm\Models\TaxRate;
use VentureDrake\LaravelCrm\Services\InvoiceService;
use VentureDrake\LaravelCrm\Services\OrderService;
use VentureDrake\LaravelCrm\Services\PurchaseOrderService;
use VentureDrake\LaravelCrmFilament\Resources\Deals\Pages\CreateDeal;
use VentureDrake\LaravelCrmFilament\Resources\Deals\Pages\EditDeal;
use VentureDrake\LaravelCrmFilament\Resources\Invoices\Pages\CreateInvoice;
use VentureDrake\LaravelCrmFilament\Resources\Invoices\Pages\EditInvoice;
use VentureDrake\LaravelCrmFilament\Resources\Orders\OrderResource;
use VentureDrake\LaravelCrmFilament\Resources\Orders\Pages\CreateOrder;
use VentureDrake\LaravelCrmFilament\Resources\Orders\Pages\EditOrder;
use VentureDrake\LaravelCrmFilament\Resources\Orders\Pages\ViewOrder;
use VentureDrake\LaravelCrmFilament\Resources\PurchaseOrders\Pages\CreatePurchaseOrder;
use VentureDrake\LaravelCrmFilament\Resources\PurchaseOrders\Pages\EditPurchaseOrder;
use VentureDrake\LaravelCrmFilament\Resources\Quotes\Pages\CreateQuote;
use VentureDrake\LaravelCrmFilament\Resources\Quotes\Pages\EditQuote;
use VentureDrake\LaravelCrmFilament\Resources\Quotes\Pages\ListQuotes;
use VentureDrake\LaravelCrmFilament\Resources\Quotes\Pages\ViewQuote;
use VentureDrake\LaravelCrmFilament\Support\FormPayload;
use VentureDrake\LaravelCrmFilament\Support\OrderDrawdownPrefill;

use function Pest\Livewire\livewire;

/**
 * A yen document is saved in whole yen, at the totals its form shows - also
 * when a line was saved with a fraction of a yen before core 2.7.9, or was
 * priced before the currency was changed. Tax is 10% throughout.
 */
beforeEach(function () {
    actingAsCrmAdmin();

    Setting::updateOrCreate(['name' => 'currency'], ['external_id' => (string) Str::uuid(), 'value' => 'USD']);
    app('laravel-crm.settings')->forgetCache();

    TaxRate::create(['external_id' => (string) Str::uuid(), 'name' => 'Default', 'rate' => 10, 'default' => 1]);

    $this->product = Product::create(['external_id' => (string) Str::uuid(), 'name' => 'Widget', 'active' => true]);
});

/** A document with $lines lines of 1 x 100.50, as saved before core 2.7.9. */
function yenSaveOlderDocument(string $model, string $relation, int $lines = 2, array $line = []): Quote | Order | Invoice | PurchaseOrder
{
    $document = $model::create([
        'external_id' => (string) Str::uuid(),
        'currency' => 'JPY',
        'subtotal' => 100.5 * $lines,
        'tax' => 10.05 * $lines,
        'total' => 110.55 * $lines,
        ...match ($model) {
            Quote::class => ['title' => 'Older quote'],
            Order::class => [],
            Invoice::class => ['issue_date' => now(), 'due_date' => now()->addWeek()],
            PurchaseOrder::class => ['issue_date' => now(), 'delivery_date' => now()->addWeek(), 'delivery_type' => 'pickup'],
        },
    ]);

    foreach (range(1, $lines) as $order) {
        $document->{$relation}()->create([
            'external_id' => (string) Str::uuid(),
            'product_id' => test()->product->id,
            'quantity' => 1,
            'price' => 100.5,
            'amount' => 100.5,
            'currency' => 'JPY',
            'order' => $order,
            ...$line,
        ]);
    }

    return $document->fresh();
}

/** @return array<int, float> subtotal, tax and total as stored, in units */
function yenSaveStoredTotals($document): array
{
    $document = $document->fresh();

    return array_map(fn (string $column): float => $document->getRawOriginal($column) / 100, ['subtotal', 'tax', 'total']);
}

/** @return array<int, float> subtotal, tax and total on the form */
function yenSaveShownTotals($component): array
{
    return array_map(fn (string $field): float => (float) $component->get("data.{$field}"), ['sub_total', 'tax', 'total']);
}

function yenSaveOrderPayload(Quote $quote): array
{
    $page = (new ReflectionClass(ViewQuote::class))->newInstanceWithoutConstructor();

    return (new ReflectionMethod(ViewQuote::class, 'buildOrderPayloadFromQuote'))->invoke($page, $quote->fresh());
}

/** A create form with one 333 x 2.5 line, priced in dollars. */
function yenSaveDollarForm(string $page, string $priceField = 'unit_price', array $fields = [])
{
    $component = livewire($page)->fillForm([
        'currency' => 'USD',
        'products' => [['id' => test()->product->id, 'quantity' => 1, $priceField => 0]],
        ...$fields,
    ]);
    $row = 'data.products.' . array_key_first($component->get('data.products'));

    return [$component->set("{$row}.{$priceField}", 333)->set("{$row}.quantity", 2.5), $row];
}

it('saves the totals the form shows when one line of an older yen document is edited', function (string $model, string $relation, string $page, int $amount) {
    $document = yenSaveOlderDocument($model, $relation);
    $component = livewire($page, ['record' => $document->external_id]);

    $component->set('data.products.' . array_key_first($component->get('data.products')) . '.quantity', 2);
    $totals = [$amount + 101.0, 30.0, $amount + 131.0];
    expect(yenSaveShownTotals($component))->toBe($totals);

    $component->call('save')->assertHasNoFormErrors();

    expect(yenSaveStoredTotals($document))->toBe($totals)
        ->and($document->{$relation}()->orderBy('order')->get()->map(fn ($line): int => (int) $line->getRawOriginal('amount'))->all())->toBe([$amount * 100, 10100]);
})->with([
    // The unit price opens at 101 yen, so 2 x 101.
    'quote' => [Quote::class, 'quoteProducts', EditQuote::class, 202],
    'order' => [Order::class, 'orderProducts', EditOrder::class, 202],
    'invoice' => [Invoice::class, 'invoiceLines', EditInvoice::class, 202],
    'purchase order' => [PurchaseOrder::class, 'purchaseOrderLines', EditPurchaseOrder::class, 202],
]);

it('shows the tax and the invoice amount an older untouched line is saved with', function (string $model, string $relation, string $page, array $line, array $totals) {
    $document = yenSaveOlderDocument($model, $relation, 2, $line);
    $component = livewire($page, ['record' => $document->external_id]);

    // Priced again at the quantity it has, so only the totals are summed anew.
    $component->set('data.products.' . array_key_first($component->get('data.products')) . '.unit_price', 100);
    expect(yenSaveShownTotals($component))->toBe($totals);

    $component->call('save')->assertHasNoFormErrors();
    expect(yenSaveStoredTotals($document))->toBe($totals);
})->with([
    // 104.50 is saved as 105 with 10.5 tax, billed as 11 - not the 10.45 stored.
    'quote' => [Quote::class, 'quoteProducts', EditQuote::class, ['price' => 104.5, 'amount' => 104.5, 'tax_amount' => 1045], [205.0, 21.0, 226.0]],
    // An invoice line is priced from its rounded unit price: 101 x 2.
    'invoice' => [Invoice::class, 'invoiceLines', EditInvoice::class, ['quantity' => 2, 'amount' => 201, 'tax_amount' => 20.1], [402.0, 40.0, 442.0]],
]);

it('reprices the lines when the currency changes, and saves what it shows', function (string $model, string $page, array $fields) {
    [$component, $row] = yenSaveDollarForm($page, fields: $fields);
    expect(yenSaveShownTotals($component))->toBe([832.5, 83.25, 915.75]);

    $component->set('data.currency', 'JPY');
    expect(yenSaveShownTotals($component))->toBe([833.0, 83.0, 916.0])
        ->and((float) $component->get("{$row}.amount"))->toBe(833.0)
        ->and((float) $component->get("{$row}.tax_amount"))->toBe(83.0);

    // Picked by mistake: changing it back loses nothing.
    $component->set('data.currency', 'USD');
    expect(yenSaveShownTotals($component))->toBe([832.5, 83.25, 915.75]);

    $component->set('data.currency', 'JPY')->call('create')->assertHasNoFormErrors();
    expect(yenSaveStoredTotals($model::query()->latest('id')->firstOrFail()))->toBe([833.0, 83.0, 916.0]);
})->with([
    'quote' => [Quote::class, CreateQuote::class, ['title' => 'Yen quote']],
    'order' => [Order::class, CreateOrder::class, []],
    'invoice' => [Invoice::class, CreateInvoice::class, []],
    'purchase order' => [PurchaseOrder::class, CreatePurchaseOrder::class, []],
]);

it('reprices a deal line when the currency changes', function () {
    [$component, $row] = yenSaveDollarForm(CreateDeal::class, 'price', ['title' => 'Yen deal']);

    $component->set('data.currency', 'JPY');
    expect((float) $component->get("{$row}.amount"))->toBe(833.0)
        ->and($component->get('data'))->not->toHaveKeys(['sub_total', 'tax', 'total']);

    $component->call('create')->assertHasNoFormErrors();
    expect((int) Deal::query()->latest('id')->firstOrFail()->dealProducts()->first()->getRawOriginal('amount'))->toBe(83300);
});

it('leaves the lines alone between currencies that round alike', function () {
    [$component, $row] = yenSaveDollarForm(CreateQuote::class, fields: ['title' => 'Euro quote']);

    // An amount that is not price x quantity shows whether it was repriced.
    $component->set("{$row}.amount", 800)->set('data.currency', 'EUR');

    expect((float) $component->get("{$row}.amount"))->toBe(800.0);
});

it('rounds posted line amounts only in a currency that needs it', function (?string $currency, float $amount) {
    $payload = FormPayload::document(['currency' => $currency, 'products' => [['amount' => 100.5], ['amount' => null], ['comments' => 'x']]]);

    expect($payload->products)->toEqual([['amount' => $amount], ['amount' => null], ['comments' => 'x']]);
})->with([['JPY', 101.0], ['USD', 100.5], ['KWD', 100.5], ['ZZZ', 100.5], [null, 100.5]]);

it('splits an older yen quote into orders that add up to it', function (float $price, float $quantity, float $first, array $amounts) {
    $quote = yenSaveOlderDocument(Quote::class, 'quoteProducts', 1, ['quantity' => $quantity, 'price' => $price, 'amount' => $price * $quantity]);
    $payload = yenSaveOrderPayload($quote);
    $payload['products'][0] = [...$payload['products'][0], 'quantity' => $first, 'amount' => $price * $first];
    $order = app(OrderService::class)->create(FormPayload::document($payload));

    expect([yenSaveStoredTotals($order)[0], yenSaveOrderPayload($quote)['products'][0]['amount']])->toEqual($amounts)
        ->and(array_sum($amounts))->toEqual($price * $quantity);
})->with([
    [0.5, 1000, 400, [200, 300]],
    [0.4, 1000, 400, [160, 240]],
    [100.5, 10, 4, [402, 603]],
]);

it('converts an older yen quote into an order in whole yen', function () {
    $quote = yenSaveOlderDocument(Quote::class, 'quoteProducts', 1);
    $quote->forceFill(['accepted_at' => now()])->save();

    (new ReflectionMethod(ViewQuote::class, 'quoteConvertToOrderAction'))->invoke(new ViewQuote)->record($quote)->call();

    $order = Order::where('quote_id', $quote->id)->firstOrFail();
    // The price stays the one that was agreed.
    expect(yenSaveStoredTotals($order))->toBe([101.0, 10.0, 111.0])
        ->and(yenSaveStoredLine($order, 'orderProducts'))->toEqual([100.5, 101]);
});

/** A dollar document with one line, its amount not the price x quantity. */
function yenSaveDollarDocument(string $model, string $relation, array $line, array $attributes = []): Quote | Order | PurchaseOrder
{
    $document = yenSaveOlderDocument($model, $relation, 1, ['currency' => 'USD', ...$line]);
    $document->update(['currency' => 'USD', ...$attributes]);
    // In cents, past the mutator only some of the line models have.
    $document->{$relation}()->toBase()->update(['tax_amount' => $line['amount'] * 10]);

    return $document->fresh();
}

it('keeps a line amount that is not price x quantity when the currency changes', function (string $model, string $relation, string $page, array $line, array $currencies, array $totals) {
    $document = yenSaveDollarDocument($model, $relation, $line, [
        'subtotal' => $line['amount'],
        'tax' => $line['amount'] / 10,
        'total' => $line['amount'] * 1.1,
    ]);
    $component = livewire($page, ['record' => $document->external_id]);

    foreach ($currencies as $currency) {
        $component->set('data.currency', $currency);
    }

    expect(yenSaveShownTotals($component))->toBe($totals);

    $component->call('save')->assertHasNoFormErrors();
    expect(yenSaveStoredTotals($document))->toBe($totals);
})->with([
    'quote' => [Quote::class, 'quoteProducts', EditQuote::class],
    'order' => [Order::class, 'orderProducts', EditOrder::class],
    'purchase order' => [PurchaseOrder::class, 'purchaseOrderLines', EditPurchaseOrder::class],
])->with([
    'discounted, to yen' => [['quantity' => 10, 'price' => 100, 'amount' => 900.5], ['JPY'], [901.0, 90.0, 991.0]],
    'discounted, to yen and back' => [['quantity' => 10, 'price' => 100, 'amount' => 900.5], ['JPY', 'USD'], [900.5, 90.05, 990.55]],
    // 10 x 20 yen is 200 as well, but the amount was never the price x quantity.
    'an amount the rounded price happens to match' => [['quantity' => 10, 'price' => 19.99, 'amount' => 200], ['JPY', 'USD'], [200.0, 20.0, 220.0]],
    'no unit price' => [['quantity' => 1, 'price' => null, 'amount' => 500], ['JPY'], [500.0, 50.0, 550.0]],
]);

it('keeps a discounted deal line when the currency changes', function () {
    $deal = Deal::create(['external_id' => (string) Str::uuid(), 'title' => 'Deal', 'currency' => 'USD', 'amount' => 900]);
    $deal->dealProducts()->create([
        'external_id' => (string) Str::uuid(),
        'product_id' => $this->product->id,
        'quantity' => 10,
        'price' => 100,
        'amount' => 900,
        'currency' => 'USD',
    ]);

    livewire(EditDeal::class, ['record' => $deal->fresh()->external_id])
        ->set('data.currency', 'JPY')
        ->set('data.currency', 'USD')
        ->call('save')
        ->assertHasNoFormErrors();

    expect((int) $deal->dealProducts()->first()->getRawOriginal('amount'))->toBe(90000);
});

it('keeps the document discount in the total when the currency changes', function () {
    $quote = yenSaveDollarDocument(Quote::class, 'quoteProducts', ['price' => 100, 'amount' => 100], [
        'subtotal' => 100, 'tax' => 10, 'discount' => 20, 'total' => 90,
    ]);

    $component = livewire(EditQuote::class, ['record' => $quote->external_id])->set('data.currency', 'JPY');
    expect(yenSaveShownTotals($component))->toBe([100.0, 10.0, 90.0]);

    $component->call('save')->assertHasNoFormErrors();
    expect(yenSaveStoredTotals($quote))->toBe([100.0, 10.0, 90.0]);
});

it('taxes a line on a deleted product at that product\'s rate, as the services do', function () {
    $rate = TaxRate::create(['external_id' => (string) Str::uuid(), 'name' => 'Higher', 'rate' => 20, 'default' => 0]);
    $quote = yenSaveOlderDocument(Quote::class, 'quoteProducts');
    $deleted = Product::create(['external_id' => (string) Str::uuid(), 'name' => 'Gone', 'tax_rate_id' => $rate->id]);
    $quote->quoteProducts()->where('order', 2)->first()->update(['product_id' => $deleted->id, 'tax_amount' => 2010]);
    $deleted->delete();

    $component = livewire(EditQuote::class, ['record' => $quote->external_id]);
    $component->set('data.products.' . array_key_first($component->get('data.products')) . '.quantity', 2);

    // 10% of 202 and 20% of 101.
    expect(yenSaveShownTotals($component))->toBe([303.0, 40.0, 343.0]);

    $component->call('save')->assertHasNoFormErrors();
    expect(yenSaveStoredTotals($quote))->toBe([303.0, 40.0, 343.0]);
});

it('shows what an invoice from an older yen order is saved with', function (float $quantity, float $amount, float $tax, array $edits, array $totals) {
    // The last of an order line bills exactly what is left, fraction and all.
    $order = yenSaveOlderDocument(Order::class, 'orderProducts', 4, [
        'quantity' => $quantity, 'price' => 333, 'amount' => $amount, 'tax_rate' => 10, 'tax_amount' => $tax * 100,
    ]);
    $invoice = app(InvoiceService::class)->create(FormPayload::wrap([
        'order_id' => $order->id,
        'currency' => 'JPY',
        'issue_date' => now(),
        'due_date' => now()->addWeek(),
        'products' => OrderDrawdownPrefill::invoiceProducts($order),
    ]));

    $component = livewire(EditInvoice::class, ['record' => $invoice->fresh()->external_id]);
    $row = 'data.products.' . array_key_first($component->get('data.products'));

    foreach ($edits as [$field, $value]) {
        $component->set("{$row}.{$field}", $value);
    }

    expect(yenSaveShownTotals($component))->toBe($totals);

    $component->call('save')->assertHasNoFormErrors();
    expect(yenSaveStoredTotals($invoice))->toBe($totals);
})->with([
    'one line repriced' => [1, 333, 33.3, [['unit_price', 400]], [1399.0, 139.9, 1538.9]],
    'fractional lines, one repriced' => [2.5, 832.5, 83.25, [['unit_price', 400]], [3497.5, 349.75, 3847.25]],
    'a quantity put back' => [2.5, 832.5, 83.25, [['quantity', 2], ['quantity', 2.5]], [3330.0, 333.0, 3663.0]],
]);

it('saves an older yen amount at the rounded unit price when the currency is changed and put back', function () {
    // Saved as 2 x 100.50; it opens as 2 x 101.
    $quote = yenSaveOlderDocument(Quote::class, 'quoteProducts', 1, ['quantity' => 2, 'amount' => 201, 'tax_amount' => 2010]);

    livewire(EditQuote::class, ['record' => $quote->external_id])
        ->set('data.currency', 'USD')
        ->set('data.currency', 'JPY')
        ->call('save')
        ->assertHasNoFormErrors();

    expect(yenSaveStoredTotals($quote))->toBe([202.0, 20.0, 222.0]);
});

it('prices a line typed in yen to the cent when the currency changes to dollars', function (string $model, string $page, array $fields) {
    [$component] = yenSaveDollarForm($page, fields: [...$fields, 'currency' => 'JPY']);
    expect(yenSaveShownTotals($component))->toBe([833.0, 83.0, 916.0]);

    $component->set('data.currency', 'USD');
    expect(yenSaveShownTotals($component))->toBe([832.5, 83.25, 915.75]);

    $component->call('create')->assertHasNoFormErrors();
    expect(yenSaveStoredTotals($model::query()->latest('id')->firstOrFail()))->toBe([832.5, 83.25, 915.75]);
})->with([
    'quote' => [Quote::class, CreateQuote::class, ['title' => 'Dollar quote']],
    'invoice' => [Invoice::class, CreateInvoice::class, []],
]);

it('shows the saved pricing of an invoice with a payment, which core does not change', function (array $line, string $currency, array $edits, array $totals) {
    $invoice = yenSaveOlderDocument(Invoice::class, 'invoiceLines', 1, ['currency' => $currency, 'tax_rate' => 10, ...$line]);
    $invoice->update(['currency' => $currency, 'subtotal' => $totals[0], 'tax' => $totals[1], 'total' => $totals[2], 'amount_paid' => 50]);

    $component = livewire(EditInvoice::class, ['record' => $invoice->external_id]);
    $row = 'data.products.' . array_key_first($component->get('data.products')) . '.';

    foreach ($edits as [$field, $value]) {
        $component->set($field === 'currency' ? 'data.currency' : $row . $field, $value);
    }

    expect(yenSaveShownTotals($component))->toBe($totals);

    $component->call('save')->assertHasNoFormErrors();
    expect(yenSaveStoredTotals($invoice))->toBe($totals);
})->with([
    'currency changed' => [['quantity' => 2.5, 'price' => 333, 'amount' => 832.5, 'tax_amount' => 83.25], 'USD', [['currency', 'JPY']], [832.5, 83.25, 915.75]],
    'quantity put back' => [['tax_amount' => 10.05], 'JPY', [['quantity', 2], ['quantity', 1]], [100.5, 10.05, 110.55]],
]);

it('shows an unpaid invoice line repriced when the currency changes, as core saves it', function () {
    $invoice = yenSaveOlderDocument(Invoice::class, 'invoiceLines', 1, ['currency' => 'USD', 'quantity' => 10, 'price' => 100, 'amount' => 900, 'tax_amount' => 90]);
    $invoice->update(['currency' => 'USD', 'subtotal' => 900, 'tax' => 90, 'total' => 990]);

    $component = livewire(EditInvoice::class, ['record' => $invoice->external_id])->set('data.currency', 'JPY');
    expect(yenSaveShownTotals($component))->toBe([1000.0, 100.0, 1100.0]);

    $component->call('save')->assertHasNoFormErrors();
    expect(yenSaveStoredTotals($invoice))->toBe([1000.0, 100.0, 1100.0]);
});

/** The first line's unit price and amount as stored, in units. */
function yenSaveStoredLine($document, string $relation): array
{
    $line = $document->{$relation}()->orderBy('order')->firstOrFail();

    return [$line->getRawOriginal('price') / 100, $line->getRawOriginal('amount') / 100];
}

it('refuses a unit price the currency cannot hold, and saves one it can', function (string $model, string $relation, string $page, array $fields, string $currency, float $refused, float $accepted, array $line) {
    [$component, $row] = yenSaveDollarForm($page, fields: [...$fields, 'currency' => $currency]);

    $component->set("{$row}.unit_price", $refused)
        ->set("{$row}.quantity", 3)
        ->call('create')
        ->assertHasErrors(["{$row}.unit_price"]);
    expect($model::query()->count())->toBe(0);

    $component->set("{$row}.unit_price", $accepted)->call('create')->assertHasNoFormErrors();
    expect(yenSaveStoredLine($model::query()->latest('id')->firstOrFail(), $relation))->toEqual($line);
})->with([
    'quote' => [Quote::class, 'quoteProducts', CreateQuote::class, ['title' => 'New quote']],
    'order' => [Order::class, 'orderProducts', CreateOrder::class, []],
    'invoice' => [Invoice::class, 'invoiceLines', CreateInvoice::class, []],
    'purchase order' => [PurchaseOrder::class, 'purchaseOrderLines', CreatePurchaseOrder::class, []],
])->with([
    'yen' => ['JPY', 100.5, 100, [100, 300]],
    'dinar' => ['KWD', 3.456, 3.45, [3.45, 10.35]],
]);

it('refuses a dollar price in yen until it is corrected', function () {
    [$component, $row] = yenSaveDollarForm(CreateQuote::class, fields: ['title' => 'Yen quote']);

    $component->set("{$row}.unit_price", 19.99)
        ->set('data.currency', 'JPY')
        ->call('create')
        ->assertHasErrors(["{$row}.unit_price"]);

    $component->set('data.currency', 'USD')->call('create')->assertHasNoFormErrors();
    expect(yenSaveStoredLine(Quote::query()->latest('id')->firstOrFail(), 'quoteProducts'))->toEqual([19.99, 49.98]);
});

it('cuts a dinar price to the cent when the currency changes to dollars', function () {
    [$component, $row] = yenSaveDollarForm(CreateQuote::class, fields: ['title' => 'Dinar quote', 'currency' => 'KWD']);

    $component->set("{$row}.unit_price", 3.456)->set('data.currency', 'USD');
    expect((float) $component->get("{$row}.unit_price"))->toBe(3.46);

    $component->call('create')->assertHasNoFormErrors();
});

it('keeps a fraction of a yen on a deal', function () {
    [$component, $row] = yenSaveDollarForm(CreateDeal::class, 'price', ['title' => 'Yen deal', 'currency' => 'JPY']);
    $component->set("{$row}.price", 100.5)->call('create')->assertHasNoFormErrors();

    expect((int) Deal::query()->latest('id')->firstOrFail()->dealProducts()->first()->getRawOriginal('price'))->toBe(10050);
});

it('fills in a catalogue price the document currency can hold', function (string $page, string $priceField, float $price) {
    $this->product->productPrices()->create(['external_id' => (string) Str::uuid(), 'unit_price' => 18.49, 'currency' => 'USD']);

    [$component, $row] = yenSaveDollarForm($page, $priceField, ['title' => 'Yen', 'currency' => 'JPY']);
    $component->set("{$row}.id", null)->set("{$row}.id", $this->product->id);

    expect((float) $component->get("{$row}.{$priceField}"))->toBe($price);
})->with([
    'quote' => [CreateQuote::class, 'unit_price', 18.0],
    'deal' => [CreateDeal::class, 'price', 18.49],
]);

it('opens an older yen line at a unit price of whole yen', function (string $model, string $relation, string $page) {
    $document = yenSaveOlderDocument($model, $relation, 1, ['quantity' => 1000, 'price' => 0.5, 'amount' => 500]);
    $document->update(['subtotal' => 500, 'tax' => 50, 'total' => 530]);

    // The 20 taken off the total stays off.
    $component = livewire($page, ['record' => $document->external_id]);
    expect(yenSaveShownTotals($component))->toBe([1000.0, 100.0, 1080.0])
        ->and((float) $component->get('data.products.' . array_key_first($component->get('data.products')) . '.unit_price'))->toBe(1.0)
        // Nothing is stored until the user saves.
        ->and(yenSaveStoredLine($document, $relation))->toEqual([0.5, 500]);

    $component->call('save')->assertHasNoFormErrors();
    expect(yenSaveStoredLine($document, $relation))->toEqual([1, 1000]);
})->with([
    'quote' => [Quote::class, 'quoteProducts', EditQuote::class],
    'order' => [Order::class, 'orderProducts', EditOrder::class],
    'purchase order' => [PurchaseOrder::class, 'purchaseOrderLines', EditPurchaseOrder::class],
]);

it('gives a dollar document saved in yen by mistake its cents back', function (string $model, string $relation, string $page) {
    $document = yenSaveDollarDocument($model, $relation, ['quantity' => 2.5, 'price' => 333, 'amount' => 832.5], ['subtotal' => 832.5, 'tax' => 83.25, 'total' => 915.75]);

    livewire($page, ['record' => $document->external_id])->set('data.currency', 'JPY')->call('save')->assertHasNoFormErrors();
    expect(yenSaveStoredTotals($document))->toBe([833.0, 83.0, 916.0]);

    // Changed once too often on the way back.
    $component = livewire($page, ['record' => $document->external_id])
        ->set('data.currency', 'USD')
        ->set('data.currency', 'JPY');
    expect(yenSaveShownTotals($component))->toBe([833.0, 83.0, 916.0]);

    $component->set('data.currency', 'USD');
    expect(yenSaveShownTotals($component))->toBe([832.5, 83.25, 915.75]);
    $component->call('save')->assertHasNoFormErrors();

    expect(yenSaveStoredLine($document, $relation))->toEqual([333, 832.5])
        ->and(yenSaveStoredTotals($document))->toBe([832.5, 83.25, 915.75]);

    if ($document instanceof Quote) {
        livewire(ListQuotes::class)->assertTableActionVisible('accept', $document);
    }
})->with([
    'quote' => [Quote::class, 'quoteProducts', EditQuote::class],
    'order' => [Order::class, 'orderProducts', EditOrder::class],
    'purchase order' => [PurchaseOrder::class, 'purchaseOrderLines', EditPurchaseOrder::class],
]);

it('gives a deal saved in yen by mistake its cents back', function () {
    $deal = Deal::create(['external_id' => (string) Str::uuid(), 'title' => 'Deal', 'currency' => 'USD', 'amount' => 59.97]);
    $deal->dealProducts()->create([
        'external_id' => (string) Str::uuid(), 'product_id' => $this->product->id,
        'quantity' => 3, 'price' => 19.99, 'amount' => 59.97, 'currency' => 'USD',
    ]);

    foreach (['JPY' => 6000, 'USD' => 5997] as $currency => $amount) {
        livewire(EditDeal::class, ['record' => $deal->fresh()->external_id])
            ->set('data.currency', $currency)
            ->call('save')
            ->assertHasNoFormErrors();

        expect((int) $deal->dealProducts()->first()->getRawOriginal('amount'))->toBe($amount);
    }
});

it('rounds an older yen amount once, so the quote can still be accepted', function () {
    // 1.5 x 100.33 is 150.495, stored as 150.50: 150 yen, not 151.
    $quote = yenSaveOlderDocument(Quote::class, 'quoteProducts', 1, ['quantity' => 1.5, 'price' => 100.33, 'amount' => 150.5, 'tax_amount' => 1505]);

    livewire(EditQuote::class, ['record' => $quote->external_id])->call('save')->assertHasNoFormErrors();

    expect(yenSaveStoredTotals($quote))->toBe([150.0, 15.0, 165.0]);
    livewire(ListQuotes::class)->assertTableActionVisible('accept', $quote);
});

it('prices a line added with the form\'s own button, as core saves it', function () {
    // The row as the form's own button adds it.
    $component = livewire(CreateInvoice::class)
        ->fillForm(['currency' => 'JPY'])
        ->callAction(TestAction::make('add')->schemaComponent('products'));
    $row = 'data.products.' . array_key_first($component->get('data.products'));
    $component->set("{$row}.id", $this->product->id)
        ->set("{$row}.unit_price", 333)->set("{$row}.quantity", 2.5);
    expect(yenSaveShownTotals($component))->toBe([833.0, 83.0, 916.0]);

    $component->call('create')->assertHasNoFormErrors();
    expect(yenSaveStoredTotals(Invoice::query()->latest('id')->firstOrFail()))->toBe([833.0, 83.0, 916.0]);
});

it('converts an order to a purchase order at a unit price of whole yen', function (string $class, string $method, float $price, float $rounded, float $amount) {
    $order = yenSaveOlderDocument(Order::class, 'orderProducts', 1, ['quantity' => 1000, 'price' => $price, 'amount' => $price * 1000]);
    $isStatic = $class === OrderResource::class;
    $page = $isStatic ? null : (new ReflectionClass($class))->newInstanceWithoutConstructor();

    $payload = $isStatic
        ? (new ReflectionMethod($class, $method))->invoke(null, $order)
        : [
            'currency' => 'JPY', 'issue_date' => now(), 'delivery_date' => now(), 'delivery_type' => 'pickup',
            'products' => [(new ReflectionMethod($class, $method))->invoke($page, $order->orderProducts()->first(), 'JPY')],
        ];
    app(PurchaseOrderService::class)->create(FormPayload::wrap($payload));

    $purchaseOrder = PurchaseOrder::query()->latest('id')->firstOrFail();
    expect(yenSaveStoredLine($purchaseOrder, 'purchaseOrderLines'))->toEqual([$rounded, $amount])
        ->and(yenSaveStoredTotals($purchaseOrder))->toEqual([$amount, $amount / 10, $amount + $amount / 10]);
})->with([
    'row action' => [OrderResource::class, 'buildPurchaseOrderPayloadFromOrderStatic'],
    'page action' => [ViewOrder::class, 'purchaseOrderLineFromOrderProduct'],
])->with([[0.5, 1, 1000.0], [100.4, 100, 100000.0]]);

it('prices a follow-up order from the unit price when the quote line was', function (float $price, float $amount) {
    $quote = yenSaveOlderDocument(Quote::class, 'quoteProducts', 1, ['quantity' => 1000, 'price' => $price, 'amount' => $price * 1000]);
    $order = yenSaveOlderDocument(Order::class, 'orderProducts', 1, [
        'quote_product_id' => $quote->quoteProducts()->first()->id, 'quantity' => 400, 'price' => $price, 'amount' => $price * 400,
    ]);
    $order->update(['quote_id' => $quote->id]);

    expect(yenSaveOrderPayload($quote)['products'][0])->toMatchArray(['quantity' => 600.0, 'amount' => $amount]);
})->with([[0.5, 300], [0.4, 240]]);

it('opens an older yen invoice at the amounts core will save', function (float $price, array $attributes, array $totals) {
    $invoice = yenSaveOlderDocument(Invoice::class, 'invoiceLines', 1, ['quantity' => 1000, 'price' => $price, 'amount' => $price * 1000, 'tax_amount' => $price * 100]);
    $invoice->update(['subtotal' => $price * 1000, 'tax' => $price * 100, 'total' => $price * 1100, ...$attributes]);

    $component = livewire(EditInvoice::class, ['record' => $invoice->external_id]);
    $row = 'data.products.' . array_key_first($component->get('data.products'));
    expect(yenSaveShownTotals($component))->toBe($totals)
        ->and((float) $component->get("{$row}.amount"))->toBe($totals[0])
        ->and((float) $component->get("{$row}.tax_amount"))->toBe($totals[1]);

    $component->set('data.reference', 'Changed')->call('save')->assertHasNoFormErrors();
    expect(yenSaveStoredTotals($invoice))->toBe($totals);
})->with([
    'rounded up' => [0.5, [], [1000.0, 100.0, 1100.0]],
    'rounded to nothing' => [0.4, [], [0.0, 0.0, 0.0]],
    'with a payment, kept' => [0.5, ['amount_paid' => 50], [500.0, 50.0, 550.0]],
    'whole yen' => [2, [], [2000.0, 200.0, 2200.0]],
]);

it('opens a dollar invoice at its stored amounts', function () {
    $invoice = yenSaveOlderDocument(Invoice::class, 'invoiceLines', 1, ['currency' => 'USD', 'quantity' => 10, 'price' => 100, 'amount' => 900.5, 'tax_amount' => 90.05]);
    $invoice->update(['currency' => 'USD', 'subtotal' => 900.5, 'tax' => 90.05, 'total' => 990.55]);

    expect(yenSaveShownTotals(livewire(EditInvoice::class, ['record' => $invoice->external_id])))->toBe([900.5, 90.05, 990.55]);
});

it('keeps a dollar amount that matches in yen when both saves are on the same page', function (string $model, string $relation, string $page) {
    $document = yenSaveDollarDocument($model, $relation, ['quantity' => 1.5, 'price' => 13, 'amount' => 20], ['subtotal' => 20, 'tax' => 2, 'total' => 22]);
    $component = livewire($page, ['record' => $document->external_id]);

    foreach (['JPY', 'USD', 'JPY', 'USD'] as $currency) {
        $component->set('data.currency', $currency)->call('save')->assertHasNoFormErrors();

        expect(yenSaveStoredTotals($document))->toBe([20.0, 2.0, 22.0])
            ->and(yenSaveStoredLine($document, $relation))->toEqual([13, 20]);
    }
})->with([
    'quote' => [Quote::class, 'quoteProducts', EditQuote::class],
    'order' => [Order::class, 'orderProducts', EditOrder::class],
    'purchase order' => [PurchaseOrder::class, 'purchaseOrderLines', EditPurchaseOrder::class],
]);

it('shows the stored amounts again once a payment is recorded on the edit page', function (float $price, float $quantity, float $amount, float $pay) {
    $tax = $amount / 10;
    $stored = [$amount, $tax, $amount + $tax];
    $invoice = yenSaveOlderDocument(Invoice::class, 'invoiceLines', 1, ['quantity' => $quantity, 'price' => $price, 'amount' => $amount, 'tax_amount' => $tax]);
    $invoice->update(['subtotal' => $amount, 'tax' => $tax, 'total' => $amount + $tax]);

    $component = livewire(EditInvoice::class, ['record' => $invoice->external_id])->set('data.reference', 'Typed');
    $row = 'data.products.' . array_key_first($component->get('data.products'));
    expect(yenSaveShownTotals($component))->not->toBe($stored);

    // Refused: the form keeps the amounts saving would still store.
    $component->callAction('markPaid', ['amount' => 5000, 'paid_at' => '2026-05-27'])->assertHasActionErrors(['amount']);
    expect(yenSaveShownTotals($component))->not->toBe($stored);

    $component->setActionData(['amount' => $pay])->callMountedAction()->assertHasNoActionErrors();
    expect((int) $invoice->fresh()->getRawOriginal('amount_paid'))->toBe((int) round($pay * 100))
        ->and($component->get('data.reference'))->toBe('Typed');

    foreach (['paid', 'saved'] as $step) {
        expect(yenSaveShownTotals($component))->toBe($stored)
            ->and((float) $component->get("{$row}.amount"))->toBe($amount)
            ->and((float) $component->get("{$row}.tax_amount"))->toBe($tax);

        $component->call('save')->assertHasNoFormErrors();
        expect(yenSaveStoredTotals($invoice))->toBe($stored);
    }
})->with([
    'in full' => [0.5, 1000, 500, 550],
    'in part' => [0.5, 1000, 500, 200],
    'a whole-yen unit price' => [333, 2.5, 832.5, 200],
]);

it('shows the stored amounts after a save when a payment was recorded elsewhere', function () {
    $invoice = yenSaveOlderDocument(Invoice::class, 'invoiceLines', 1, ['quantity' => 1000, 'price' => 0.5, 'amount' => 500, 'tax_amount' => 50]);
    $invoice->update(['subtotal' => 500, 'tax' => 50, 'total' => 550]);
    $component = livewire(EditInvoice::class, ['record' => $invoice->external_id]);
    $invoice->update(['amount_paid' => 200]);

    $component->set('data.reference', 'Changed')->call('save')->assertHasNoFormErrors();

    expect(yenSaveStoredTotals($invoice))->toBe([500.0, 50.0, 550.0])
        ->and(yenSaveShownTotals($component))->toBe([500.0, 50.0, 550.0])
        ->and((float) $component->get('data.products.' . array_key_first($component->get('data.products')) . '.amount'))->toBe(500.0);
});
