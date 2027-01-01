<?php

namespace VentureDrake\LaravelCrmFilament\Resources\Roles\Pages;

use Filament\Actions;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Validation\ValidationException;
use VentureDrake\LaravelCrm\Models\Role;
use VentureDrake\LaravelCrmFilament\Resources\Roles\RoleResource;

class EditRole extends EditRecord
{
    protected static string $resource = RoleResource::class;

    protected function getHeaderActions(): array
    {
        return [Actions\DeleteAction::make()];
    }

    /**
     * Not through core's RoleService::update(), which refuses a role that has
     * users; the panel lets those be edited. Only its check of the name is
     * made here, before anything is saved.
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
}
