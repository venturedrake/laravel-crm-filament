<?php

namespace VentureDrake\LaravelCrmFilament\Concerns\Forms;

use Filament\Forms;
use Filament\Forms\Components\Field;
use Filament\Schemas\Components\Grid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Js;
use Illuminate\Support\Str;
use VentureDrake\LaravelCrm\Http\Rules\CurrencyPrecision;
use VentureDrake\LaravelCrm\Models\Invoice;
use VentureDrake\LaravelCrm\Models\InvoiceLine;
use VentureDrake\LaravelCrm\Models\OrderProduct;
use VentureDrake\LaravelCrm\Models\Product;
use VentureDrake\LaravelCrm\Models\TaxRate;
use VentureDrake\LaravelCrm\Services\ProductService;
use VentureDrake\LaravelCrm\Support\LineAmount;
use VentureDrake\LaravelCrm\Support\Money;
use VentureDrake\LaravelCrm\Support\Quantity;
use VentureDrake\LaravelCrm\Support\RecordSearch;
use VentureDrake\LaravelCrmFilament\Support\FormPayload;
use VentureDrake\LaravelCrmFilament\Support\LineItemVariation;
use VentureDrake\LaravelCrmFilament\Support\MoneyForm;
use VentureDrake\LaravelCrmFilament\Support\OrderDrawdownPrefill;
use VentureDrake\LaravelCrmFilament\Support\RemainingQuantity;

/**
 * Shared products line-items Repeater used by Deal, Quote, Order, Invoice,
 * and PurchaseOrder create/edit forms.
 *
 * Row layout (mirroring core CRM's tfoot stacked rows):
 *   row 1 — hidden FK + product Select (full width), then the variation
 *           Select when the product has variations
 *   row 2 — nested Grid: unit_price + quantity + tax_amount + amount
 *           (3-col on Deal — no tax_amount)
 *   row 3 — comments Textarea (full width, 2 rows)
 *
 * The hidden foreign-key column name differs per entity (`deal_product_id`,
 * `quote_product_id`, `order_product_id`, `invoice_line_id`,
 * `purchase_order_line_id`). The unit-price form field name also differs
 * across the family — Deal uses `price`; Quote/Order/Invoice/PurchaseOrder
 * use `unit_price`. tax_amount is only added when $priceField === 'unit_price'.
 *
 * Closure callbacks are typed loosely (no Forms\Get / Forms\Set typehints)
 * because the nested Schemas\Components\Grid causes Filament to pass
 * Schemas\Components\Utilities\Get / Set instead of the Forms namespace
 * variants. Filament resolves these by parameter name, so the untyped
 * shape works for both.
 */
class LineItemsRepeater
{
    /**
     * The hidden row field the unit-price input stamps on each edit, so the
     * server knows a price was typed. See keepTypedPrice().
     */
    private const PRICE_TYPED = 'price_typed';

    /**
     * The hidden row field recalcRow() sets on a line it priced, so its amount
     * is known to be the unit price x quantity. A line without it has the
     * amount it was saved with, which can be anything. currencyChanged() sets
     * it to false on such a line loaded in a currency with cents.
     */
    private const FORM_PRICED = 'form_priced';

