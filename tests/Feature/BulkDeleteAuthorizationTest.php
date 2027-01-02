<?php

use Filament\Actions\DeleteBulkAction;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Str;
use Symfony\Component\Finder\Finder;
use VentureDrake\LaravelCrm\Models\FeatureStatus;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Models\Pipeline;
use VentureDrake\LaravelCrm\Models\PipelineStage;
use VentureDrake\LaravelCrm\Models\Role;
use VentureDrake\LaravelCrm\Models\Timezone;
use VentureDrake\LaravelCrmFilament\RelationManagers\PipelineStagesRelationManager;
use VentureDrake\LaravelCrmFilament\Resources\FeatureStatuses\Pages\ListFeatureStatuses;
use VentureDrake\LaravelCrmFilament\Resources\People\Pages\ListPeople;
use VentureDrake\LaravelCrmFilament\Resources\Pipelines\Pages\EditPipeline;
use VentureDrake\LaravelCrmFilament\Resources\Roles\Pages\EditRole;
use VentureDrake\LaravelCrmFilament\Resources\Roles\Pages\ListRoles;
use VentureDrake\LaravelCrmFilament\Resources\Roles\RoleResource;
use VentureDrake\LaravelCrmFilament\Resources\Timezones\Pages\ListTimezones;
use VentureDrake\LaravelCrmFilament\Tests\RoleSeeder;
use VentureDrake\LaravelCrmFilament\Tests\Stubs\User;

use function Pest\Livewire\livewire;

/**
 * Filament asks a policy's deleteAny() about a bulk delete and allows it when
 * there is none. Core's policies have none, so each record has to be asked
 * about, or anyone who can see a list can empty it.
 */
beforeEach(function () {
    RoleSeeder::seed();
});

function actingWithCrmPermissions(string ...$permissions): void
{
    $user = User::create([
        'name' => 'Bulk Delete Tester',
        'email' => 'bulk-delete-' . Str::random(8) . '@example.com',
        'password' => bcrypt('secret'),
    ]);
    $user->givePermissionTo(...$permissions);

    test()->actingAs($user->fresh());
}

function bulkDelete(mixed $page, array $records): void
{
    $page->selectTableRecords(array_map(fn ($record) => $record->getKey(), $records))
        ->callAction(TestAction::make(DeleteBulkAction::getDefaultName())->table()->bulk());
}

it('bulk deletes only for a user who may delete the records', function (array $permissions, bool $deleted) {
    actingWithCrmPermissions(...$permissions);
    $person = Person::create(['external_id' => (string) Str::uuid(), 'first_name' => 'Ada']);

    bulkDelete(livewire(ListPeople::class), [$person]);

    expect(Person::query()->whereKey($person->getKey())->doesntExist())->toBe($deleted);
})->with([
    'view only' => [['view crm people'], false],
    'view and delete' => [['view crm people', 'delete crm people'], true],
]);

it('checks the records of a relation manager too', function (array $permissions, bool $deleted) {
    actingWithCrmPermissions(...$permissions);
    $pipeline = Pipeline::create(['external_id' => (string) Str::uuid(), 'name' => 'Sales', 'model' => 'VentureDrake\LaravelCrm\Models\Deal']);
    $stage = PipelineStage::create(['external_id' => (string) Str::uuid(), 'name' => 'New', 'pipeline_id' => $pipeline->getKey()]);

    bulkDelete(livewire(PipelineStagesRelationManager::class, ['ownerRecord' => $pipeline, 'pageClass' => EditPipeline::class]), [$stage]);

    expect(PipelineStage::query()->whereKey($stage->getKey())->doesntExist())->toBe($deleted);
})->with([
    'view only' => [['view crm pipelines'], false],
    'view and delete' => [['view crm pipelines', 'delete crm pipelines'], true],
]);

it('still bulk deletes records that core has no policy for', function () {
    actingWithCrmPermissions('view crm people');
    $timezone = Timezone::query()->first() ?? Timezone::create(['name' => 'Test/Zone', 'timezone' => 'Test/Zone', 'offset' => 0]);

    bulkDelete(livewire(ListTimezones::class), [$timezone]);

    expect(Timezone::query()->whereKey($timezone->getKey())->exists())->toBeFalse();
});

it('does not bulk delete feature statuses for a user who may not manage them', function () {
    actingWithCrmPermissions('view crm people');
    $status = FeatureStatus::create(['external_id' => (string) Str::uuid(), 'name' => 'Planned']);

    livewire(ListFeatureStatuses::class)->assertForbidden();

    actingWithCrmPermissions('manage crm feature statuses');
    bulkDelete(livewire(ListFeatureStatuses::class), [$status]);

    expect(FeatureStatus::query()->whereKey($status->getKey())->exists())->toBeFalse();
});

it('never deletes the Owner and Admin roles, and deletes others only with permission', function (array $permissions, array $left) {
    actingWithCrmPermissions(...$permissions);

    bulkDelete(livewire(ListRoles::class), Role::query()->whereIn('name', ['Owner', 'Admin', 'Manager'])->get()->all());

    expect(Role::query()->whereIn('name', ['Owner', 'Admin', 'Manager'])->orderBy('name')->pluck('name')->all())->toBe($left);
})->with([
    'view only' => [['view crm roles'], ['Admin', 'Manager', 'Owner']],
    'view and delete' => [['view crm roles', 'delete crm roles'], ['Admin', 'Owner']],
]);

// Filament 4.16.2, 4.16.3, 5.11.2 and 5.11.3 ask this and not canEdit().
it('refuses to edit the Owner and Admin roles however Filament asks', function (string $name) {
    actingWithCrmPermissions('view crm roles', 'edit crm roles', 'delete crm roles');
    $role = Role::findByName($name);

    expect(RoleResource::getEditAuthorizationResponse($role)->denied())->toBeTrue()
        ->and(RoleResource::getDeleteAuthorizationResponse($role)->denied())->toBeTrue();

    livewire(EditRole::class, ['record' => $role->getKey()])->assertForbidden();
})->with(['Owner', 'Admin']);

it('has no bulk delete that skips the check', function () {
    $unchecked = [];

    foreach (Finder::create()->files()->name('*.php')->in(__DIR__ . '/../../src') as $file) {
        if (preg_match('/DeleteBulkAction::make\(\)(?!->authorizeIndividualRecords\(\))/', $file->getContents())) {
            $unchecked[] = $file->getRelativePathname();
        }
    }

    expect($unchecked)->toBe([]);
});
