<?php

namespace VentureDrake\LaravelCrmFilament\Support;

use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Illuminate\Contracts\Mail\Mailable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mime\Exception\ExceptionInterface as MimeExceptionInterface;
use VentureDrake\LaravelCrm\Http\Rules\EmailAddressList;
use VentureDrake\LaravelCrm\Models\Person;

/**
 * The parts the quote, invoice and purchase-order Send modals share, as core
 * 2.7.0's QuoteSend / InvoiceSend / PurchaseOrderSend do them.
 *
 *  - The To field takes one or more addresses separated by commas or
 *    semicolons, each checked (`EmailAddressList`), so a bad address is a
 *    field error before the PDF is rendered rather than a 500 from Symfony
 *    Mime when the mailable sets its To header.
 *  - A transport or MIME failure is logged and shown as a danger
 *    notification, and the modal stays open with what was typed.
 */
class DocumentMail
{
    /**
     * When the contact has several addresses and none is primary there is
     * nothing to start the field on, so the hint lists them (core 2.8.0).
     *
     * @param  \Closure(): ?string  $default
     */
    public static function toField(\Closure $default, ?Person $person = null): TextInput
    {
        return TextInput::make('to')
            ->label(__('laravel-crm-filament::labels.campaign.to'))
            ->helperText(fn (): string => static::toHint($person))
            ->required()
            ->rule(new EmailAddressList)
            ->default($default);
    }

    protected static function toHint(?Person $person): string
    {
        $hint = __('laravel-crm-filament::labels.send.to_hint');

        if ($person === null || $person->getPrimaryEmail()) {
            return $hint;
        }

        $addresses = $person->getRelationValue('emails')->pluck('address')->filter()->unique();

        return $addresses->isEmpty()
            ? $hint
            : ucfirst(__('laravel-crm::lang.no_primary_email_choose')) . ' ' . $addresses->implode(', ') . '. ' . $hint;
    }

    /**
     * The addresses typed into the To field.
     *
     * @return list<string>
     */
    public static function recipients(?string $to): array
    {
        return EmailAddressList::parse($to);
    }

    /**
     * Send $mailable, or tell the user why it did not go and halt $action.
     *
     * Returns only when the mail was handed to the transport; the caller then
     * records the document as sent.
     */
    public static function sendOrHalt(Mailable $mailable, ?Action $action, string $type, Model $record): void
    {
        try {
            Mail::send($mailable);
        } catch (TransportExceptionInterface | MimeExceptionInterface $exception) {
            Log::error("[laravel-crm-filament] {$type} send failed", [
                'exception' => $exception,
                "{$type}_id" => $record->getKey(),
            ]);

            Notification::make()
                ->danger()
                ->title(ucfirst(__('laravel-crm::lang.email_could_not_be_sent', [
                    'reason' => Str::limit($exception->getMessage(), 150),
                ])))
                ->persistent()
                ->send();

            $action?->halt();

            throw $exception;
        }
    }
}