    /**
     * @param  string  $fkColumn  the hidden per-entity foreign key
     * @param  string  $priceField  'price' on Deal, 'unit_price' elsewhere
     * @param  class-string|null  $drawdownModel  InvoiceLine / DeliveryProduct on
     *                                            the forms that draw down an
     *                                            order line; null elsewhere
     * @param  bool  $withOrderProductId  expose the order_product_id linkage as a
     *                                    hidden field. Without it every save
     *                                    re-submits the key absent and
     *                                    InvoiceService's `?? null` nulls the
     *                                    linkage — which makes all subsequent
     *                                    outstanding-quantity maths wrong.
     */
    public static function products(
        string $fkColumn = 'deal_product_id',
        string $priceField = 'price',
        ?string $drawdownModel = null,
        ?string $drawdownRelation = null,
        ?string $drawdownKey = null,
        bool $withOrderProductId = false,
    ): Forms\Components\Repeater {
        // Only the documents with a unit price carry the Subtotal / Tax /
        // Total summary. Deal has none to update, and writing them would
        // leave stray keys in its form state.
        $withTotals = $priceField === 'unit_price';

        $row2Fields = [
            Forms\Components\TextInput::make($priceField)
                ->label(__('laravel-crm-filament::labels.money.unit_price'))
                ->numeric()
                // Core 2.8.0 refuses a unit price the document's currency
                // cannot hold: 18.49 yen, 3.456 dinar. Not on deals.
                ->rules(
                    fn ($get): array => [new CurrencyPrecision(self::documentCurrency($get))],
                    condition: $priceField === 'unit_price',
                )
                ->live()
                ->extraInputAttributes(fn (Forms\Components\TextInput $component): array => self::keepTypedPrice($component->getStatePath()))
                ->afterStateUpdated(function ($state, $get, $set) use ($priceField, $withTotals) {
                    self::recalcRow($get, $set, $priceField);
                    if ($withTotals) {
                        self::recalcFormTotals($get, $set);
                    }
                }),
            Forms\Components\TextInput::make('quantity')
                ->numeric()
                // decimal(15,3) as of core 2.4.0 — a delivery of 0.5 of a
                // 3-metre length is a real thing to record.
                ->step(0.001)
                ->default(1)
                ->minValue(0)
                ->rules(['decimal:0,3'])
                ->rule(RemainingQuantity::rule($drawdownModel, $drawdownRelation, $drawdownKey))
                ->helperText(fn ($get) => self::remainingHelperText($get, $drawdownModel, $drawdownRelation, $drawdownKey))
                // Debounced: typing "0." used to fire a recalc against a
                // non-numeric partial on every keystroke, across three fields.
                ->live(debounce: '500ms')
                ->afterStateUpdated(function ($state, $get, $set) use ($priceField, $withTotals, $drawdownModel, $drawdownRelation, $drawdownKey) {
                    // Mirrors core's ModelProducts::clampQuantity(). The server
                    // rule above is the guard; this is the UX.
                    $max = self::rowRemaining($get, $drawdownModel, $drawdownRelation, $drawdownKey);
                    $clamped = RemainingQuantity::clamp($state, $max);

                    if ($clamped !== $state) {
                        $set('quantity', $clamped);
                    }

                    self::recalcRow($get, $set, $priceField);
                    if ($withTotals) {
                        self::recalcFormTotals($get, $set);
                    }
                }),
        ];

        if ($priceField === 'unit_price') {
            $row2Fields[] = Forms\Components\TextInput::make('tax_amount')
                ->label(__('laravel-crm-filament::labels.money.tax'))
                ->numeric()
                ->readOnly();
        }

        $row2Fields[] = Forms\Components\TextInput::make('amount')
            ->label(__('laravel-crm-filament::labels.money.amount'))
            ->numeric()
            ->readOnly();

        $row2Cols = $priceField === 'unit_price' ? 4 : 3;

        return Forms\Components\Repeater::make('products')
            ->label(__('laravel-crm-filament::labels.money.line_items'))
            ->schema(array_values(array_filter([
                Forms\Components\Hidden::make($fkColumn),
                // Opt-in, because only the drawdown forms carry the linkage.
                $withOrderProductId ? Forms\Components\Hidden::make('order_product_id') : null,
                // Client-side marker for a typed price (keepTypedPrice()).
                // Declared so every row's state has the key from the start:
                // a key that appeared later would make Livewire send the
                // whole row as one update. Never saved.
                Forms\Components\Hidden::make(self::PRICE_TYPED)->dehydrated(false),
                // Set by recalcRow(); declared and never saved, as above.
                Forms\Components\Hidden::make(self::FORM_PRICED)->dehydrated(false),
                Forms\Components\Select::make('id')
                    ->label(__('laravel-crm-filament::labels.money.product'))
                    // Searched on the server and capped at 20, as core 2.7.0's
                    // picker is: every row used to load the whole catalogue on
                    // each round trip.
                    ->searchable()
                    ->getSearchResultsUsing(fn (?string $search): array => self::productSearchResults($search))
                    // A product picked earlier, deactivated or deleted since,
                    // still labels the row it is on.
                    ->getOptionLabelUsing(fn ($value): ?string => self::productLabel($value))
                    ->createOptionForm(self::productCreateForm())
                    ->createOptionModalHeading(__('laravel-crm-filament::labels.actions.create_product'))
                    ->createOptionUsing(fn (array $data) => self::createProduct($data))
                    ->live()
                    ->afterStateUpdated(function ($state, $get, $set, ?Field $component = null) use ($priceField, $withTotals) {
                        // A variation belongs to one product, so a new product
                        // clears it. With no variation the price is the
                        // product's default price (getDefaultPrice()), exactly
                        // as before variations existed - unless the user typed
                        // a price that arrived in this same request.
                        $set('product_variation_id', null);

                        $price = LineItemVariation::unitPrice($state, null, self::documentCurrency($get), rounded: $withTotals);
                        if ($price !== null && ! self::priceSubmittedWithThisUpdate($component, $get, $priceField)) {
                            $set($priceField, $price);
                        }
                        self::recalcRow($get, $set, $priceField);
                        if ($withTotals) {
                            self::recalcFormTotals($get, $set);
                        }
                    }),
                // Core 2.5.0 product variations. Only a product with active
                // variations gets the select - or a line already on one, which
                // keeps it listed once it has been deactivated or deleted.
                // Hidden, it is not submitted, and core's services store null.
                Forms\Components\Select::make('product_variation_id')
                    ->label(__('laravel-crm-filament::labels.money.variation'))
                    ->placeholder(__('laravel-crm-filament::labels.money.no_variation'))
                    ->options(fn ($get) => LineItemVariation::options($get('id'), $get('product_variation_id')))
                    ->visible(fn ($get) => LineItemVariation::options($get('id'), $get('product_variation_id')) !== [])
                    ->live()
                    ->afterStateUpdated(function ($state, $get, $set, ?Field $component = null) use ($priceField, $withTotals) {
                        $productId = $get('id');
                        $variation = LineItemVariation::resolve($productId, $state);

                        // Falls back to the product price when the variation
                        // has none in the document currency. A price the user
                        // typed in the same request wins.
                        $price = LineItemVariation::unitPrice($productId, $variation?->getKey(), self::documentCurrency($get), rounded: $withTotals);
                        if ($price !== null && ! self::priceSubmittedWithThisUpdate($component, $get, $priceField)) {
                            $set($priceField, $price);
                        }
                        self::recalcRow($get, $set, $priceField);
                        if ($withTotals) {
                            self::recalcFormTotals($get, $set);
                        }
                    }),
                Grid::make($row2Cols)->schema($row2Fields),
                Forms\Components\Textarea::make('comments')
                    ->rows(2)
                    ->maxLength(255),
            ])))
            ->columns(1)
            ->addActionLabel(__('laravel-crm-filament::labels.actions.add_line_item'))
            ->defaultItems(0)
            ->reorderable()
            ->afterStateUpdated(fn (Forms\Components\Repeater $component) => self::runSkippedRowHooks($component, $priceField))
            ->columnSpanFull();
    }

