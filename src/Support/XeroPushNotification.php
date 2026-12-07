<?php

namespace VentureDrake\LaravelCrmFilament\Support;

use Filament\Notifications\Notification;
use VentureDrake\LaravelCrm\Exceptions\XeroPushFailed;

/**
 * Notifications for core 2.7.6's push of a new invoice or purchase order to
 * Xero, which runs inside the service's save.
 *
 * Refused: Xero rejected the document or could not be reached, and nothing
 * was saved. XeroPushFailed's message already says so, with the reason.
 *
 * Warning: `laravel-crm.xero.require_push` is off, so the document was saved
 * anyway; the service's xeroPushWarning() says it is not in Xero, and why.
 *
 * Both are persistent: the reason is often Xero's own validation message,
 * which takes longer to read than a toast stays up.
 */
class XeroPushNotification
{
    public static function refused(XeroPushFailed | string $failure): void
    {
        Notification::make()
            ->danger()
            ->title($failure instanceof XeroPushFailed ? $failure->getMessage() : $failure)
            ->persistent()
            ->send();
    }

    public static function warning(?string $warning): void
    {
        if ($warning === null || $warning === '') {
            return;
        }

        Notification::make()
            ->warning()
            ->title($warning)
            ->persistent()
            ->send();
    }
}
