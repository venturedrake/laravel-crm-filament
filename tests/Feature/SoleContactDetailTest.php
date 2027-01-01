<?php

use Illuminate\Support\Str;
use VentureDrake\LaravelCrm\Models\Organization;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Models\Setting;
use VentureDrake\LaravelCrmFilament\Resources\Leads\Pages\CreateLead;
use VentureDrake\LaravelCrmFilament\Resources\People\Pages\ListPeople;
use VentureDrake\LaravelCrmFilament\Resources\Quotes\Pages\CreateQuote;
use VentureDrake\LaravelCrmFilament\Support\DocumentMail;

use function Pest\Livewire\livewire;

/**
 * Core 2.8.0 (#186, #187): a contact's only email or phone is the primary
 * one without being flagged, and a new organization's address starts on the
 * CRM country.
 */
beforeEach(function () {
    actingAsCrmAdmin();
});

function soleContactPerson(array $addresses): Person
{
    $person = Person::create(['external_id' => (string) Str::uuid(), 'first_name' => 'Sam', 'last_name' => 'Lee']);

    foreach ($addresses as $address => $primary) {
        $person->emails()->create(['external_id' => (string) Str::uuid(), 'address' => $address, 'primary' => $primary, 'type' => 'work']);
        $person->phones()->create(['external_id' => (string) Str::uuid(), 'number' => $address === '' ? '' : "tel-{$address}", 'primary' => $primary, 'type' => 'work']);
    }

    return $person->fresh();
}

it('shows the primary email and phone on the people list', function (array $addresses, ?string $shown) {
    $person = soleContactPerson($addresses);

    livewire(ListPeople::class)
        ->assertTableColumnStateSet('email', $shown, $person)
        ->assertTableColumnStateSet('phone', $shown === null ? null : "tel-{$shown}", $person);
})->with([
    'the only one' => [['a@example.com' => false], 'a@example.com'],
    'the only one that is not blank' => [['' => false, 'a@example.com' => false], 'a@example.com'],
    'a blank one flagged' => [['' => true, 'a@example.com' => false], 'a@example.com'],
    'the flagged one' => [['a@example.com' => false, 'b@example.com' => true], 'b@example.com'],
    'several, none flagged' => [['a@example.com' => false, 'b@example.com' => false], null],
    'none' => [[], null],
]);

it('lists the addresses in the To hint when none is primary', function (array $addresses, bool $listed) {
    $hint = (new ReflectionMethod(DocumentMail::class, 'toHint'))->invoke(null, soleContactPerson($addresses));

    expect(str_contains($hint, ucfirst(__('laravel-crm::lang.no_primary_email_choose')) . ' a@example.com, b@example.com.'))->toBe($listed)
        ->and($hint)->toContain(__('laravel-crm-filament::labels.send.to_hint'));
})->with([
    'several, none flagged' => [['a@example.com' => false, 'b@example.com' => false], true],
    'one flagged' => [['a@example.com' => false, 'b@example.com' => true], false],
    'one address' => [['a@example.com' => false], false],
]);

it('starts a new organization on the CRM country, and saves no address that is only a country', function (string $page) {
    Setting::updateOrCreate(['name' => 'country'], ['external_id' => (string) Str::uuid(), 'value' => 'Australia']);
    app('laravel-crm.settings')->forgetCache();

    livewire($page)
        ->mountFormComponentAction('organization_id', 'createOption')
        ->assertFormComponentActionDataSet(['country' => 'Australia'])
        ->setFormComponentActionData(['name' => 'Acme'])
        ->callMountedFormComponentAction()
        ->assertHasNoFormComponentActionErrors();

    expect(Organization::query()->sole()->addresses()->count())->toBe(0);
})->with(['lead' => CreateLead::class, 'quote' => CreateQuote::class]);