    /**
     * Run the field hooks of rows that Livewire sent as one update (#13).
     *
     * Livewire 4 sends one update per changed field, such as
     * `data.products.{row}.quantity`, until every row has changed. Then it
     * sends the rows whole, as `data.products`, and Filament runs the hooks of
     * the repeater but not those of the fields inside it. Two quantities of a
     * two-line document edited within the debounce, or the second while the
     * first one's request was in flight, kept the old amounts and totals. They
     * stayed wrong, as the server then had both quantities and no later
     * request would send them again.
     *
     * So this looks for the fields that changed and runs their own hooks. It
     * is also called for an update of a single field, whose hook Filament runs
     * itself, and when a row is added, deleted or moved. Those are left alone:
     * in them some row is as it was, or the rows are not the same ones.
     *
     * Only changed fields count: a line whose comments changed is not priced
     * again, as its saved amount need not be its price x quantity.
     */
    private static function runSkippedRowHooks(Forms\Components\Repeater $repeater, string $priceField): void
    {
        $livewire = $repeater->getLivewire();
        $path = $repeater->getStatePath();
        $rows = $repeater->getRawState();
        // No snapshot means no client update started this, as in
        // priceSubmittedWithThisUpdate().
        $oldRows = method_exists($livewire, 'getOldSchemaState') ? $livewire->getOldSchemaState($path) : null;

        if (! is_array($rows) || ! is_array($oldRows) || count($rows) < 2 || array_keys($rows) !== array_keys($oldRows)) {
            return;
        }

        $changed = [];

        foreach ($rows as $key => $row) {
            if ($row === $oldRows[$key]) {
                return;
            }

            // In the order of the fields on the form, as Livewire would send them.
            $changed[$key] = array_filter(
                ['id', 'product_variation_id', $priceField, 'quantity'],
                fn (string $field): bool => ($row[$field] ?? null) !== ($oldRows[$key][$field] ?? null),
            );
        }

        foreach ($changed as $key => $fields) {
            foreach ($fields as $field) {
                $repeater->getChildSchema($key)?->callAfterStateUpdated("{$path}.{$key}.{$field}");
            }
        }
    }

    /**
     * Up to 20 active products whose name or code contains $search, by name.
     * With no search the first 20 are offered, so the picker is not empty
     * when opened.
     *
     * @return array<int|string, string>
     */
    public static function productSearchResults(?string $search): array
    {
        $term = trim((string) $search);

        return Product::query()
            ->where('active', true)
            ->when($term !== '', fn ($query) => $query->where(function ($query) use ($term) {
                RecordSearch::orLike($query, 'name', $term);
                RecordSearch::orLike($query, 'code', $term);
            }))
            ->orderBy('name')
            ->limit(20)
            ->pluck('name', 'id')
            ->all();
    }

    public static function productLabel($value): ?string
    {
        if (! is_numeric($value)) {
            return null;
        }

        return Product::withTrashed()->whereKey($value)->value('name');
    }

    /**
     * Is inline product creation allowed on line items?
     *
     * Mirrors core CRM's ModelProducts::mount() (line 171), which flips the
     * "+ create product" button on the same `dynamic_products` setting.
     *
     * Note: SettingService::get() returns the scalar value (see resolveTaxRate
     * below), so the truthiness check is on the value itself.
     */
    public static function dynamicProductsEnabled(): bool
    {
        if (! app()->bound('laravel-crm.settings')) {
            return false;
        }

        return (bool) app('laravel-crm.settings')->get('dynamic_products');
    }

    /**
     * The inline "create product" modal schema for the line-item product Select.
     *
     * Returns null when `dynamic_products` is off, which makes the create
     * option disappear entirely: Select::getCreateOptionAction() bails early
     * when hasCreateOptionActionFormSchema() is false.
     *
     * The null has to come from here rather than from a Closure handed to
     * createOptionForm() — hasCreateOptionActionFormSchema() is a plain
     * `(bool) $this->createOptionActionForm`, so any Closure (even one that
     * evaluates to null) leaves the create button rendered with an empty modal.
     *
     * Fields mirror the subset of ProductResource::form() that core's
     * ProductService::create() actually consumes.
     *
     * @return array<int, Field>|null
     */
    public static function productCreateForm(): ?array
    {
        if (! self::dynamicProductsEnabled()) {
            return null;
        }

        return [
            Forms\Components\TextInput::make('name')
                ->required()
                ->maxLength(255),
            Forms\Components\TextInput::make('code')
                ->label(__('laravel-crm-filament::labels.money.sku'))
                ->maxLength(100),
            Forms\Components\TextInput::make('unit_price')
                ->label(__('laravel-crm-filament::labels.money.unit_price'))
                ->numeric()
                ->rules(fn ($get): array => CurrencyPrecision::storedOnly($get('currency') ?: self::defaultCurrency())),
            Forms\Components\TextInput::make('currency')
                ->maxLength(3)
                ->default(fn () => self::defaultCurrency()),
            Forms\Components\Select::make('tax_rate_id')
                ->label(__('laravel-crm-filament::labels.money.tax_rate'))
                ->options(fn () => TaxRate::query()->orderBy('name')->pluck('name', 'id'))
                ->default(fn () => TaxRate::where('default', 1)->first()?->id),
            Forms\Components\Textarea::make('description')
                ->rows(2),
        ];
    }

