<?php

use Illuminate\Support\Str;
use VentureDrake\LaravelCrm\Models\TaxRate;
use VentureDrake\LaravelCrmFilament\Concerns\Forms\LineItemsRepeater;

function recalcFormTotalsInvoke(array $rows, ?string $currency = null): array
{
    $form = ['sub_total' => null, 'tax' => null, 'total' => null];

    $get = fn (string $path) => match ($path) {
        '../' => $rows,
        '../../currency' => $currency,
        default => null,
    };

    $set = function (string $path, $value) use (&$form): void {
        $map = [
            '../../sub_total' => 'sub_total',
            '../../tax' => 'tax',
            '../../total' => 'total',
        ];

        if (isset($map[$path])) {
            $form[$map[$path]] = $value;
        }
    };

    $ref = new ReflectionMethod(LineItemsRepeater::class, 'recalcFormTotals');
    $ref->setAccessible(true);
    $ref->invokeArgs(null, [$get, $set]);

    return $form;
}

it('declares recalcFormTotals as a private static helper accepting get/set', function () {
    $ref = new ReflectionMethod(LineItemsRepeater::class, 'recalcFormTotals');

    expect($ref->isStatic())->toBeTrue();
    expect($ref->isPrivate())->toBeTrue();

    $params = $ref->getParameters();
    expect($params)->toHaveCount(2);
    expect($params[0]->getName())->toBe('get');
    expect($params[1]->getName())->toBe('set');
});

it('sums each row amount into sub_total, each tax_amount into tax, and writes total = sub_total + tax', function () {
    $form = recalcFormTotalsInvoke([
        'uuid-1' => ['amount' => 100, 'tax_amount' => 10],
        'uuid-2' => ['amount' => 250, 'tax_amount' => 25],
        'uuid-3' => ['amount' => 50, 'tax_amount' => 5],
    ]);

    expect($form['sub_total'])->toBe(400.0);
    expect($form['tax'])->toBe(40.0);
    expect($form['total'])->toBe(440.0);
});

it('writes zeros to all three form fields when the rows array is empty', function () {
    $form = recalcFormTotalsInvoke([]);

    expect($form['sub_total'])->toBe(0.0);
    expect($form['tax'])->toBe(0.0);
    expect($form['total'])->toBe(0.0);
});

it('treats missing tax_amount keys as zero (Deal rows have no tax_amount column)', function () {
    $form = recalcFormTotalsInvoke([
        'uuid-1' => ['amount' => 75],
        'uuid-2' => ['amount' => 125],
    ]);

    expect($form['sub_total'])->toBe(200.0);
    expect($form['tax'])->toBe(0.0);
    expect($form['total'])->toBe(200.0);
});

it('casts row values to float defensively (handles numeric strings and nulls)', function () {
    $form = recalcFormTotalsInvoke([
        'uuid-1' => ['amount' => '100.50', 'tax_amount' => '10.05'],
        'uuid-2' => ['amount' => null, 'tax_amount' => null],
        'uuid-3' => ['amount' => 49.5, 'tax_amount' => 4.95],
    ]);

    expect($form['sub_total'])->toBe(150.0);
    expect($form['tax'])->toBe(15.0);
    expect($form['total'])->toBe(165.0);
});

it('does NOT include discount or adjustment in the total (matches core LiveQuoteItems:155-161)', function () {
    $form = recalcFormTotalsInvoke([
        'uuid-1' => ['amount' => 100, 'tax_amount' => 10, 'discount' => 50, 'adjustment' => 20],
    ]);

    // Discount/adjustment in the row dict are intentionally ignored — they
    // do not exist as per-row fields anyway; they are applied server-side at
    // save by the various *Service::create/update methods.
    expect($form['sub_total'])->toBe(100.0);
    expect($form['tax'])->toBe(10.0);
    expect($form['total'])->toBe(110.0);
});

it('handles a null result from $get gracefully (no rows yet hydrated)', function () {
    $form = ['sub_total' => null, 'tax' => null, 'total' => null];

    $get = fn (string $path) => null;
    $set = function (string $path, $value) use (&$form): void {
        $map = [
            '../../sub_total' => 'sub_total',
            '../../tax' => 'tax',
            '../../total' => 'total',
        ];
        if (isset($map[$path])) {
            $form[$map[$path]] = $value;
        }
    };

    $ref = new ReflectionMethod(LineItemsRepeater::class, 'recalcFormTotals');
    $ref->setAccessible(true);
    $ref->invokeArgs(null, [$get, $set]);

    expect($form['sub_total'])->toBe(0.0);
    expect($form['tax'])->toBe(0.0);
    expect($form['total'])->toBe(0.0);
});

it('sums the lines of a yen document in whole yen', function () {
    // Lines saved before core 2.7.9 can still carry a fraction of a yen. The
    // services tax the rounded amount on save, at the line's current rate.
    TaxRate::create(['external_id' => (string) Str::uuid(), 'name' => 'Default', 'rate' => 10, 'default' => 1]);

    $rows = [
        'uuid-1' => ['amount' => 100.5, 'tax_amount' => 10.05],
        'uuid-2' => ['amount' => 100.5, 'tax_amount' => 10.05],
    ];

    expect(recalcFormTotalsInvoke($rows, 'JPY'))->toBe(['sub_total' => 202.0, 'tax' => 20.0, 'total' => 222.0])
        ->and(recalcFormTotalsInvoke($rows))->toBe(['sub_total' => 201.0, 'tax' => 20.1, 'total' => 221.1]);
});
