<?php

use Filament\Actions\Action;
use Filament\Notifications\Notification as FilamentNotification;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use VentureDrake\LaravelCrm\Exceptions\XeroPushFailed;
use VentureDrake\LaravelCrm\Models\Invoice;
use VentureDrake\LaravelCrm\Models\Order;
use VentureDrake\LaravelCrm\Models\OrderProduct;
use VentureDrake\LaravelCrm\Models\Organization;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Models\Product;
use VentureDrake\LaravelCrm\Models\PurchaseOrder;
use VentureDrake\LaravelCrm\Models\Setting;
use VentureDrake\LaravelCrm\Models\XeroInvoice;
use VentureDrake\LaravelCrm\Services\InvoiceService;
use VentureDrake\LaravelCrm\Services\PurchaseOrderService;
use VentureDrake\LaravelCrm\Support\XeroInvoiceDocument;
use VentureDrake\LaravelCrmFilament\Resources\Invoices\InvoiceResource;
use VentureDrake\LaravelCrmFilament\Resources\Invoices\Pages\CreateInvoice;
use VentureDrake\LaravelCrmFilament\Resources\Invoices\Pages\ListInvoices;
use VentureDrake\LaravelCrmFilament\Resources\Orders\OrderResource;
use VentureDrake\LaravelCrmFilament\Resources\Orders\Pages\ViewOrder;
use VentureDrake\LaravelCrmFilament\Resources\PurchaseOrders\Pages\CreatePurchaseOrder;
use VentureDrake\LaravelCrmFilament\Support\CrmPdf;

use function Pest\Livewire\livewire;

/**
 * Core 2.7.6 pushes a new invoice or purchase order to Xero inside the
 * service's save transaction. When Xero refuses it, the service throws
 * XeroPushFailed and the save rolls back; with
 * `laravel-crm.xero.require_push=false` it saves anyway and leaves the reason
 * in xeroPushWarning().
 *
 * The services are swapped for subclasses whose pushToXero() fails the way
 * core's does, so no Xero is needed: the panel's job is what happens around
 * the throw - nothing kept, the form kept, the reason shown.
 *
 * Core 2.7.6 also serves Xero's own PDF and online link for an invoice that
 * is in Xero. That half fakes the Xero binding and its HTTP call.
 */
class XeroPushPanelFailure
{
    /** How many pushes succeed before the next one is refused. */
    public static int $succeedFirst = 0;

    public static int $pushes = 0;

    /** Calls to the fake Xero's online invoice link lookup. */
    public static int $onlineUrlLookups = 0;

    public static function reset(): void
    {
        self::$succeedFirst = 0;
        self::$pushes = 0;
    }

    /**
     * Core's own branching in pushToXero(): rethrow, or save with a warning.
     *
     * @return string|null the warning, when the document saves anyway
     */
    public static function push(string $document): ?string
    {
        if (self::$pushes++ < self::$succeedFirst) {
            return null;
        }

        $e = new XeroPushFailed(
            __('laravel-crm::lang.xero_push_rejected', ['reason' => 'Invoice # must be unique.']),
            $document,
            true,
        );

        if (config('laravel-crm.xero.require_push', true)) {
            throw $e;
        }

        return $e->savedWarning();
    }
}

class XeroPushPanelInvoiceService extends InvoiceService
{
    protected function pushToXero(Invoice $invoice): void
    {
        $this->xeroPushWarning = XeroPushPanelFailure::push(__('laravel-crm::lang.invoice'));
    }
}

class XeroPushPanelPurchaseOrderService extends PurchaseOrderService
{
    protected function pushToXero(PurchaseOrder $purchaseOrder): void
    {
        $this->xeroPushWarning = XeroPushPanelFailure::push(__('laravel-crm::lang.purchase_order'));
    }
}

function xeroPushRefusal(string $document): string
{
    return ucfirst(__('laravel-crm::lang.xero_push_not_saved', [
        'document' => $document,
        'reason' => __('laravel-crm::lang.xero_push_rejected', ['reason' => 'Invoice # must be unique.']),
    ]));
}

