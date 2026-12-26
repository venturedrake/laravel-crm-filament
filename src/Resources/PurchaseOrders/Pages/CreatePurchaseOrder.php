<?php

namespace VentureDrake\LaravelCrmFilament\Resources\PurchaseOrders\Pages;

use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use VentureDrake\LaravelCrm\Models\Organization;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Services\PersonService;
use VentureDrake\LaravelCrm\Services\PurchaseOrderService;
use VentureDrake\LaravelCrmFilament\Concerns\SurfacesServiceValidation;
use VentureDrake\LaravelCrmFilament\Resources\PurchaseOrders\PurchaseOrderResource;
use VentureDrake\LaravelCrmFilament\Support\FormPayload;
use VentureDrake\LaravelCrmFilament\Support\XeroPushNotification;

class CreatePurchaseOrder extends CreateRecord
{
    use SurfacesServiceValidation;

    protected static string $resource = PurchaseOrderResource::class;

    /**
     * Core's services already run in a transaction; this one also covers
     * the contact links and custom field values saved around them.
     */
    protected ?bool $hasDatabaseTransactions = true;

    protected function handleRecordCreation(array $data): Model
    {
        $person = isset($data['person_id']) ? Person::find($data['person_id']) : null;
        $organization = isset($data['organization_id']) ? Organization::find($data['organization_id']) : null;

        // Saved together, the person and organization become related
        // contacts of each other, as core 2.5.0 does (#94).
        app(PersonService::class)->linkToOrganization($person, $organization);

        // Resolved once, so the Xero push warning can be read off the same
        // instance after create().
        $purchaseOrderService = app(PurchaseOrderService::class);

        // Core 2.7.6 pushes the new document to Xero inside the save: a
        // rejection rolls everything back and is shown by the trait.
        $record = $this->surfacingServiceValidation(
            fn () => $purchaseOrderService->create(FormPayload::document($data), $person, $organization),
        );

        // Saved, but not sent to Xero (`laravel-crm.xero.require_push` off).
        XeroPushNotification::warning($purchaseOrderService->xeroPushWarning());

        PurchaseOrderResource::saveCrmCustomFields($data, $record);

        return $record;
    }
}
