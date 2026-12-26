<?php

namespace VentureDrake\LaravelCrmFilament\Resources\Orders\Pages\Concerns;

use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use VentureDrake\LaravelCrm\Exceptions\XeroPushFailed;
use VentureDrake\LaravelCrm\Models\Order;
use VentureDrake\LaravelCrm\Models\OrderProduct;
use VentureDrake\LaravelCrm\Models\Organization;
use VentureDrake\LaravelCrm\Models\PurchaseOrder;
use VentureDrake\LaravelCrm\Services\PurchaseOrderService;
use VentureDrake\LaravelCrm\Support\LineAmount;
use VentureDrake\LaravelCrm\Support\Money;
use VentureDrake\LaravelCrm\Support\Quantity;
use VentureDrake\LaravelCrmFilament\Resources\PurchaseOrders\PurchaseOrderResource;
use VentureDrake\LaravelCrmFilament\Support\EncryptedContactSearch;
use VentureDrake\LaravelCrmFilament\Support\FormPayload;
use VentureDrake\LaravelCrmFilament\Support\LineItemVariation;
use VentureDrake\LaravelCrmFilament\Support\MoneyForm;
use VentureDrake\LaravelCrmFilament\Support\XeroPushNotification;

/**
 * Convert-to-PurchaseOrder action on the Order view page.
 *
 * Mirrors base's `laravel-crm.purchase-orders.store-multiple`
 * (PurchaseOrderController@storeMultiple): the user picks which order lines to
 * raise, optionally splits them per supplier, and one purchase order is created
 * per supplier group. Base collects the supplier as a per-line `organization_id`
 * in its Livewire form and skips lines with none; here the unassigned lines are
 * still raised, as a single purchase order against the order's own person /
 * organization, so no selected line is silently dropped.
 *
 * Line pricing picks the product's supplier price (cost_per_unit) when
 * available, falling back to the unit_price (the line variation's own, in the
 * order currency, when it has one, else the product's default price) and then
 * to the order line's own price.
 */
trait HasOrderConvertToPurchaseOrderAction
{
    protected function orderConvertToPurchaseOrderAction(): Action
    {
        return Action::make('convertToPurchaseOrder')
            ->label(__('laravel-crm-filament::labels.actions.convert_to_purchase_order'))
            ->icon('heroicon-o-clipboard-document-list')
            ->color('success')
            ->modalHeading('Create purchase order from order')
            ->modalDescription('Copies the selected line items using each product\'s supplier price (or unit price as fallback).')
            ->modalSubmitActionLabel(__('laravel-crm-filament::labels.actions.create_purchase_orders'))
            ->schema(fn (Order $record): array => $this->purchaseOrderConversionSchema($record))
            ->action(function (Order $record, array $data, PurchaseOrderService $purchaseOrderService): void {
                $payloads = $this->buildPurchaseOrderPayloadsFromOrder($record, $data);

                if ($payloads === []) {
                    Notification::make()
                        ->title(__('laravel-crm-filament::labels.notifications.no_line_items_selected'))
                        ->warning()
                        ->send();

                    return;
                }

                $purchaseOrders = [];
                $warnings = [];

                foreach ($payloads as $payload) {
                    $supplier = $payload['organization_id']
                        ? Organization::find($payload['organization_id'])
                        : null;

                    // Core 2.7.6 pushes each purchase order to Xero inside its
                    // own save. As core's storeMultiple does, the first one
                    // Xero refuses stops the run: that one rolls back, and the
                    // ones already created stay, as they are already in Xero.
                    try {
                        $purchaseOrders[] = $purchaseOrderService->create(
                            FormPayload::wrap($payload),
                            $supplier ? null : $record->person,
                            $supplier ?? $record->organization,
                        );
                    } catch (XeroPushFailed $e) {
                        $this->notifyPurchaseOrderRunStopped($purchaseOrders, $e);

                        return;
                    }

                    if ($warning = $purchaseOrderService->xeroPushWarning()) {
                        $warnings[] = $warning;
                    }
                }

                $first = $purchaseOrders[0];
                $url = PurchaseOrderResource::getUrl('view', ['record' => $first]);

                Notification::make()
                    ->title(count($purchaseOrders) === 1
                        ? 'Purchase order ' . $first->purchase_order_id . ' created'
                        : count($purchaseOrders) . ' purchase orders created')
                    ->body('Order converted to purchase order.')
                    ->success()
                    ->actions([
                        Action::make('open')
                            ->label(__('laravel-crm-filament::labels.actions.open_purchase_order'))
                            ->url($url),
                    ])
                    ->send();

                foreach ($warnings as $warning) {
                    XeroPushNotification::warning($warning);
                }
            });
    }

    /**
     * Xero refused a purchase order part way through the run. With none
     * created yet that is the plain refusal; otherwise the notification says
     * how many were created, and links the first.
     *
     * @param  array<int, PurchaseOrder>  $created
     */
    protected function notifyPurchaseOrderRunStopped(array $created, XeroPushFailed $failure): void
    {
        if ($created === []) {
            XeroPushNotification::refused($failure);

            return;
        }

        Notification::make()
            ->title(__('laravel-crm-filament::labels.notifications.purchase_orders_stopped_at_xero', ['count' => count($created)]))
            ->body(__('laravel-crm-filament::labels.notifications.purchase_orders_stopped_at_xero_body', ['reason' => $failure->getMessage()]))
            ->danger()
            ->persistent()
            ->actions([
                Action::make('open')
                    ->label(__('laravel-crm-filament::labels.actions.open_purchase_order'))
                    ->url(PurchaseOrderResource::getUrl('view', ['record' => $created[0]])),
            ])
            ->send();
    }

