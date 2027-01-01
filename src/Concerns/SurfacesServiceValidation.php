<?php

namespace VentureDrake\LaravelCrmFilament\Concerns;

use Filament\Notifications\Notification;
use Filament\Support\Exceptions\Halt;
use Illuminate\Validation\ValidationException;
use VentureDrake\LaravelCrm\Exceptions\XeroPushFailed;
use VentureDrake\LaravelCrmFilament\Support\XeroPushNotification;

/**
 * Show a save that a core service refused on a Filament page.
 *
 * Core 2.7.0's services refuse some saves themselves with a
 * ValidationException: a locked quote (`quote`), repricing a paid invoice
 * (`line_items`), a delivery line raised past its order line
 * (`products.N.quantity`) and a lead that is already converted (`lead_id`).
 * Those keys are not under the form's `data.*` state path, so Livewire put
 * them in the error bag where no field shows them and the save looked like it
 * did nothing.
 *
 * Core 2.7.6's InvoiceService and PurchaseOrderService also push a new
 * document to Xero inside the save, and throw XeroPushFailed when Xero
 * rejects it or cannot be reached. Its message already says the document was
 * not saved, and why.
 *
 * Either way the message goes out as a danger notification, and the page
 * halts with the transaction rolled back, so nothing the save did before the
 * service refused it (contacts linked, custom fields written) is kept and the
 * form keeps what was entered. Use it on pages with
 * `$hasDatabaseTransactions = true`.
 */
trait SurfacesServiceValidation
{
    /**
     * @template T
     *
     * @param  callable(): T  $save
     * @return T
     *
     * @throws Halt
     */
    protected function surfacingServiceValidation(callable $save): mixed
    {
        try {
            return $save();
        } catch (ValidationException $exception) {
            Notification::make()
                ->danger()
                ->title(self::firstServiceValidationMessage($exception))
                ->persistent()
                ->send();

            throw (new Halt)->rollBackDatabaseTransaction();
        } catch (XeroPushFailed $exception) {
            XeroPushNotification::refused($exception);

            throw (new Halt)->rollBackDatabaseTransaction();
        }
    }

    /**
     * Put the errors of a core service on the form's own fields: RoleService
     * reports a taken name under `name`, and the field is at `data.name`.
     * For a service whose error keys are this form's field names.
     *
     * @template T
     *
     * @param  callable(): T  $save
     * @return T
     *
     * @throws ValidationException
     */
    protected function surfacingServiceFieldErrors(callable $save): mixed
    {
        try {
            return $save();
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(
                collect($exception->errors())
                    ->mapWithKeys(fn (array $messages, string $field): array => ["data.{$field}" => $messages])
                    ->all(),
            );
        }
    }

    public static function firstServiceValidationMessage(ValidationException $exception): string
    {
        $messages = $exception->errors();
        $first = reset($messages);

        return is_array($first) && $first !== [] ? (string) reset($first) : $exception->getMessage();
    }
}
