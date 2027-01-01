<?php

namespace VentureDrake\LaravelCrmFilament\Support;

use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;
use VentureDrake\LaravelCrm\Support\Money;

/**
 * Dashboard totals, one per currency.
 *
 * The CRM has no exchange rates, so amounts in different currencies are never
 * added together. The rules are those of core 2.8.0's Dashboard component,
 * whose helpers are protected: the CRM currency comes first and the others
 * alphabetically, a currency that comes to nothing is left out, and a record
 * saved without a currency counts as the CRM currency.
 *
 * Amounts are as stored: x 100 in every currency.
 */
class CurrencyTotals
{
    /**
     * The code a stored currency is counted under, or the CRM currency for a
     * blank one.
     */
    public static function code(?string $currency = null): string
    {
        return strtoupper(trim((string) $currency))
            ?: (strtoupper(trim(Money::crmCurrency())) ?: 'USD');
    }

    /**
     * Sum a money column per currency; zero in the CRM currency when there is
     * nothing to sum.
     *
     * @return array<string, int>
     */
    public static function sum(Builder $query, string $column): array
    {
        $rows = $query->toBase()
            ->select('currency')
            ->selectRaw(sprintf('SUM(%s) as currency_total', $query->getQuery()->getGrammar()->wrap($column)))
            ->groupBy('currency')
            ->get();

        $totals = [];

        foreach ($rows as $row) {
            $code = self::code($row->currency);
            $totals[$code] = ($totals[$code] ?? 0) + (int) $row->currency_total;
        }

        return self::sort(array_filter($totals)) ?: [self::code() => 0];
    }

    /**
     * Chart series keyed by currency: those with nothing to draw dropped, or a
     * flat one in the CRM currency when that is all of them.
     *
     * @param  array<string, array<int|string, int>>  $series
     * @param  array<int|string, int>  $empty
     * @return array<string, array<int|string, int>>
     */
    public static function series(array $series, array $empty): array
    {
        return self::sort(array_filter($series, fn (array $values): bool => array_filter($values) !== []))
            ?: [self::code() => $empty];
    }

    /**
     * Order an array keyed by currency: the CRM currency first, then
     * alphabetically.
     *
     * @template TValue
     *
     * @param  array<string, TValue>  $byCurrency
     * @return array<string, TValue>
     */
    public static function sort(array $byCurrency): array
    {
        ksort($byCurrency);

        $crmCurrency = self::code();

        return isset($byCurrency[$crmCurrency])
            ? [$crmCurrency => $byCurrency[$crmCurrency]] + $byCurrency
            : $byCurrency;
    }

    /**
     * Whether a chart has to name its currencies: only when one of them is not
     * the CRM's.
     *
     * @param  array<int, string>  $currencies
     */
    public static function hasOther(array $currencies): bool
    {
        return array_diff($currencies, [self::code()]) !== [];
    }

    /**
     * Stored amounts as the major units a chart plots.
     *
     * @param  array<int|string, int>  $stored
     * @return array<int, float>
     */
    public static function chartAmounts(array $stored): array
    {
        return array_map(fn (int $cents): float => round($cents / 100, 2), array_values($stored));
    }

    /**
     * Totals as text for a stat, one amount per line.
     *
     * @param  array<string, int>  $totals
     */
    public static function display(array $totals): string | Htmlable
    {
        $amounts = array_map(
            fn (string $currency): string => (string) MoneyForm::display($totals[$currency], $currency),
            array_keys($totals),
        );

        // A currency is free text on some records, so it is escaped.
        return count($amounts) === 1
            ? $amounts[0]
            : new HtmlString(implode('<br>', array_map(e(...), $amounts)));
    }
}
