<?php

use Spatie\Permission\Models\Role as SpatieRole;
use VentureDrake\LaravelCrm\Models\Permission;
use VentureDrake\LaravelCrm\Models\Role;
use VentureDrake\LaravelCrmFilament\Resources\Roles\Pages\CreateRole;
use VentureDrake\LaravelCrmFilament\Resources\Roles\Pages\EditRole;
use VentureDrake\LaravelCrmFilament\Resources\Roles\Pages\ListRoles;

use function Pest\Livewire\livewire;

/**
 * Core 2.8.0 (#178): a role's name is one no other role has, and a role made
 * in the panel is one of the CRM's.
 */
beforeEach(function () {
    actingAsCrmAdmin();
});

it('lists a role created in the panel, with the permissions chosen', function () {
    $permissions = Permission::crm()->whereIn('name', ['view crm leads', 'edit crm leads'])->pluck('id')->all();

    livewire(CreateRole::class)
        ->fillForm(['name' => 'Support', 'description' => 'Answers leads', 'permissions' => $permissions])
        ->call('create')
        ->assertHasNoFormErrors();

    $role = Role::query()->where('name', 'Support')->sole();
    expect((bool) $role->crm_role)->toBeTrue()
        ->and($role->description)->toBe('Answers leads')
        ->and($role->permissions()->pluck('id')->sort()->values()->all())->toBe(collect($permissions)->sort()->values()->all());

    livewire(ListRoles::class)->assertCanSeeTableRecords([$role]);
});

it('shows a taken name as an error on the field', function (string $name) {
    SpatieRole::findOrCreate('Warehouse Staff');
    $role = Role::create(['name' => 'Support', 'crm_role' => 1]);
    $before = Role::query()->count();
    $message = ucfirst(__('laravel-crm::lang.role_name_taken'));

    livewire(CreateRole::class)
        ->fillForm(['name' => $name])
        ->call('create')
        ->assertHasFormErrors(['name' => $message]);

    livewire(EditRole::class, ['record' => $role->getKey()])
        ->fillForm(['name' => $name, 'permissions' => [Permission::crm()->value('id')]])
        ->call('save')
        ->assertHasFormErrors(['name' => $message]);

    expect(Role::query()->count())->toBe($before)
        ->and($role->fresh()->name)->toBe('Support')
        // Refused before anything is saved.
        ->and($role->permissions()->count())->toBe(0);
})->with(['Manager', ' manager', 'owner', 'Warehouse Staff']);

it('saves a role under its own name, and one that has users', function () {
    $role = Role::create(['name' => 'Support', 'crm_role' => 1]);
    auth()->user()->assignRole($role);

    livewire(EditRole::class, ['record' => $role->getKey()])
        ->fillForm(['description' => 'Changed'])
        ->call('save')
        ->assertHasNoFormErrors()
        ->fillForm(['name' => 'Support desk'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($role->fresh())->name->toBe('Support desk')->description->toBe('Changed');
});