function xeroPushWarning(string $document): string
{
    return ucfirst(__('laravel-crm::lang.xero_push_saved_warning', [
        'document' => $document,
        'reason' => __('laravel-crm::lang.xero_push_rejected', ['reason' => 'Invoice # must be unique.']),
    ]));
}

function xeroPushPersonLinked(Person $person, Organization $organization): bool
{
    return $person->contacts()
        ->where('entityable_type', $organization->getMorphClass())
        ->where('entityable_id', $organization->id)
        ->exists();
}

beforeEach(function () {
    actingAsCrmAdmin();

    XeroPushPanelFailure::reset();
    config(['laravel-crm.xero.require_push' => true]);

    app()->bind(InvoiceService::class, fn ($app) => $app->make(XeroPushPanelInvoiceService::class));
    app()->bind(PurchaseOrderService::class, fn ($app) => $app->make(XeroPushPanelPurchaseOrderService::class));

    Setting::create(['external_id' => (string) Str::uuid(), 'name' => 'currency', 'value' => 'USD']);

    $this->person = Person::create(['external_id' => (string) Str::uuid(), 'first_name' => 'Ada', 'last_name' => 'Lovelace']);
    $this->organization = Organization::create(['external_id' => (string) Str::uuid(), 'name' => 'Analytic Engines']);
});

describe('the create pages', function () {
    it('saves nothing, keeps the form and shows why when Xero refuses the document', function (string $page, string $model, string $document) {
        livewire($page)
            ->fillForm([
                'reference' => 'XERO-REFUSED',
                'currency' => 'USD',
                'person_id' => $this->person->id,
                'organization_id' => $this->organization->id,
            ])
            ->call('create')
            ->assertNotified(xeroPushRefusal(__($document)))
            ->assertSchemaStateSet(['reference' => 'XERO-REFUSED']);

        expect($model::count())->toBe(0)
            // Linked before the service ran; the page's transaction takes it back.
            ->and(xeroPushPersonLinked($this->person, $this->organization))->toBeFalse();
    })->with([
        'invoice' => [CreateInvoice::class, Invoice::class, 'laravel-crm::lang.invoice'],
        'purchase order' => [CreatePurchaseOrder::class, PurchaseOrder::class, 'laravel-crm::lang.purchase_order'],
    ]);

    it('saves the document and warns when require_push is off', function (string $page, string $model, string $document) {
        config(['laravel-crm.xero.require_push' => false]);

        livewire($page)
            ->fillForm([
                'reference' => 'XERO-WARNED',
                'currency' => 'USD',
                'person_id' => $this->person->id,
                'organization_id' => $this->organization->id,
            ])
            ->call('create')
            ->assertHasNoFormErrors()
            ->assertNotified(xeroPushWarning(__($document)));

        expect($model::where('reference', 'XERO-WARNED')->count())->toBe(1)
            ->and(xeroPushPersonLinked($this->person, $this->organization))->toBeTrue();
    })->with([
        'invoice' => [CreateInvoice::class, Invoice::class, 'laravel-crm::lang.invoice'],
        'purchase order' => [CreatePurchaseOrder::class, PurchaseOrder::class, 'laravel-crm::lang.purchase_order'],
    ]);

    it('sends no warning when the push went through', function () {
        XeroPushPanelFailure::$succeedFirst = 1;

        livewire(CreateInvoice::class)
            ->fillForm(['reference' => 'XERO-OK', 'currency' => 'USD'])
            ->call('create')
            ->assertHasNoFormErrors()
            ->assertNotNotified(xeroPushWarning(__('laravel-crm::lang.invoice')));

        expect(Invoice::where('reference', 'XERO-OK')->count())->toBe(1);
    });
});