    /**
     * Persist a product created from the line-item Select's inline modal and
     * hand its key back so Filament selects it on the row.
     *
     * Routed through core's ProductService (exactly as the CreateProduct page
     * does) so the product_prices row, the product_category_id mapping and the
     * Xero push stay identical to a full product create. Owner and currency
     * default the way core's ProductCreate component defaults them.
     *
     * @param  array<string, mixed>  $data
     */
    public static function createProduct(array $data): int | string | null
    {
        $data['user_owner_id'] ??= Auth::id();
        $data['currency'] ??= self::defaultCurrency();

        $product = app(ProductService::class)->create(FormPayload::wrap($data));

        return $product->getKey();
    }

    /**
     * The currency a new product's default price is written in.
     *
     * Must agree with Product::getDefaultPrice(), which filters
     * product_prices on the `currency` setting (falling back to USD) —
     * otherwise the newly created product has no "default" price and the
     * line item's unit_price would stay at 0.
     */
    private static function defaultCurrency(): string
    {
        $currency = app()->bound('laravel-crm.settings')
            ? app('laravel-crm.settings')->get('currency')
            : null;

        return is_string($currency) && $currency !== '' ? $currency : 'USD';
    }

    /**
     * The document's currency, from a field directly on a row. A variation is
     * priced in it; null (a form without a currency field) means the install
     * currency, as core's ModelProducts does when no currency is bound.
     */
    private static function documentCurrency($get): ?string
    {
        $currency = $get('../../currency');

        return is_string($currency) && $currency !== '' ? $currency : null;
    }

    /**
     * Recompute a single row's `amount` (and `tax_amount` when applicable).
     *
     * Mirrors the per-row math in core CRM's LiveQuoteItems::calculateAmounts()
     * (lines 148-150): `amount = unit_price * quantity` — the line subtotal
     * does NOT include tax. When the price field is `unit_price` (Quote /
     * Order / Invoice / PurchaseOrder), `tax_amount = amount * rate / 100`
     * using the resolved rate from resolveTaxRate(). Deal uses `price` and
     * does not carry a tax_amount column, so the tax branch is skipped.
     *
     * Does NOT trigger form-level totals recalculation — that lives on a
     * subsequent story.
     */
    private static function recalcRow($get, $set, string $priceField): void
    {
        // Priced in integer cents by core's LineAmount, exactly as the
        // services store the line: the quantity is scaled to thousandths
        // first, so 333.33 x 2.5 is 833.33 here and in the saved document
        // (a float product rounded to 2dp came out a cent short). Masked
        // input ("$1,234.56") and a decimal column's "3.500" are handled.
        // The document's currency rounds a yen line to whole yen, as saved.
        $row = [
            'id' => $get('id'),
            'quantity' => $get('quantity'),
            $priceField => $get($priceField),
        ];

        // Only an invoice's rows have this key, set or not.
        if (collect($get('../'))->contains(fn ($sibling): bool => is_array($sibling) && array_key_exists('invoice_line_id', $sibling))) {
            $row['invoice_line_id'] = $get('invoice_line_id');
        }

        $cents = self::priceRow($row, $priceField, self::documentCurrency($get));

        $set('amount', (float) MoneyForm::centsToForm($cents['amount']));

        if ($priceField === 'unit_price') {
            $set('tax_amount', (float) MoneyForm::centsToForm($cents['tax']));
        }

        $set(self::FORM_PRICED, true);
    }

