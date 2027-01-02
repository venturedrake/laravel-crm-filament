<?php

namespace VentureDrake\LaravelCrmFilament\Resources\Roles\Pages;

use Filament\Actions;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\PermissionRegistrar;
use VentureDrake\LaravelCrm\Models\Role;
use VentureDrake\LaravelCrmFilament\Resources\Roles\RoleResource;

class EditRole extends EditRecord
{
    protected static string $resource = RoleResource::class;

    /**
     * Before Filament 4.17.5 and 5.12.5 the permissions are saved before
     * mutateFormDataBeforeSave() is called, so refusing the name has to undo
     * them.
     */
    protected ?bool $hasDatabaseTransactions = true;

    protected function getHeaderActions(): array
    {
        return [Actions\DeleteAction::make()];
    }

    /**
     * Not through core's RoleService::update(), which refuses a role that has
     * users; the panel lets those be edited. Only its check of the name is
     * made here, on the name as it will be saved.
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        /** @var Role $role */
        $role = $this->getRecord();

        // A role whose name another one already has can still be edited.
        if ($data['name'] !== $role->getAttribute('name') && RoleResource::isNameTaken($data['name'], $role)) {
            throw ValidationException::withMessages([
                'data.name' => ucfirst(__('laravel-crm::lang.role_name_taken')),
            ]);
        }

        return $data;
    }

    /**
     * Saving the role clears the permission cache before the transaction is
     * committed. A request in between would cache the old permissions again,
     * so it is cleared once more after the commit.
     */
    protected function afterSave(): void
    {
        DB::afterCommit(fn () => app(PermissionRegistrar::class)->forgetCachedPermissions());
    }
}
