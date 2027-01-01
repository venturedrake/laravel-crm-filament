<?php

namespace VentureDrake\LaravelCrmFilament\Support;

use Filament\Forms\Components\Placeholder;
use Illuminate\Support\HtmlString;
use VentureDrake\LaravelCrm\Models\SmsCampaign;
use VentureDrake\LaravelCrm\Sms\SmsCampaignMessage;

/**
 * The warning for placeholders an SMS cannot fill in, such as {email}: they
 * reach the customer as they are written (core 2.8.0, #182).
 */
class SmsPlaceholders
{
    public static function warning(?string $body): ?string
    {
        $unsupported = SmsCampaignMessage::unsupportedPlaceholders((string) $body);

        return $unsupported === []
            ? null
            : __('laravel-crm::lang.sms_unsupported_placeholders', ['placeholders' => implode(', ', $unsupported)]);
    }

    /**
     * The warning for a campaign's own page, while it can still be stopped:
     * once it is sent there is nothing left to correct.
     */
    public static function campaignWarning(SmsCampaign $campaign): ?string
    {
        return $campaign->isEditable() || $campaign->isCancellable()
            ? static::warning($campaign->getAttribute('body'))
            : null;
    }

    public static function html(?string $warning): ?HtmlString
    {
        return $warning === null
            ? null
            : new HtmlString('<div role="alert" style="font-size:0.875rem;color:var(--warning-600,#d97706);">' . e($warning) . '</div>');
    }

    /**
     * The warning under a form's `body` field, which has to be live.
     */
    public static function notice(): Placeholder
    {
        return Placeholder::make('unsupported_placeholders')
            ->hiddenLabel()
            ->content(fn ($get): ?HtmlString => static::html(static::warning($get('body'))))
            ->visible(fn ($get): bool => static::warning($get('body')) !== null)
            ->columnSpanFull();
    }
}
