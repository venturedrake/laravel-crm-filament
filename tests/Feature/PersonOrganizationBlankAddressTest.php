<?php

use Illuminate\Support\Str;
use VentureDrake\LaravelCrm\Models\Address;
use VentureDrake\LaravelCrm\Models\Organization;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrmFilament\Resources\Organizations\Pages\EditOrganization;
use VentureDrake\LaravelCrmFilament\Resources\People\Pages\EditPerson;

use function Pest\Livewire\livewire;

/**
 * Core 2.7.8 (#168): PersonService and OrganizationService skip an address
 * row with nothing typed in but the country, and delete one that was saved
 * before. The panel's person and organization pages save through those
 * services, so they get the same rule.
 */
beforeEach(function () {
    actingAsCrmAdmin();
});

function blankAddressRecord(string $kind): Person | Organization
{
    return $kind === 'person'
        ? Person::create(['external_id' => (string) Str::uuid(), 'first_name' => 'Ada', 'last_name' => 'Lovelace'])
        : Organization::create(['external_id' => (string) Str::uuid(), 'name' => 'Analytical Engines']);
}

function blankAddressPage(string $kind): string
{
    return $kind === 'person' ? EditPerson::class : EditOrganization::class;
}

function blankAddressRow(array $fields = []): array
{
    return [
        'line1' => null,
        'line2' => null,
        'line3' => null,
        'city' => null,
        'state' => null,
        'code' => null,
        'country' => 'Australia',
        'primary' => false,
        ...$fields,
    ];
}

it('does not save a country-only address', function (string $kind) {
    $record = blankAddressRecord($kind);

    livewire(blankAddressPage($kind), ['record' => $record->external_id])
        ->fillForm(['addresses' => [blankAddressRow()]])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($record->fresh()->addresses()->count())->toBe(0);
})->with(['person', 'organization']);

it('deletes a country-only address saved before', function (string $kind) {
    $record = blankAddressRecord($kind);
    $blank = $record->addresses()->create([
        'external_id' => (string) Str::uuid(),
        'country' => 'Australia',
        'primary' => true,
    ]);

    livewire(blankAddressPage($kind), ['record' => $record->external_id])
        ->call('save')
        ->assertHasNoFormErrors();

    expect(Address::find($blank->id))->toBeNull()
        ->and($record->fresh()->addresses()->count())->toBe(0);
})->with(['person', 'organization']);

it('keeps an address that has content', function (string $kind) {
    $record = blankAddressRecord($kind);
    $kept = $record->addresses()->create([
        'external_id' => (string) Str::uuid(),
        'line1' => '1 Wharf Street',
        'city' => 'Sydney',
        'country' => 'Australia',
        'primary' => true,
    ]);

    livewire(blankAddressPage($kind), ['record' => $record->external_id])
        ->call('save')
        ->assertHasNoFormErrors();

    expect(Address::find($kept->id))->not->toBeNull()
        ->and($kept->fresh()->city)->toBe('Sydney');

    livewire(blankAddressPage($kind), ['record' => $record->external_id])
        ->fillForm(['addresses' => [blankAddressRow(['city' => 'Melbourne'])]])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($record->fresh()->addresses()->count())->toBe(1)
        ->and($record->fresh()->addresses()->first()->city)->toBe('Melbourne');
})->with(['person', 'organization']);
