<?php

use Illuminate\Support\Str;
use VentureDrake\LaravelCrm\Models\Field;
use VentureDrake\LaravelCrm\Models\FieldModel;
use VentureDrake\LaravelCrm\Models\FieldOption;
use VentureDrake\LaravelCrm\Models\Order;
use VentureDrake\LaravelCrm\Models\Quote;
use VentureDrake\LaravelCrmFilament\Resources\Quotes\Pages\ViewQuote;

/**
 * Core 2.8.0 (#183): an order made from a quote has the quote's custom field
 * values, as it would if it were made on the order form.
 */
beforeEach(function () {
    actingAsCrmAdmin();

    $this->quote = Quote::create([
        'external_id' => (string) Str::uuid(), 'title' => 'Accepted', 'currency' => 'USD', 'accepted_at' => now(),
    ])->fresh();
});

function orderField(string $type, ?string $default = null, array $options = [], array $models = [Quote::class, Order::class]): Field
{
    $field = Field::create(['external_id' => (string) Str::uuid(), 'name' => 'Field', 'key' => 'field_' . Str::lower(Str::random(8)), 'type' => $type, 'default' => $default]);

    foreach ($models as $model) {
        FieldModel::create(['external_id' => (string) Str::uuid(), 'field_id' => $field->id, 'model' => $model]);
    }

    foreach ($options as $order => $label) {
        FieldOption::create(['external_id' => (string) Str::uuid(), 'field_id' => $field->id, 'value' => Str::slug($label), 'label' => $label, 'order' => $order]);
    }

    return $field->fresh();
}

function orderFieldStore(Field $field, ?string $value): void
{
    test()->quote->fields()->create(['external_id' => (string) Str::uuid(), 'field_id' => $field->id, 'value' => $value]);
}

/** The value on the order made from the quote; false when it has none. */
function orderFieldConverted(Field $field): string | false | null
{
    (new ReflectionMethod(ViewQuote::class, 'quoteConvertToOrderAction'))->invoke(new ViewQuote)->record(test()->quote)->call();

    $row = Order::query()->where('quote_id', test()->quote->id)->sole()->fields()->where('field_id', $field->id)->first();

    return $row === null ? false : $row->value;
}

it('copies a value the field accepts, and uses its default for one it does not', function (string $type, ?string $default, ?string $stored, ?string $expected) {
    $field = orderField($type, $default);
    orderFieldStore($field, $stored);

    expect(orderFieldConverted($field))->toBe($expected);
})->with([
    'text' => ['text', 'Default', 'From the quote', 'From the quote'],
    'blank stays blank' => ['text', 'Default', null, null],
    'text that is now too long' => ['text', 'Default', str_repeat('x', 300), 'Default'],
    'date' => ['date', null, '2026-05-01', '2026-05-01'],
    'text in what is now a date' => ['date', null, 'next spring, maybe', null],
    'unticked stays unticked' => ['checkbox', '1', '0', '0'],
    'text in what is now a checkbox' => ['checkbox', '0', 'No', '0'],
]);

it('copies options that still exist', function () {
    $select = orderField('select', null, ['Red', 'Blue']);
    $legacy = orderField('select', null, ['Green']);
    $gone = orderField('radio', null, ['Small']);
    $many = orderField('checkbox_multiple', null, ['One', 'Two']);
    [$one, $two] = $many->fieldOptions->pluck('id')->map(fn ($id): string => (string) $id)->all();

    orderFieldStore($select, (string) $select->fieldOptions[1]->id);
    // Stored by value, as before core 2.4.0.
    orderFieldStore($legacy, 'green');
    orderFieldStore($gone, '999999');
    orderFieldStore($many, json_encode([$two, '999999']));

    expect(orderFieldConverted($select))->toBe((string) $select->fieldOptions[1]->id);

    $values = Order::query()->where('quote_id', $this->quote->id)->sole()->fields()->pluck('value', 'field_id');
    expect($values[$legacy->id])->toBe((string) $legacy->fieldOptions[0]->id)
        ->and($values[$gone->id])->toBeNull()
        ->and($values[$many->id])->toBe(json_encode([$two]));
});

it('leaves out a field that orders do not have, and gives one only they have its default', function () {
    $quoteOnly = orderField('text', null, models: [Quote::class]);
    $orderOnly = orderField('text', 'Standard', models: [Order::class]);
    orderFieldStore($quoteOnly, 'Internal');

    expect(orderFieldConverted($quoteOnly))->toBeFalse()
        ->and(Order::query()->sole()->fields()->where('field_id', $orderOnly->id)->value('value'))->toBe('Standard');
});

it('copies nothing when the order form hides custom fields', function () {
    config()->set('laravel-crm.orders.form.custom_fields', false);
    $field = orderField('text');
    orderFieldStore($field, 'From the quote');

    // Core's model gives every new order a blank row for the field.
    expect(orderFieldConverted($field))->toBeNull();
});