    /**
     * A row's amount and tax in cents, priced from its unit price and quantity.
     *
     * The amount is rounded to the currency, and the unit price is taken as it
     * is. The edit pages round an older fractional one as they open
     * (withPricesInCurrency()) and saving refuses a typed one, so only a deal
     * is saved with a fraction of a yen: 1000 x 0.50 yen is 500.
     *
     * An invoice line (its row has an invoice_line_id key) is priced as
     * InvoiceService will price it on save, whatever the form sends: from the
     * unit price rounded to the currency. A saved one drawn from an order line
     * goes through core's invoiceLineCents(): taking the last of the order
     * line, it bills exactly what is left. And once the invoice has a payment
     * recorded, a line at its saved product, price and quantity keeps its
     * saved amount and tax.
     *
     * @param  array<string, mixed>  $row
     * @return array{amount: int, tax: int}
     */
    private static function priceRow(array $row, string $priceField, ?string $currency): array
    {
        $price = $row[$priceField] ?? null;
        $quantity = $row['quantity'] ?? null;

        if (! array_key_exists('invoice_line_id', $row)) {
            $amount = LineAmount::amountCents(Money::toInteger($price) ?? 0, $quantity, $currency);

            return [
                'amount' => $amount,
                // Deal's lines carry no tax.
                'tax' => $priceField === 'unit_price' ? LineAmount::taxCents($amount, self::rowTaxRate($row), $currency) : 0,
            ];
        }

        $line = empty($row['invoice_line_id']) ? null : InvoiceLine::query()->whereKey($row['invoice_line_id'])->first();

        if ($line && self::keepsSavedPricing($line, $row, $currency)) {
            return ['amount' => (int) $line->getRawOriginal('amount'), 'tax' => (int) $line->getRawOriginal('tax_amount')];
        }

        $rate = self::rowTaxRate($row);
        $orderProduct = $line?->getRelationValue('orderProduct');

        if ($orderProduct instanceof OrderProduct) {
            return $orderProduct->invoiceLineCents($quantity, Money::toInteger($price, $currency) ?? 0, $rate, $line->getAttribute('invoice_id'), $currency);
        }

        return LineAmount::forForm($price, $quantity, $rate, $currency);
    }

    /** @param  array<string, mixed>  $row */
    private static function rowTaxRate(array $row): float
    {
        return self::resolveTaxRate(isset($row['id']) ? (int) $row['id'] : null);
    }

    /**
     * Whether InvoiceService will keep a saved invoice line's amount and tax:
     * the invoice has a payment recorded and the row still has the product,
     * price and quantity it was saved with (its isSettled() and
     * lineUnchanged(), which are protected). A yen line saved at 18.49 is on
     * the form at 18, which still counts as its price.
     *
     * @param  array<string, mixed>  $row
     */
    private static function keepsSavedPricing(InvoiceLine $line, array $row, ?string $currency): bool
    {
        $invoice = $line->getRelationValue('invoice');

        return $invoice instanceof Invoice
            && ((int) $invoice->getRawOriginal('amount_paid') > 0 || $invoice->getAttribute('fully_paid_at') !== null)
            && (string) ($row['id'] ?? '') === (string) $line->getAttribute('product_id')
            && $line->isPricedAt($row['unit_price'] ?? null, $currency)
            && Quantity::equals($row['quantity'] ?? null, $line->getAttribute('quantity'));
    }

    /**
     * Did the row's price arrive in the same request as the product or
     * variation change being handled? Then the user typed it, and it wins.
     *
     * Livewire 4 applies every update in a payload before it runs any
     * `updated` hook. A price typed while the variation's request is in flight
     * goes out in the next request together with the variation, so by the time
     * the variation hook runs the typed price is already in the state. Filament
     * snapshots the form data before the request's updates are applied
     * (InteractsWithSchemas::updatingInteractsWithSchemas()).
     *
     * The price's value alone cannot tell (QU-3017). Retyping the price the
     * row already had - 17.50 on a line filled as the float 17.5 - compares
     * equal, so the variation hook repriced it, and that stale response then
     * overwrote the input after Save had stored 17.50. And when the typed
     * text is the same JSON the server already holds, Livewire leaves the
     * price out of the request altogether. So the unit-price input stamps a
     * new token on the row's PRICE_TYPED field on every edit, and a token
     * that differs from the snapshot means the user typed in this request.
     * A price that differs from the snapshot still counts, for callers that
     * send no token.
     *
     * No snapshot means no client update started this - e.g. the create-option
     * modal's action selected the product - and the row is repriced as before.
     * So does no component (the hook called directly, outside a form).
     */
    private static function priceSubmittedWithThisUpdate(?Field $component, $get, string $priceField): bool
    {
        if ($component === null) {
            return false;
        }

        $livewire = $component->getLivewire();
        $rowPath = $component->getContainer()->getStatePath();

        if (! method_exists($livewire, 'getOldSchemaState') || blank($rowPath)) {
            return false;
        }

        if ($livewire->getOldSchemaState(Str::before($rowPath, '.')) === null) {
            return false;
        }

        if ($livewire->getOldSchemaState($rowPath . '.' . self::PRICE_TYPED) !== $get(self::PRICE_TYPED)) {
            return true;
        }

        $old = $livewire->getOldSchemaState($rowPath . '.' . $priceField);

        return Money::toInteger($old) !== Money::toInteger($get($priceField));
    }