describe('the order conversions', function () {
    beforeEach(function () {
        $this->order = Order::create([
            'external_id' => (string) Str::uuid(),
            'currency' => 'USD',
            'person_id' => $this->person->id,
            'organization_id' => $this->organization->id,
        ]);

        $this->orderProducts = collect(['Widget', 'Gadget'])->map(function (string $name) {
            $product = Product::create(['external_id' => (string) Str::uuid(), 'name' => $name, 'active' => true]);

            return OrderProduct::create([
                'external_id' => (string) Str::uuid(),
                'order_id' => $this->order->id,
                'product_id' => $product->id,
                'quantity' => 1,
                'price' => 10,
                'amount' => 10,
                'currency' => 'USD',
            ]);
        });
    });

    function xeroPushViewOrderAction(string $name): Action
    {
        $page = (new ReflectionClass(ViewOrder::class))->newInstanceWithoutConstructor();
        $method = new ReflectionMethod(ViewOrder::class, 'getHeaderActions');
        $method->setAccessible(true);

        foreach ($method->invoke($page) as $action) {
            if ($action->getName() === $name) {
                return $action;
            }
        }

        throw new RuntimeException("ViewOrder has no {$name} header action.");
    }

    it('refuses Order to Invoice cleanly when Xero refuses it', function () {
        xeroPushViewOrderAction('convertToInvoice')->call(['record' => $this->order]);

        FilamentNotification::assertNotified(xeroPushRefusal(__('laravel-crm::lang.invoice')));
        expect(Invoice::count())->toBe(0);
    });

    it('refuses Order to Purchase order (table action) cleanly when Xero refuses it', function () {
        OrderResource::convertToPurchaseOrderActionFactory()->call(['record' => $this->order]);

        FilamentNotification::assertNotified(xeroPushRefusal(__('laravel-crm::lang.purchase_order')));
        expect(PurchaseOrder::count())->toBe(0);
    });

    it('warns after converting when require_push is off', function () {
        config(['laravel-crm.xero.require_push' => false]);

        xeroPushViewOrderAction('convertToInvoice')->call(['record' => $this->order]);
        FilamentNotification::assertNotified(xeroPushWarning(__('laravel-crm::lang.invoice')));

        OrderResource::convertToPurchaseOrderActionFactory()->call(['record' => $this->order]);
        FilamentNotification::assertNotified(xeroPushWarning(__('laravel-crm::lang.purchase_order')));

        expect(Invoice::count())->toBe(1)
            ->and(PurchaseOrder::count())->toBe(1);
    });

    it('stops the multi-supplier run at the first purchase order Xero refuses, keeping the ones before', function () {
        $supplierA = Organization::create(['external_id' => (string) Str::uuid(), 'name' => 'Supplier A']);
        $supplierB = Organization::create(['external_id' => (string) Str::uuid(), 'name' => 'Supplier B']);

        XeroPushPanelFailure::$succeedFirst = 1;

        $page = (new ReflectionClass(ViewOrder::class))->newInstanceWithoutConstructor();
        $page->record = $this->order;
        $method = new ReflectionMethod(ViewOrder::class, 'orderConvertToPurchaseOrderAction');
        $method->setAccessible(true);

        $method->invoke($page)->record($this->order)->call(['data' => [
            'line_items' => $this->orderProducts->pluck('id')->all(),
            'split_by_supplier' => true,
            'suppliers' => [
                $this->orderProducts[0]->id => $supplierA->id,
                $this->orderProducts[1]->id => $supplierB->id,
            ],
        ]]);

        FilamentNotification::assertNotified(__('laravel-crm-filament::labels.notifications.purchase_orders_stopped_at_xero', ['count' => 1]));

        expect(PurchaseOrder::count())->toBe(1)
            ->and(PurchaseOrder::sole()->organization_id)->toBe($supplierA->id)
            ->and(XeroPushPanelFailure::$pushes)->toBe(2);
    });
});

