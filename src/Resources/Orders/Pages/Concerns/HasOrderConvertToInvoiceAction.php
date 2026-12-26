<?php

namespace VentureDrake\LaravelCrmFilament\Resources\Orders\Pages\Concerns;

use Filament\Actions\Action;
use Filament\Notifications\Notification;
use VentureDrake\LaravelCrm\Exceptions\XeroPushFailed;
use VentureDrake\LaravelCrm\Models\InvoiceLine;
use VentureDrake\LaravelCrm\Models\Order;
use VentureDrake\LaravelCrm\Services\InvoiceService;
use VentureDrake\LaravelCrmFilament\Resources\Invoices\InvoiceResource;
use VentureDrake\LaravelCrmFilament\Support\FormPayload;
use VentureDrake\LaravelCrmFilament\Support\OrderDrawdownPrefill;
use VentureDrake\LaravelCrmFilament\Support\XeroPushNotification;

/**
 * Convert-to-Invoice action on Order view page. Offered while any order line
 * still has quantity left to invoice, so an order can be billed across
 * several invoices (core 2.7.0 shows its button until `invoiceComplete()`).
 * Each new invoice carries the remainder of every line and links
 * invoice.order_id.
 */
trait HasOrderConvertToInvoiceAction
{
    protected function orderConvertToInvoiceAction(): Action
    {
        return Action::make('convertToInvoice')
            ->label(__('laravel-crm-filament::labels.actions.convert_to_invoice'))
            ->icon('heroicon-o-receipt-percent')
            ->color('success')
            ->requiresConfirmation()
            ->modalHeading('Convert order to invoice')
            ->modalDescription('Creates a new invoice for the quantities still outstanding on this order.')
            ->visible(fn (Order $record): bool => OrderDrawdownPrefill::hasRemaining($record, InvoiceLine::class, 'invoice'))
            ->action(function (Order $record, InvoiceService $invoiceService): void {
                // Checked again here: another invoice may have taken the rest
                // since the page loaded, and an empty invoice is no use.
                if (! OrderDrawdownPrefill::hasRemaining($record->fresh() ?? $record, InvoiceLine::class, 'invoice')) {
                    Notification::make()
                        ->title(__('laravel-crm-filament::labels.notifications.nothing_left_to_invoice'))
                        ->body(__('laravel-crm-filament::labels.notifications.nothing_left_to_invoice_body'))
                        ->warning()
                        ->send();

                    return;
                }

                $payload = $this->buildInvoicePayloadFromOrder($record);

                // Core 2.7.6 pushes the invoice to Xero inside the save; a
                // refusal rolls it back, so nothing was created.
                try {
                    $invoice = $invoiceService->create(
                        FormPayload::wrap($payload),
                        $record->person,
                        $record->organization,
                    );
                } catch (XeroPushFailed $e) {
                    XeroPushNotification::refused($e);

                    return;
                }

                $url = InvoiceResource::getUrl('view', ['record' => $invoice]);

                Notification::make()
                    ->title('Invoice ' . $invoice->invoice_id . ' created')
                    ->body('Order converted successfully.')
                    ->success()
                    ->actions([
                        Action::make('open')
                            ->label(__('laravel-crm-filament::labels.actions.open_invoice'))
                            ->url($url),
                    ])
                    ->send();

                XeroPushNotification::warning($invoiceService->xeroPushWarning());
            });
    }

    protected function buildInvoicePayloadFromOrder(Order $record): array
    {
        // The remainder, not the full ordered quantity — see
        // OrderDrawdownPrefill. Totals are recomputed from the prefilled lines
        // so a partial invoice's header matches its own body.
        $products = OrderDrawdownPrefill::invoiceProducts($record);
        $totals = OrderDrawdownPrefill::totalsFor($products, $record->getAttribute('currency'));

        return [
            'order_id' => $record->id,
            'reference' => $record->reference,
            'issue_date' => now(),
            'due_date' => now()->addDays((int) (app('laravel-crm.settings')->get('invoice_due_days', 30))),
            'currency' => $record->currency,
            'terms' => null,
            'sub_total' => $totals['sub_total'],
            // Derived from the prefilled lines, not copied off the order: on a
            // partial conversion the order's own tax covers quantities this
            // invoice does not bill.
            'tax' => $totals['tax'],
            'total' => $totals['total'],
            'user_owner_id' => $record->user_owner_id,
            'products' => $products,
        ];
    }
}
