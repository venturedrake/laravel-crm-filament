<?php

namespace VentureDrake\LaravelCrmFilament\Resources\PurchaseOrders\Pages;

use Filament\Actions;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use VentureDrake\LaravelCrm\Models\Organization;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Models\PurchaseOrder;
use VentureDrake\LaravelCrm\Services\PersonService;
use VentureDrake\LaravelCrm\Services\PurchaseOrderService;
use VentureDrake\LaravelCrmFilament\Concerns\Forms\LineItemsRepeater;
use VentureDrake\LaravelCrmFilament\Concerns\Forms\PurchaseOrderDeliverySection;
use VentureDrake\LaravelCrmFilament\Concerns\RefreshesMoneyTotalsAfterSave;
use VentureDrake\LaravelCrmFilament\Concerns\SurfacesServiceValidation;
use VentureDrake\LaravelCrmFilament\Resources\PurchaseOrders\PurchaseOrderResource;
use VentureDrake\LaravelCrmFilament\Support\FormPayload;
use VentureDrake\LaravelCrmFilament\Support\MoneyForm;

class EditPurchaseOrder extends EditRecord
{
    use Concerns\HasPurchaseOrderSendAction;
    use RefreshesMoneyTotalsAfterSave;
    use SurfacesServiceValidation;

    protected static string $resource = PurchaseOrderResource::class;

    /**
     * Core's services already run in a transaction; this one also covers
     * the contact links and custom field values saved around them.
     */
    protected ?bool $hasDatabaseTransactions = true;

    protected function getHeaderActions(): array
    {
        return [
            Actions\ViewAction::make()
                ->button()
                ->hiddenLabel()
                ->icon('heroicon-m-eye'),
            $this->purchaseOrderSendAction(),
            Actions\DeleteAction::make()
                ->button()
                ->hiddenLabel()
                ->icon('heroicon-m-trash'),
        ];
    }

    /**
     * The form has no discount or adjustment (MoneyTotalsRow::make(withAdjustments: false)).
     *
     * @return list<string>
     */
    protected function moneyTotalsStatePaths(): array
    {
        return ['sub_total', 'tax', 'total'];
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        /** @var PurchaseOrder $po */
        $po = $this->record;

        foreach (['discount', 'tax', 'total'] as $field) {
            $value = $data[$field] ?? null;
            if ($value !== null) {
                $data[$field] = MoneyForm::centsToForm($value);
            }
        }

        // The columns are `subtotal` and `adjustments`; the form's fields are
        // `sub_total` and `adjustment`.
        $data['sub_total'] = MoneyForm::centsToForm($data['subtotal'] ?? null);
        $data['adjustment'] = MoneyForm::centsToForm($data['adjustments'] ?? null);

        // Core 2.7.0 calls pickup `pickup` (the panel used to save `collect`),
        // and its edit form starts on the PO's own copy of its address, which
        // PurchaseOrderService leaves alone when the same id comes back.
        $data['delivery_type'] = PurchaseOrderDeliverySection::normalizeType($data['delivery_type'] ?? null);
        $data['delivery_address'] = PurchaseOrderDeliverySection::currentAddressId($po);

        $data['products'] = $po->purchaseOrderLines()
            ->orderBy('order')
            ->orderBy('id')
            ->get()
            ->map(fn ($line) => [
                'purchase_order_line_id' => $line->id,
                'order_product_id' => $line->order_product_id,
                'id' => $line->product_id,
                'product_variation_id' => $line->product_variation_id,
                'quantity' => $line->quantity,
                'unit_price' => MoneyForm::centsToForm($line->price) ?? 0,
                'tax_amount' => MoneyForm::centsToForm($line->tax_amount) ?? 0,
                'amount' => MoneyForm::centsToForm($line->amount) ?? 0,
                'comments' => $line->comments,
            ])
            ->all();

        $data = LineItemsRepeater::withPricesInCurrency($data);

        return PurchaseOrderResource::loadCrmCustomFieldsInto($data, $this->getRecord());
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var PurchaseOrder $record */
        // A cleared select arrives as null and must unlink; only a field the
        // form did not submit at all keeps the current link.
        $person = array_key_exists('person_id', $data)
            ? Person::find($data['person_id'])
            : $record->person;
        $organization = array_key_exists('organization_id', $data)
            ? Organization::find($data['organization_id'])
            : $record->organization;

        // Saved together, the person and organization become related
        // contacts of each other, as core 2.5.0 does (#94).
        app(PersonService::class)->linkToOrganization($person, $organization);

        $this->surfacingServiceValidation(
            fn () => app(PurchaseOrderService::class)->update(
                FormPayload::document($data),
                $record,
                $person,
                $organization,
            ),
        );

        PurchaseOrderResource::saveCrmCustomFields($data, $record);

        return $record->refresh();
    }

    protected function getAllRelationManagers(): array
    {
        return [];
    }
}