    /**
     * Alpine for the unit-price input: puts back a price the user typed while
     * a request was in flight, if that request's response overwrote it.
     *
     * Livewire merges each response into the client state by patching every
     * property the server changed relative to what the request sent. Pick a
     * variation, and type a price before its response is back: the response
     * reprices the row and patches the input back to the variation's price.
     * A Create/Save clicked meanwhile waits for that response, then submits
     * the variation's price. And if the typed price already went out in a
     * request of its own, that request's response does not patch it back: the
     * server holds what it was sent, so there is nothing to patch.
     *
     * So, for each request: if the input was typed in after the request was
     * sent, and the merged state no longer holds what was typed, restore it -
     * client-side only. The next request (the price's own wire:model.live, or
     * the deferred Create/Save) submits it, and the price field's
     * afterStateUpdated recalculates the row before create()/save() runs.
     *
     * That alone is not enough (QU-3017). Livewire runs overlapping
     * wire:model.live requests in parallel: the variation's request A, and the
     * price's request B sent while A is in flight, with the old snapshot. A
     * Save clicked meanwhile waits only for A, so it goes out and stores the
     * typed price - and then B's response lands. If B's server hook repriced
     * the row, that patches the input back to the variation's price, and
     * nothing here restores it, because B was sent after the typing. So each
     * edit also stamps a fresh token on the row's price_typed field,
     * client-side only. Every request sent after typing carries it, even one
     * that leaves the unchanged price out, and the server then keeps the
     * price (priceSubmittedWithThisUpdate()).
     *
     * Attribute values are not escaped when rendered: no double quotes here.
     *
     * @return array<string, string>
     */
    public static function keepTypedPrice(string $statePath): array
    {
        $path = Js::from($statePath)->toHtml();
        $markerPath = Js::from(Str::beforeLast($statePath, '.') . '.' . self::PRICE_TYPED)->toHtml();

        return [
            'x-data' => <<<JS
                {
                    edits: 0,
                    typed: null,
                    stopKeeping: null,
                    init() {
                        this.stopKeeping = this.\$wire.\$interceptMessage(({ onSend, onSuccess }) => {
                            let editsAtSend = null;
                            onSend(() => { editsAtSend = this.edits });
                            onSuccess(({ onSync }) => onSync(() => {
                                if (editsAtSend === null || this.edits <= editsAtSend) return;
                                const merged = this.\$wire.\$get({$path});
                                if (String(merged ?? '') === this.typed) return;
                                if (this.typed !== '' && Number(merged) === Number(this.typed)) return;
                                this.\$wire.\$set({$path}, this.typed, false);
                            }));
                        });
                    },
                    destroy() {
                        this.stopKeeping?.();
                    },
                }
                JS,
            'x-on:input' => "edits++; typed = \$el.value; \$wire.\$set({$markerPath}, Date.now() + '-' + edits, false)",
        ];
    }

    /**
     * The remainder on the order line this row draws down, or null.
     */
    private static function rowRemaining($get, ?string $drawdownModel, ?string $drawdownRelation, ?string $drawdownKey): ?float
    {
        if ($drawdownModel === null) {
            return null;
        }

        return RemainingQuantity::forRow([
            'order_product_id' => $get('order_product_id'),
            $drawdownKey => $drawdownKey ? $get($drawdownKey) : null,
        ], $drawdownModel, $drawdownRelation, $drawdownKey);
    }

    private static function remainingHelperText($get, ?string $drawdownModel, ?string $drawdownRelation, ?string $drawdownKey): ?string
    {
        $max = self::rowRemaining($get, $drawdownModel, $drawdownRelation, $drawdownKey);

        return $max === null ? null : __('laravel-crm-filament::labels.money.remaining_on_order_line', [
            'quantity' => Quantity::format($max),
        ]);
    }

    /**
     * Aggregate sibling rows up to the form-level `sub_total`, `tax`, and
     * `total` fields. Designed to be called from inside a row field's
     * reactive `afterStateUpdated` closure. Filament resolves a relative
     * path from the row's container (`data.products.{uuid}`), so, as in
     * documentCurrency():
     *   ../         → `data.products`, the rows keyed by row UUID
     *   ../../X     → `data.X`, the form-level field (sub_total / tax / total)
     *
     * Mirrors core CRM's LiveQuoteItems::calculateAmounts (lines 155-161)
     * exactly: sums each row's `amount` into sub_total, each row's
     * `tax_amount` into tax, and writes total = sub_total + tax.
     * Discount and adjustment are NOT included — those are applied
     * server-side at save by the various *Service::create/update methods.
     */
    private static function recalcFormTotals($get, $set): void
    {
        $rows = $get('../') ?? [];

        // Summed in integer cents, as core's DocumentTotals sums the saved
        // lines, so the header the form shows is the one the service stores.
        $subTotal = 0;
        $tax = 0;
        $currency = self::documentCurrency($get);

        foreach ($rows as $row) {
            $cents = self::savedRowCents($row, $currency);
            $subTotal += $cents['amount'];
            $tax += $cents['tax'];
        }

        $set('../../sub_total', (float) MoneyForm::centsToForm($subTotal));
        $set('../../tax', (float) MoneyForm::centsToForm($tax));
        $set('../../total', (float) MoneyForm::centsToForm($subTotal + $tax));
    }

    /**
     * A row's amount and tax in cents, as the services will save them.
     *
     * A line saved before core 2.7.9 can carry a fraction of a yen. Saving
     * rounds its amount (FormPayload::document()) and taxes the rounded
     * amount; InvoiceService prices an invoice line again instead. Any other
     * row is saved as it stands.
     *
     * @param  array<string, mixed>  $row
     * @return array{amount: int, tax: int}
     */
    private static function savedRowCents(array $row, ?string $currency): array
    {
        $hasFraction = fn (string $field): bool => Money::toInteger($row[$field] ?? null, $currency) !== Money::toInteger($row[$field] ?? null);

        if (array_key_exists('invoice_line_id', $row) && ($hasFraction('unit_price') || $hasFraction('amount') || $hasFraction('tax_amount'))) {
            return self::priceRow($row, 'unit_price', $currency);
        }

        $amount = FormPayload::lineAmountCents($row, $currency);

        return [
            'amount' => $amount,
            'tax' => $hasFraction('amount')
                ? LineAmount::taxCents($amount, self::rowTaxRate($row), $currency)
                : Money::toInteger($row['tax_amount'] ?? 0, $currency) ?? 0,
        ];
    }

