<?php

use Illuminate\Support\Str;
use VentureDrake\LaravelCrm\Models\Address;
use VentureDrake\LaravelCrmFilament\Resources\Users\Pages\CreateUser;
use VentureDrake\LaravelCrmFilament\Resources\Users\Pages\EditUser;
use VentureDrake\LaravelCrmFilament\Tests\RoleSeeder;
use VentureDrake\LaravelCrmFilament\Tests\Stubs\UserWithAddresses;

use function Pest\Livewire\livewire;

/**
 * The user form keeps core 2.7.8's rule for people and organizations
 * (#168): an address row with nothing typed in but the country is not
 * saved, and one saved before is deleted the next time the user is saved.
 */
beforeEach(function () {
    RoleSeeder::seed();

    config(['auth.providers.users.model' => UserWithAddresses::class]);

    // The configured model, so Spatie finds the web guard for its roles.
    $admin = UserWithAddresses::create([
        'name' => 'Address Admin',
        'email' => 'address-admin-' . Str::random(6) . '@example.com',
        'password' => bcrypt('secret'),
    ]);
    $admin->assignRole('Owner');

    $this->actingAs($admin->fresh());

    $this->user = UserWithAddresses::create([
        'name' => 'Has An Address',
        'email' => 'has-an-address-' . Str::random(6) . '@example.com',
        'password' => bcrypt('secret'),
    ]);
});

function userBlankAddressRow(array $fields = []): array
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

it('does not save a country-only address on create', function () {
    livewire(CreateUser::class)
        ->fillForm([
            'name' => 'Fresh User',
            'email' => 'fresh-user-' . Str::random(6) . '@example.com',
            'password' => 'correct-horse',
            'addresses' => [userBlankAddressRow(), userBlankAddressRow(['line1' => '1 Wharf Street'])],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $created = UserWithAddresses::where('name', 'Fresh User')->firstOrFail();

    expect($created->addresses()->count())->toBe(1)
        ->and($created->addresses()->first()->line1)->toBe('1 Wharf Street');
});

it('does not save a country-only address on edit', function () {
    livewire(EditUser::class, ['record' => $this->user->getKey()])
        ->fillForm(['addresses' => [userBlankAddressRow()]])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->user->addresses()->count())->toBe(0);
});

it('deletes a country-only address saved before', function () {
    $blank = $this->user->addresses()->create([
        'external_id' => (string) Str::uuid(),
        'country' => 'Australia',
        'primary' => true,
    ]);

    livewire(EditUser::class, ['record' => $this->user->getKey()])
        ->call('save')
        ->assertHasNoFormErrors();

    expect(Address::find($blank->id))->toBeNull();
});

it('keeps an address that has content', function () {
    $kept = $this->user->addresses()->create([
        'external_id' => (string) Str::uuid(),
        'city' => 'Sydney',
        'country' => 'Australia',
        'primary' => true,
    ]);

    livewire(EditUser::class, ['record' => $this->user->getKey()])
        ->call('save')
        ->assertHasNoFormErrors();

    expect(Address::find($kept->id)?->city)->toBe('Sydney');
});