    /**
     * Modal schema: which order lines to raise, whether to split them per
     * supplier, and — when splitting — the supplier for each selected line.
     *
     * @return array<int, mixed>
     */
    protected function purchaseOrderConversionSchema(Order $record): array
    {
        $options = $this->purchaseOrderLineOptions($record);

        return [
            CheckboxList::make('line_items')
                ->label(__('laravel-crm-filament::labels.money.line_items'))
                ->options($options)
                ->default(array_keys($options))
                ->bulkToggleable()
                ->columns(1)
                ->required(),

            Toggle::make('split_by_supplier')
                ->label(__('laravel-crm-filament::labels.actions.split_by_supplier'))
                ->helperText(__('laravel-crm-filament::labels.misc.split_by_supplier_helper'))
                ->default(false)
                ->live(),

            Section::make(__('laravel-crm-filament::labels.money.suppliers'))
                ->schema(array_map(
                    fn (int $orderProductId, string $label) => Select::make('suppliers.' . $orderProductId)
                        ->label($label)
                        ->options(fn () => EncryptedContactSearch::organizationOptions(null))
                        ->searchable()
                        ->preload(),
                    array_map('intval', array_keys($options)),
                    array_values($options),
                ))
                ->visible(fn (Get $get): bool => (bool) $get('split_by_supplier')),
        ];
    }

    /**
     * Order line options keyed by order product id, as
     * "Product — Variation × quantity" (falling back to the line id when the
     * product has been deleted).
     *
     * @return array<int, string>
     */
    protected function purchaseOrderLineOptions(Order $record): array
    {
        $options = [];

        foreach ($record->orderProducts()->orderBy('order')->orderBy('id')->get() as $orderProduct) {
            $name = $orderProduct->displayName() ?: '#' . $orderProduct->id;

            // Quantity::format drops trailing zeros, so 2.000 reads "2"
            // and 3.500 reads "3.5" — a (float) cast renders 3.5 as "3.5" but
            // 0.1+0.2 as "0.30000000000000004".
            $options[$orderProduct->id] = $name . ' × ' . Quantity::format($orderProduct->quantity);
        }

        return $options;
    }

    /**
     * One payload per supplier group. With `split_by_supplier` off (or with no
     * supplier chosen for any line) that is a single payload holding every
     * selected line; with it on, the selected lines are grouped by their chosen
     * supplier organization, with the unassigned lines forming their own group.
     *
     * @param  array<string, mixed>  $data  the modal payload
     * @return array<int, array<string, mixed>>
     */
    protected function buildPurchaseOrderPayloadsFromOrder(Order $record, array $data = []): array
    {
        $selected = array_key_exists('line_items', $data) && $data['line_items'] !== null
            ? array_map('intval', (array) $data['line_items'])
            : null;

        $splitBySupplier = (bool) ($data['split_by_supplier'] ?? false);

        /** @var array<int|string, mixed> $supplierIds */
        $supplierIds = (array) ($data['suppliers'] ?? []);

        $groups = [];

        foreach ($record->orderProducts()->orderBy('order')->orderBy('id')->get() as $orderProduct) {
            if ($selected !== null && ! in_array((int) $orderProduct->id, $selected, true)) {
                continue;
            }

            $supplierId = $splitBySupplier
                ? ($supplierIds[$orderProduct->id] ?? null)
                : null;

            // '' groups every line with no supplier into a single purchase
            // order raised against the order's own person / organization.
            $key = ($supplierId === null || $supplierId === '') ? '' : (int) $supplierId;

            $groups[$key][] = $this->purchaseOrderLineFromOrderProduct($orderProduct, $record->currency);
        }

        $payloads = [];

        foreach ($groups as $key => $products) {
            $payloads[] = array_merge(
                $this->purchaseOrderHeaderFromOrder($record),
                [
                    'organization_id' => $key === '' ? null : (int) $key,
                    'products' => $products,
                ],
            );
        }

        return $payloads;
    }

    /**
     * Purchase order header fields shared by every group.
     *
     * @return array<string, mixed>
     */
    protected function purchaseOrderHeaderFromOrder(Order $record): array
    {
        return [
            'order_id' => $record->id,
            'reference' => $record->reference,
            'issue_date' => now(),
            'delivery_date' => now()->addDays(14),
            'currency' => $record->currency,
            'delivery_type' => 'pickup',
            'delivery_instructions' => null,
            'terms' => null,
            'user_owner_id' => $record->user_owner_id,
            // Totals deliberately left blank; PurchaseOrderService recomputes
            // them from $products when $request->total is empty.
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function purchaseOrderLineFromOrderProduct(OrderProduct $orderProduct, ?string $currency = null): array
    {
        $unitPrice = $this->resolveSupplierUnitPrice($orderProduct, $currency);

        return [
            'id' => $orderProduct->product_id,
            'product_variation_id' => $orderProduct->product_variation_id,
            'order_product_id' => $orderProduct->id,
            'quantity' => $orderProduct->quantity,
            'unit_price' => $unitPrice,
            // Only the amount is rounded to the currency, not the unit price
            // it is worked out from: 1000 x 0.50 yen is 500, not 1000.
            'amount' => (float) MoneyForm::centsToForm(LineAmount::amountCents(Money::toInteger($unitPrice) ?? 0, $orderProduct->quantity, $currency)),
            'comments' => $orderProduct->comments,
        ];
    }

    private function resolveSupplierUnitPrice(OrderProduct $orderProduct, ?string $currency): float
    {
        return LineItemVariation::supplierUnitPrice(
            $orderProduct->product_id,
            $orderProduct->product_variation_id,
            $currency,
            $orderProduct->price,
        );
    }
}
