<?php

use VentureDrake\LaravelCrm\Database\Seeders\LaravelCrmTablesSeeder;
use VentureDrake\LaravelCrm\Models\Invoice;
use VentureDrake\LaravelCrmFilament\Resources\Invoices\Pages\EditInvoice;

/**
 * Issue #13 in a real browser: whether Livewire merges two edits into one
 * update is decided by its JavaScript, which the feature tests only imitate
 * (LineItemsConsolidatedUpdateTest).
 *
 * Runs in the Browser suite only. See "Browser tests" in the README.
 */
beforeEach(function () {
    // The whole page is rendered here, and its menu asks for permissions that
    // the tests' RoleSeeder leaves out. Core's seeder has them all, but the
    // rest of what it seeds needs tables the test schema does not have.
    (new class extends LaravelCrmTablesSeeder
    {
        public function run(): void
        {
            $this->seedPermissionsAndRoles();
        }
    })->run();

    actingAsCrmAdmin();
});

function visitInvoiceForm(Invoice $invoice)
{
    return visit(EditInvoice::getUrl(['record' => $invoice->external_id]))
        ->assertValue('[id="form.total"]', '89.56');
}

/**
 * Type a quantity into each row in one go, so both edits are always inside the
 * same debounce window however slow the machine is.
 */
function typeQuantities($page, string $first, string $second): void
{
    $page->script(<<<JS
        () => {
            const inputs = document.querySelectorAll('input[id^="form.products."][id$=".quantity"]');
            ['{$first}', '{$second}'].forEach((value, row) => {
                inputs[row].focus();
                inputs[row].value = value;
                inputs[row].dispatchEvent(new Event('input', { bubbles: true }));
                inputs[row].dispatchEvent(new Event('change', { bubbles: true }));
            });
            inputs[1].blur();
        }
    JS);
}

/**
 * The value shown in each row's field, in row order.
 *
 * @return array<int, string>
 */
function shownInRows($page, string $field): array
{
    return $page->script("() => [...document.querySelectorAll('input[id^=\"form.products.\"][id$=\".{$field}\"]')].map((input) => input.value)");
}

function assertReducedInvoiceShown($page): void
{
    // Waits for the total, which the same response updates with the rows.
    $page->assertValue('[id="form.total"]', '33.58')
        ->assertValue('[id="form.tax"]', '3.06');

    expect(shownInRows($page, 'quantity'))->toBe(['1.125', '0.333'])
        ->and(shownInRows($page, 'amount'))->toBe(['28.07', '2.45'])
        ->and(shownInRows($page, 'tax_amount'))->toBe(['2.81', '0.25']);
}

it('recalculates both lines when their quantities are edited in quick succession', function () {
    $invoice = twoLineInvoice();
    $page = visitInvoiceForm($invoice);

    typeQuantities($page, '1.125', '0.333');
    assertReducedInvoiceShown($page);

    // A save refused over another field leaves the amounts as they are.
    $page->fill('[id="form.due_date"]', '2026-12-01')
        ->press('Save changes')
        ->assertSee("can't be before the");

    assertReducedInvoiceShown($page);

    expect((int) $invoice->fresh()->getRawOriginal('total'))->toBe(8956);
});
