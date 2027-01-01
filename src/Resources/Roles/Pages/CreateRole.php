<?php

namespace VentureDrake\LaravelCrmFilament\Resources\Roles\Pages;

use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use VentureDrake\LaravelCrm\Services\RoleService;
use VentureDrake\LaravelCrmFilament\Concerns\SurfacesServiceValidation;
use VentureDrake\LaravelCrmFilament\Resources\Roles\RoleResource;

class CreateRole extends CreateRecord
{
    use SurfacesServiceValidation;

    protected static string $resource = RoleResource::class;

    /**
     * Through core's service, which marks the role as the CRM's - the list
     * shows no others - and refuses a name that is taken.
     */
    protected function handleRecordCreation(array $data): Model
    {
        return $this->surfacingServiceFieldErrors(fn (): Model => app(RoleService::class)->create([
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            // Not in $data: Filament saves a relationship field by itself,
            // after this. Validated by now against the CRM's permissions.
            'permissions' => $this->form->getRawState()['permissions'] ?? [],
        ]));
    }
}