describe("Xero's own copy of an invoice", function () {
    beforeEach(function () {
        $this->invoice = Invoice::create([
            'external_id' => (string) Str::uuid(),
            'currency' => 'USD',
        ]);

        $this->xeroOnline = 'https://in.xero.com/abc123';
    });

    function xeroPushConnectXero(?string $onlineUrl): void
    {
        XeroPushPanelFailure::$onlineUrlLookups = 0;

        app()->instance('xero', new class($onlineUrl)
        {
            public function __construct(private ?string $onlineUrl) {}

            public function isConnected(): bool
            {
                return true;
            }

            public function getAccessToken(): string
            {
                return 'token';
            }

            public function getTenantId(): string
            {
                return 'tenant';
            }

            public function invoices(): object
            {
                return new class($this->onlineUrl)
                {
                    public function __construct(private ?string $onlineUrl) {}

                    public function onlineUrl(string $id): ?string
                    {
                        XeroPushPanelFailure::$onlineUrlLookups++;

                        return $this->onlineUrl;
                    }
                };
            }
        });
    }

    function xeroPushLinkInvoice(Invoice $invoice, ?string $number = 'INV/2026/0042'): void
    {
        XeroInvoice::create([
            'invoice_id' => $invoice->id,
            'xero_id' => 'xero-uuid-42',
            'xero_type' => 'ACCREC',
            'status' => 'AUTHORISED',
            'number' => $number,
        ]);

        $invoice->unsetRelation('xeroInvoice');
    }

    it("writes Xero's PDF, named after Xero's number, for an invoice in Xero", function () {
        xeroPushConnectXero($this->xeroOnline);
        xeroPushLinkInvoice($this->invoice);

        Http::fake([XeroInvoiceDocument::API_URL . '*' => Http::response('%PDF-1.4 from xero', 200)]);

        $relative = CrmPdf::renderToDisk($this->invoice, 'invoice');

        expect(CrmPdf::filename($this->invoice, 'invoice'))->toBe('invoice-inv-2026-0042.pdf')
            ->and($relative)->toEndWith('/invoice-inv-2026-0042.pdf')
            ->and(File::get(storage_path($relative)))->toBe('%PDF-1.4 from xero');

        Http::assertSent(fn ($request) => $request->hasHeader('Accept', 'application/pdf')
            && str_ends_with($request->url(), 'xero-uuid-42'));
    });

    it("falls back to the CRM's own PDF when Xero does not hand one over", function () {
        xeroPushConnectXero($this->xeroOnline);
        xeroPushLinkInvoice($this->invoice);

        Http::fake([XeroInvoiceDocument::API_URL . '*' => Http::response('nope', 500)]);

        $relative = CrmPdf::renderToDisk($this->invoice, 'invoice');

        expect(File::get(storage_path($relative)))->toStartWith('%PDF')
            ->not->toBe('%PDF-1.4 from xero');
    });

    it('renders the CRM PDF without asking Xero for an invoice not in Xero', function () {
        Http::fake();

        $relative = CrmPdf::renderToDisk($this->invoice, 'invoice');

        expect(CrmPdf::filename($this->invoice, 'invoice'))->toBe('invoice-' . strtolower($this->invoice->invoice_id) . '.pdf')
            ->and(File::get(storage_path($relative)))->toStartWith('%PDF');

        Http::assertNothingSent();
    });

    it("hands over Xero's online link, with core's hint, on Get link", function () {
        xeroPushConnectXero($this->xeroOnline);
        xeroPushLinkInvoice($this->invoice);

        $action = InvoiceResource::portalLinkAction('laravel-crm.portal.invoices.show')->record($this->invoice);

        expect($action->getModalDescription())->toBe(ucfirst(__('laravel-crm::lang.xero_online_invoice_link_hint')))
            ->and(InvoiceResource::portalLinkFor('laravel-crm.portal.invoices.show', $this->invoice, XeroInvoiceDocument::onlineUrl($this->invoice)))
            ->toBe($this->xeroOnline);
    });

    it('does not ask Xero for a link while listing invoices', function () {
        xeroPushConnectXero($this->xeroOnline);
        xeroPushLinkInvoice($this->invoice);

        livewire(ListInvoices::class)->assertOk()->assertCanSeeTableRecords([$this->invoice]);

        expect(XeroPushPanelFailure::$onlineUrlLookups)->toBe(0);
    });

    it('keeps the signed portal link and its expiry text when Xero has no online link', function () {
        xeroPushConnectXero(null);
        xeroPushLinkInvoice($this->invoice);

        $action = InvoiceResource::portalLinkAction('laravel-crm.portal.invoices.show')->record($this->invoice);

        expect($action->getModalDescription())->not->toBe(ucfirst(__('laravel-crm::lang.xero_online_invoice_link_hint')))
            ->and(InvoiceResource::portalLinkFor('laravel-crm.portal.invoices.show', $this->invoice, XeroInvoiceDocument::onlineUrl($this->invoice)))
            ->toContain('signature=');
    });
});
