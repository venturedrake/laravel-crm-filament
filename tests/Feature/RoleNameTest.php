<?php

use Filament\Forms\Components\TextInput;
use Filament\Resources\Events\RecordSaved;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Livewire\Livewire;
use Spatie\Permission\Models\Role as SpatieRole;
use Spatie\Permission\PermissionRegistrar;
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

/**
 * The order EditRecord::save() has before Filament 4.17.5 and 5.12.5, which
 * the panel also supports: getState() saves the relationships, and only then
 * is mutateFormDataBeforeSave() called. Only a transaction can undo them.
 */
class EditRoleOnOlderFilament extends EditRole
{
    public function save(bool $shouldRedirect = true, bool $shouldSendSavedNotification = true): void
    {
        try {
            $this->beginDatabaseTransaction();

            $data = $this->form->getState(afterValidate: function (): void {
                $this->callHook('afterValidate');
                $this->callHook('beforeSave');
            });

            $this->handleRecordUpdate($this->getRecord(), $this->mutateFormDataBeforeSave($data));
        } catch (Throwable $exception) {
            $this->rollBackDatabaseTransaction();

            throw $exception;
        }

        $this->commitDatabaseTransaction();
    }
}

it('keeps no permissions when a taken name is refused on older Filament versions', function () {
    Livewire::component('edit-role-on-older-filament', EditRoleOnOlderFilament::class);
    $role = Role::create(['name' => 'Support', 'crm_role' => 1]);
    $permission = Permission::crm()->value('id');

    $page = livewire(EditRoleOnOlderFilament::class, ['record' => $role->getKey()])
        ->fillForm(['name' => 'Manager', 'permissions' => [$permission]])
        ->call('save')
        ->assertHasFormErrors(['name' => ucfirst(__('laravel-crm::lang.role_name_taken'))]);

    expect($role->fresh()->name)->toBe('Support')
        ->and($role->permissions()->count())->toBe(0);

    $page->fillForm(['name' => 'Support desk'])->call('save')->assertHasNoFormErrors();

    expect($role->fresh()->name)->toBe('Support desk')
        ->and($role->permissions()->pluck('id')->all())->toBe([$permission]);
});

it('checks the name as it is saved when the host trims its inputs', function (string $stored, string $name) {
    $role = Role::create(['name' => $stored, 'crm_role' => 1]);

    TextInput::configureUsing(
        fn (TextInput $input) => $input->trim(),
        during: fn () => livewire(EditRole::class, ['record' => $role->getKey()])
            ->fillForm(['name' => $name, 'permissions' => [Permission::crm()->value('id')]])
            ->call('save')
            ->assertHasFormErrors(['name' => ucfirst(__('laravel-crm::lang.role_name_taken'))]),
    );

    expect($role->fresh()->name)->toBe($stored)
        ->and($role->permissions()->count())->toBe(0);
})->with([
    'a pasted non-breaking space' => ['Support', "Manager\u{00A0}"],
    'a stored name that is taken once trimmed' => ['Manager ', 'Manager '],
    'a stored name that is reserved once trimmed' => ['owner ', 'owner '],
]);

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

it('leaves no stale permissions cached when another request reads them during a save', function () {
    $permission = Permission::crm()->where('name', 'delete crm people')->sole();
    $role = Role::create(['name' => 'Support', 'crm_role' => 1]);
    $role->givePermissionTo($permission);

    // What a request that reads the permissions before the commit caches.
    $registrar = app(PermissionRegistrar::class);
    $registrar->getPermissions();
    $old = $registrar->getCacheRepository()->get($registrar->cacheKey);
    expect($old)->not->toBeNull();

    $level = DB::transactionLevel();
    $readDuringSave = false;
    Event::listen(RecordSaved::class, function () use ($registrar, $old, $level, &$readDuringSave): void {
        expect(DB::transactionLevel())->toBeGreaterThan($level);
        $registrar->getCacheRepository()->put($registrar->cacheKey, $old, 3600);
        $readDuringSave = true;
    });

    livewire(EditRole::class, ['record' => $role->getKey()])
        ->fillForm(['permissions' => []])
        ->call('save')
        ->assertHasNoFormErrors();

    // The next request starts from the cache.
    $registrar->clearPermissionsCollection();

    expect($readDuringSave)->toBeTrue()
        ->and($registrar->getPermissions()->firstWhere('name', 'delete crm people')->roles->contains('name', 'Support'))->toBeFalse();
});
