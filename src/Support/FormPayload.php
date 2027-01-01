<?php

namespace VentureDrake\LaravelCrmFilament\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Fluent;
use VentureDrake\LaravelCrm\Support\LineAmount;
use VentureDrake\LaravelCrm\Support\Money;

/**
 * Wraps Filament form-data arrays as Fluent objects so they satisfy the
 * `$request->property` access shape expected by the existing CRM services
 * (e.g. LeadService::create($request)).
 *
 * Per the plugin plan ("Open questions" #1, Option A): shape Filament form
 * output to match existing service signatures.
 */
final class FormPayload
{
    public static function wrap(array $data): Fluent
    {
        return new Fluent($data);
    }

    /**
     * Wrap a deal, quote, order or purchase order form, with each line's
     * amount rounded to what the document's currency can hold.
     *
     * Those services store the posted amount as it is. A line the user did
     * not touch can still carry a fraction of a yen - it was saved before
     * core 2.7.9 - and core's own form rounds every line on save too
     * (ModelProducts::prepareForSave()). Invoices do not need this:
     * InvoiceService prices each line itself.
     *
     * The unit price is sent as it is. Since core 2.8.0 the forms refuse one
     * the currency cannot hold, so only a deal, or an order keeping its quote's
     * price, has a fraction (0.50 yen), rounded once it is multiplied.
     */
    public static function document(array $data): Fluent
    {
        $currency = $data['currency'] ?? null;

        if (filled($currency) && Money::storedStep($currency) > 1) {
            foreach ($data['products'] ?? [] as $key => $row) {
                if (filled($row['amount'] ?? null)) {
                    $data['products'][$key]['amount'] = MoneyForm::centsToForm(self::lineAmountCents($row, $currency));
                }
            }
        }

        return self::wrap($data);
    }

    /**
     * A row's amount in cents, rounded to the currency.
     *
     * An amount that is the price x quantity to the cent is worked out again
     * rather than rounded a second time: 1.5 x 100.33 yen is 150.495, so 150,
     * but stored as 150.50 it would round to 151 and fail core's CheckAmount,
     * which hides Accept and Reject on a quote.
     *
     * @param  array<string, mixed>  $row
     */
    public static function lineAmountCents(array $row, ?string $currency): int
    {
        // Deal's lines call it `price`.
        $price = Money::toInteger($row['unit_price'] ?? $row['price'] ?? null);
        $quantity = $row['quantity'] ?? null;

        if ($price !== null && LineAmount::amountCents($price, $quantity) === Money::toInteger($row['amount'] ?? null)) {
            return LineAmount::amountCents($price, $quantity, $currency);
        }

        return Money::toInteger($row['amount'] ?? null, $currency) ?? 0;
    }

    /**
     * Wrap form data as a real Request, for core services that call
     * `$request->input()` as well as `$request->property`. Core 2.7.8's
     * `OrganizationService::createFromRelated()` reads the address with
     * `input()`, which Fluent does not have: on a Fluent the call falls
     * through to `__call()`, returns the Fluent itself, and core's
     * `(string)` cast throws.
     */
    public static function request(array $data): Request
    {
        return Request::create('/', 'POST', $data);
    }
}
