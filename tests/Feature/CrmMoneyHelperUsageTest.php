<?php

/**
 * Every CRM amount is stored x 100, whatever the currency, but cknow's money()
 * reads an integer in the currency's own ISO minor units: yen come out 100x too
 * big and Kuwaiti dinar 10x too small (core #171). Core's crm_money() rescales
 * first, so nothing in the panel may call money() directly.
 */
const BARE_MONEY_CALL = '/(?<![\w$>:\\\\])\\\\?money\s*\(/';

/**
 * @return array<string, string> relative path => source without comments
 */
function moneyHelperSources(): array
{
    $root = dirname(__DIR__, 2);
    $sources = [];

    foreach (['src', 'resources'] as $directory) {
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root . '/' . $directory, FilesystemIterator::SKIP_DOTS)
        );

        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $path = $file->getPathname();

            $sources[substr($path, strlen($root) + 1)] = str_ends_with($path, '.blade.php')
                ? (string) preg_replace('/\{\{--.*?--\}\}/s', '', (string) file_get_contents($path))
                : php_strip_whitespace($path);
        }
    }

    return $sources;
}

it('never formats a stored amount with a bare money() call', function () {
    $sources = moneyHelperSources();

    expect($sources)->toHaveKey('src/Support/MoneyForm.php')
        ->and(array_keys(preg_grep(BARE_MONEY_CALL, $sources)))->toBe([]);
});

it('tells a bare money() call from the helpers and methods named like it', function (string $code, bool $bare) {
    expect((bool) preg_match(BARE_MONEY_CALL, $code))->toBe($bare);
})->with([
    ['return (string) money($amount, $currency);', true],
    ['{{ money($order->total, $order->currency) }}', true],
    ['return \money($amount);', true],
    ['return crm_money($amount, $currency);', false],
    ["TextEntry::make('total')->money('USD')", false],
    ['x-mask:dynamic="$money($input)"', false],
    ['Foo::money(1)', false],
]);
