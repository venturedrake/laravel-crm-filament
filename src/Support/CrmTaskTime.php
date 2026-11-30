<?php

namespace VentureDrake\LaravelCrmFilament\Support;

use Filament\Forms\Components\DateTimePicker;
use VentureDrake\LaravelCrm\Support\CrmTimezone;

/**
 * Task start_at / due_at on the CRM clock.
 *
 * Core 2.7.3 casts both columns with CrmLocalDateTime: they hold wall-clock time
 * in the CRM timezone (CrmTimezone), reading gives a Carbon in that zone, and an
 * offset-less string written to them is stored as CRM wall time unchanged.
 *
 * Filament's DateTimePicker dehydrates to an app-timezone string with no offset,
 * which the cast would then store as if it were CRM wall time -- every save would
 * move the task by the difference between the two zones. The picker below shows
 * and accepts CRM wall time (as core's datetime-local inputs do) and dehydrates
 * with an explicit offset, which the cast converts, so the round trip is exact.
 *
 * Queries that compare one of these columns with "now" must use now() / today()
 * from here, not the app-timezone helpers.
 */
class CrmTaskTime
{
    public static function picker(string $name): DateTimePicker
    {
        return DateTimePicker::make($name)
            ->timezone(fn (): string => CrmTimezone::name())
            ->format('Y-m-d H:i:sP');
    }

    /**
     * The current instant as CRM wall time, for a query binding.
     */
    public static function now(): string
    {
        return CrmTimezone::wallClock(now());
    }

    /**
     * Today's date on the CRM clock, for a whereDate() binding.
     */
    public static function today(): string
    {
        return CrmTimezone::now()->toDateString();
    }
}