    /**
     * An edit page's form data with every unit price an amount the document's
     * currency can hold, as core 2.8.0's own forms open it.
     *
     * A yen document saved before core 2.8.0 can have a price of 100.50, which
     * the price rule refuses, so it would open on an error the user did not
     * make. The price is rounded and its line priced again; the other lines
     * are left alone. A line of an invoice with a payment keeps the amount it
     * was billed at. Nothing is stored until the user saves.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function withPricesInCurrency(array $data): array
    {
        $currency = $data['currency'] ?? null;

        if (blank($currency) || Money::storedStep($currency) === 1) {
            return $data;
        }

        $rounded = [];
        $isInvoice = false;

        foreach ($data['products'] ?? [] as $key => $row) {
            $isInvoice = $isInvoice || array_key_exists('invoice_line_id', $row);

            if (! Money::fitsCurrency($row['unit_price'] ?? null, $currency)) {
                $data['products'][$key]['unit_price'] = MoneyForm::centsToForm(Money::toInteger($row['unit_price'], $currency));
                $rounded[] = $key;
            }
        }

        // InvoiceService prices every line of an invoice again, not only
        // the ones rounded here.
        if ($isInvoice) {
            return self::invoiceAsSaved($data);
        }

        foreach ($rounded as $key) {
            $cents = self::priceRow($data['products'][$key], 'unit_price', $currency);
            $data['products'][$key]['amount'] = MoneyForm::centsToForm($cents['amount']);
            $data['products'][$key]['tax_amount'] = MoneyForm::centsToForm($cents['tax']);
            $data['products'][$key][self::FORM_PRICED] = true;
        }

        if ($rounded === []) {
            return $data;
        }

        $subTotal = 0;
        $tax = 0;

        foreach ($data['products'] as $row) {
            $cents = self::savedRowCents($row, $currency);
            $subTotal += $cents['amount'];
            $tax += $cents['tax'];
        }

        return self::withLineTotals($data, $subTotal, $tax);
    }

    /**
     * The form data with its totals moved to lines that now sum to $subTotal
     * and $tax, in cents. As in currencyChanged(), a discount or adjustment
     * already in the total stays in it.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function withLineTotals(array $data, int $subTotal, int $tax): array
    {
        $linesBefore = (Money::toInteger($data['sub_total'] ?? null) ?? 0) + (Money::toInteger($data['tax'] ?? null) ?? 0);

        $data['total'] = MoneyForm::centsToForm((Money::toInteger($data['total'] ?? null) ?? 0) + $subTotal + $tax - $linesBefore);
        $data['sub_total'] = MoneyForm::centsToForm($subTotal);
        $data['tax'] = MoneyForm::centsToForm($tax);

        return $data;
    }

    /**
     * An invoice's form data with its lines and totals as saving will leave
     * them: core 2.7.9 prices every line of an unpaid invoice again, so in yen
     * an older 1000 x 0.50 of 500 is saved as 1000 whatever was edited. Once a
     * payment is recorded it keeps the unchanged ones, and so does this. For
     * the edit page, so the form shows that before saving. Other currencies
     * are left alone, and so is a unit price the user is still typing.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function invoiceAsSaved(array $data): array
    {
        $currency = $data['currency'] ?? null;

        if (blank($currency) || Money::storedStep($currency) === 1) {
            return $data;
        }

        $subTotal = 0;
        $tax = 0;
        $repriced = false;

        foreach ($data['products'] ?? [] as $key => $row) {
            $cents = self::priceRow($row, 'unit_price', $currency);
            $subTotal += $cents['amount'];
            $tax += $cents['tax'];

            if ($cents['amount'] !== Money::toInteger($row['amount'] ?? null) || $cents['tax'] !== Money::toInteger($row['tax_amount'] ?? null)) {
                $repriced = true;
                $data['products'][$key]['amount'] = MoneyForm::centsToForm($cents['amount']);
                $data['products'][$key]['tax_amount'] = MoneyForm::centsToForm($cents['tax']);
            }
        }

        return $repriced ? self::withLineTotals($data, $subTotal, $tax) : $data;
    }

    /**
     * Update the lines and totals when the document's currency changes to one
     * with other decimals, to what will be saved.
     *
     * A line priced on this form follows the currency: 832.50 dollars becomes
     * 833 yen, and 832.50 again if the currency is changed back. So does every
     * invoice line, as InvoiceService prices them all on save. A line as it was
     * loaded keeps its amount, which need not be its price x quantity (a
     * discount, say): only the totals count it rounded, as saving will, so
     * changing the currency back loses nothing.
     *
     * Except that a document saved in yen by mistake gets its cents back: a
     * loaded line whose amount is its price x quantity in yen (3 x 19.99 as 60)
     * is priced again (59.97) in a currency that has them. A line loaded in
     * dollars whose amount only happens to match (10 x 19.99 as 200) is marked
     * on the way to yen, as $record no longer tells once that is saved. Loaded
     * again after that save, the two look the same, and it is priced again too.
     *
     * For the currency field's afterStateUpdated, so paths are relative to the
     * form. Between currencies that round alike (USD to EUR) the amounts do
     * not change. A price typed to 3 decimals in dinar is cut to the 2 a dollar
     * has, as that is what is saved (core 2.8.0). One the new currency cannot
     * hold at all, 19.99 in yen, stays as it is and saving refuses it.
     */
    public static function currencyChanged(?string $old, ?string $new, $get, $set, ?Model $record = null): void
    {
        $old = blank($old) ? null : $old;
        $new = blank($new) ? null : $new;
        $step = fn (?string $currency): int => $currency === null ? 1 : Money::storedStep($currency);
        $rows = $get('products');

        if (! is_array($rows)) {
            return;
        }

        foreach ($rows as $key => $row) {
            $price = $row['unit_price'] ?? null;

            if (($cut = Money::withoutExcessDecimals($price, $new)) !== $price) {
                $set("products.{$key}.unit_price", $rows[$key]['unit_price'] = $cut);
            }
        }

        if ($step($old) === $step($new)) {
            return;
        }

        $savedRounded = $record !== null
            && $step($old) > $step($new)
            && $step($record->getAttribute('currency') ?: null) === $step($old);

        $subTotal = 0;
        $tax = 0;
        $withTotals = false;

        foreach ($rows as $key => $row) {
            $priceField = array_key_exists('unit_price', $row) ? 'unit_price' : 'price';
            $withTotals = $withTotals || $priceField === 'unit_price';

            if ($step($old) < $step($new) && ! ($row[self::FORM_PRICED] ?? false)) {
                $set("products.{$key}." . self::FORM_PRICED, $row[self::FORM_PRICED] = false);
            }

            if ($savedRounded && ($row[self::FORM_PRICED] ?? null) !== false && self::pricedInCurrency($row, $priceField, $old)) {
                $set("products.{$key}." . self::FORM_PRICED, $row[self::FORM_PRICED] = true);
            }

            if (($row[self::FORM_PRICED] ?? false) || array_key_exists('invoice_line_id', $row)) {
                $priced = self::priceRow($row, $priceField, $new);
                $set("products.{$key}.amount", $row['amount'] = (float) MoneyForm::centsToForm($priced['amount']));

                if ($priceField === 'unit_price') {
                    $set("products.{$key}.tax_amount", $row['tax_amount'] = (float) MoneyForm::centsToForm($priced['tax']));
                }
            }

            $cents = self::savedRowCents($row, $new);
            $subTotal += $cents['amount'];
            $tax += $cents['tax'];
        }

        // Deal's form has no totals.
        if (! $withTotals) {
            return;
        }

        // The total moves by what the lines did, so a discount or adjustment
        // already in it stays in it.
        $linesBefore = (Money::toInteger($get('sub_total')) ?? 0) + (Money::toInteger($get('tax')) ?? 0);
        $total = (Money::toInteger($get('total')) ?? 0) + $subTotal + $tax - $linesBefore;

        $set('sub_total', (float) MoneyForm::centsToForm($subTotal));
        $set('tax', (float) MoneyForm::centsToForm($tax));
        $set('total', (float) MoneyForm::centsToForm($total));
    }

