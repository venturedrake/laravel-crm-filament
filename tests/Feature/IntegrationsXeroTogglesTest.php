<?php

use VentureDrake\LaravelCrm\Models\Setting;
use VentureDrake\LaravelCrmFilament\Pages\Integrations;

/**
 * US-006 (a) — the Xero sync section must expose the same five toggles base's
 * XeroConnect does: contacts / products / quotes / invoices / purchase orders
 * (the last added in core 2.7.6). See
 * vendor/venturedrake/laravel-crm/src/Livewire/Settings/Integrations/Xero/XeroConnect.php.
 */
it('declares the five Xero sync KEYS in base order', function (): void {
    expect(array_keys(Integrations::KEYS))->toBe([
        'xero_contacts',
        'xero_products',
        'xero_quotes',
        'xero_invoices',
        'xero_purchase_orders',
    ]);
});

it('gives every Xero KEYS entry a non-empty label for the SettingService::set write', function (): void {
    foreach (Integrations::KEYS as $key => $label) {
        expect($label)->toBeString()->not->toBeEmpty("Expected a non-empty label for key '{$key}'");
    }
});

it('renders a Toggle for every KEYS entry, including xero_quotes', function (string $key): void {
    $src = file_get_contents((new ReflectionClass(Integrations::class))->getFileName());

    expect($src)->toContain("Toggle::make('{$key}')->label(static::KEYS['{$key}'])");
})->with(['xero_contacts', 'xero_products', 'xero_quotes', 'xero_invoices', 'xero_purchase_orders']);

it('matches every base XeroConnect xero_* setting name', function (): void {
    $xeroConnect = dirname(__DIR__, 2) . '/vendor/venturedrake/laravel-crm/src/Livewire/Settings/Integrations/Xero/XeroConnect.php';

    if (! is_file($xeroConnect)) {
        $this->markTestSkipped('base XeroConnect livewire component is not installed');
    }

    preg_match_all("/'(xero_[a-z_]+)'/", (string) file_get_contents($xeroConnect), $matches);
    $baseKeys = array_values(array_unique($matches[1]));

    sort($baseKeys);
    $ourKeys = array_keys(Integrations::KEYS);
    sort($ourKeys);

    expect($ourKeys)->toBe($baseKeys);
});

it('round-trips xero_quotes through mount() and save()', function (): void {
    // Hot-patched subclass: reads/writes $this->data directly rather than
    // $this->form, which needs a real Livewire mount.
    $page = new class extends Integrations
    {
        public function mount(): void
        {
            $settings = app('laravel-crm.settings');
            foreach (array_keys(self::KEYS) as $key) {
                $this->data[$key] = self::settingIsOn($settings->get($key), $key);
            }
        }

        public function save(): void
        {
            $settings = app('laravel-crm.settings');
            foreach (self::KEYS as $key => $label) {
                $settings->set($key, $this->data[$key] ? '1' : '0', $label);
            }

            if (method_exists($settings, 'forgetCache')) {
                $settings->forgetCache();
            }
        }
    };

    $page->mount();
    expect($page->data)->toHaveKey('xero_quotes');
    expect($page->data['xero_quotes'])->toBeFalse();
    // Never saved: the document pushes count as on, as core 2.7.6 has them.
    expect($page->data['xero_invoices'])->toBeTrue();
    expect($page->data['xero_purchase_orders'])->toBeTrue();

    $page->data['xero_quotes'] = true;
    $page->data['xero_contacts'] = true;
    $page->data['xero_products'] = false;
    $page->data['xero_invoices'] = false;
    $page->data['xero_purchase_orders'] = true;
    $page->save();

    expect(Setting::where('name', 'xero_quotes')->value('value'))->toBe('1');
    expect(Setting::where('name', 'xero_quotes')->value('label'))->toBe(Integrations::KEYS['xero_quotes']);

    // And it hydrates back on the next mount.
    $page->data = [];
    $page->mount();
    expect($page->data['xero_quotes'])->toBeTrue();
    expect($page->data['xero_invoices'])->toBeFalse();
    expect($page->data['xero_purchase_orders'])->toBeTrue();
    expect(Setting::where('name', 'xero_purchase_orders')->value('value'))->toBe('1');
});

it('defaults only the invoice and purchase order pushes to on when never saved', function (string $key, bool $expected): void {
    expect(Integrations::settingIsOn(null, $key))->toBe($expected);
})->with([
    ['xero_contacts', false],
    ['xero_products', false],
    ['xero_quotes', false],
    ['xero_invoices', true],
    ['xero_purchase_orders', true],
]);

it('reads a saved setting the way core does, whatever the default', function (mixed $value, bool $expected): void {
    expect(Integrations::settingIsOn($value, 'xero_invoices'))->toBe($expected)
        ->and(Integrations::settingIsOn($value, 'xero_contacts'))->toBe($expected);
})->with([
    ['1', true],
    ['0', false],
    ['', false],
    [true, true],
    [false, false],
]);

it('agrees with core on whether a never-saved document push applies', function (): void {
    // Core's own reading (XeroDocumentPush::appliesTo) minus the connection
    // check: a missing row is on.
    expect(Setting::where('name', 'xero_purchase_orders')->value('value'))->toBeNull()
        ->and(Integrations::settingIsOn(Setting::where('name', 'xero_purchase_orders')->value('value'), 'xero_purchase_orders'))->toBeTrue();
});

it('explains on both document toggles that a save waits for Xero', function (): void {
    $src = file_get_contents((new ReflectionClass(Integrations::class))->getFileName());

    expect(substr_count($src, 'labels.integrations.xero_push_document_hint'))->toBe(2);
    expect(__('laravel-crm-filament::labels.integrations.xero_push_document_hint', ['document' => 'invoice']))
        ->toContain('invoice')
        ->toContain('LARAVEL_CRM_XERO_REQUIRE_PUSH');
});
