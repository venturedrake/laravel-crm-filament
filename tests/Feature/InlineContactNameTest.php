<?php

use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Str;
use VentureDrake\LaravelCrm\Models\Email;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Models\Phone;
use VentureDrake\LaravelCrm\Models\Setting;
use VentureDrake\LaravelCrmFilament\Resources\Deals\Pages\CreateDeal;
use VentureDrake\LaravelCrmFilament\Resources\Invoices\Pages\CreateInvoice;
use VentureDrake\LaravelCrmFilament\Resources\Leads\Pages\CreateLead;
use VentureDrake\LaravelCrmFilament\Resources\Orders\Pages\CreateOrder;
use VentureDrake\LaravelCrmFilament\Resources\People\Pages\EditPerson;
use VentureDrake\LaravelCrmFilament\Resources\PurchaseOrders\Pages\CreatePurchaseOrder;
use VentureDrake\LaravelCrmFilament\Resources\Quotes\Pages\CreateQuote;

use function Pest\Livewire\livewire;

/**
 * Issue #12: the Create contact dialog has a first and a last name field, and
 * both are saved as entered. They used to be joined and split again on the
 * last space, so "Mira" / "van QAJan02" became "Mira van" / "QAJan02".
 */
beforeEach(function () {
    $this->admin = actingAsCrmAdmin();

    Setting::updateOrCreate(['name' => 'currency'], ['external_id' => (string) Str::uuid(), 'value' => 'USD']);
    app('laravel-crm.settings')->forgetCache();
});

/**
 * Create a contact in the dialog on the given create page.
 *
 * @param  class-string  $page
 * @param  array<string, mixed>  $data
 */
function inlineContact(string $page, array $data): Person
{
    $component = livewire($page)
        ->callAction(TestAction::make('createOption')->schemaComponent('person_id'), $data)
        ->assertHasNoActionErrors();

    $person = Person::query()->sole();

    expect((int) $component->get('data.person_id'))->toBe($person->getKey());

    return $person;
}

it('saves the first and last name as entered', function (string $page, string $first, ?string $last) {
    $person = inlineContact($page, ['first_name' => $first, 'last_name' => $last]);

    expect($person->first_name)->toBe($first)
        ->and($person->last_name)->toBe($last);
})->with([
    'lead' => CreateLead::class,
    'deal' => CreateDeal::class,
    'quote' => CreateQuote::class,
    'order' => CreateOrder::class,
    'invoice' => CreateInvoice::class,
    'purchase order' => CreatePurchaseOrder::class,
])->with([
    'two-word last name' => ['Mira', 'van QAJan02'],
    'two-word first name' => ['Mary Ann', 'Smith'],
    'both of several words' => ['Mary Ann', 'de la Cruz'],
    'first name only' => ['Ada', null],
]);

it('saves the phone and email as primary, and the signed-in user as owner', function (string $page) {
    $person = inlineContact($page, [
        'first_name' => 'Ada',
        'last_name' => 'Lovelace',
        'phone' => '0412 345 678',
        'email' => 'ada@example.com',
    ]);

    $phone = $person->phones()->sole();
    $email = $person->emails()->sole();

    expect($phone->number)->toBe('0412 345 678')
        ->and($phone->type)->toBe('mobile')
        ->and((bool) $phone->primary)->toBeTrue()
        ->and($email->address)->toBe('ada@example.com')
        ->and($email->type)->toBe('work')
        ->and((bool) $email->primary)->toBeTrue()
        ->and((int) $person->user_owner_id)->toBe($this->admin->getKey());
})->with(['lead' => CreateLead::class, 'quote' => CreateQuote::class]);

it('saves no phone or email when both are blank', function (string $page) {
    inlineContact($page, ['first_name' => 'Ada', 'last_name' => 'Lovelace', 'phone' => '', 'email' => '']);

    expect(Phone::query()->count())->toBe(0)
        ->and(Email::query()->count())->toBe(0);
})->with(['lead' => CreateLead::class, 'quote' => CreateQuote::class]);

it('opens the contact in People with the names that were entered', function () {
    $person = inlineContact(CreateLead::class, ['first_name' => 'Mira', 'last_name' => 'van QAJan02']);

    livewire(EditPerson::class, ['record' => $person->external_id])
        ->assertFormSet(['first_name' => 'Mira', 'last_name' => 'van QAJan02']);
});