    /**
     * Whether a row's amount is its unit price x quantity, rounded to $currency.
     *
     * @param  array<string, mixed>  $row
     */
    private static function pricedInCurrency(array $row, string $priceField, ?string $currency): bool
    {
        $price = Money::toInteger($row[$priceField] ?? null);

        return $price !== null
            && LineAmount::amountCents($price, $row['quantity'] ?? null, $currency) === Money::toInteger($row['amount'] ?? null);
    }

    /**
     * Resolve the tax rate to apply to a line item, mirroring the fallback
     * chain in core CRM's LiveQuoteItems::calculateAmounts() (lines 133-143):
     *   1. $product->taxRate?->rate   (TaxRate relation on Product)
     *   2. $product->tax_rate          (legacy scalar column on Product)
     *   3. TaxRate::where('default', 1)->first()?->rate
     *   4. app('laravel-crm.settings')->get('tax_rate')
     *   5. 0.0
     *
     * Note: SettingService::get() resolves through Arr::get() on a
     * name => value array, so it returns the scalar value — NOT a Setting
     * model. Reading ->value off it would yield null (0.0 tax on every line).
     *
     * Public because {@see OrderDrawdownPrefill}
     * needs the same chain to state a converted invoice's tax. Core's
     * InvoiceService applies this chain per line at save time, so a prefill
     * that guessed differently would state a header the lines contradict.
     */
    public static function resolveTaxRate(?int $productId): float
    {
        if ($productId !== null) {
            // withTrashed, as in the services: a line on a since-deleted
            // product is still taxed at that product's rate.
            $product = Product::withTrashed()->find($productId);

            if ($product && $product->taxRate) {
                return (float) $product->taxRate->rate;
            }

            if ($product && $product->tax_rate) {
                return (float) $product->tax_rate;
            }
        }

        if ($default = TaxRate::where('default', 1)->first()) {
            return (float) $default->rate;
        }

        if ($setting = app('laravel-crm.settings')->get('tax_rate')) {
            return (float) $setting;
        }

        return 0.0;
    }
}
