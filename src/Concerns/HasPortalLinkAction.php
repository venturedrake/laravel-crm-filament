<?php

namespace VentureDrake\LaravelCrmFilament\Concerns;

use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Illuminate\Database\Eloquent\Model;
use VentureDrake\LaravelCrm\Models\Invoice;
use VentureDrake\LaravelCrm\Support\PortalLink;
use VentureDrake\LaravelCrm\Support\XeroInvoiceDocument;
use VentureDrake\LaravelCrmFilament\Support\PortalUrl;

/**
 * The "Get link" action — core 2.4.1's modal, as a Filament modal.
 *
 * The signed portal URL a customer receives had exactly one way out of the CRM
 * before this: send the document. Wanting the link without sending the email —
 * to paste into a reply, a chat, a ticket — meant sending the email.
 *
 * It is the *same* link, not a second one: minted through
 * {@see PortalUrl::signedFor()}, so it carries the same signature and the same
 * {@see PortalLink::DAYS} expiry as the one the mailer embeds. A "copy link"
 * that quietly issued a longer-lived or differently-scoped URL would be a
 * second credential wearing the first one's name.
 *
 * Read-only and copyable rather than a bare label: the URL is long, signed, and
 * unusable if a hand-selection clips a character off the signature.
 *
 * An invoice that is in Xero hands over Xero's online invoice link instead,
 * as core 2.7.6 does: the customer should see the document Xero holds. The
 * description then says so, in place of the portal link's expiry.
 *
 * Only the three doc types with a portal page get one. Orders and deliveries
 * have PDF previews but no portal route (see {@see PortalUrl}), so there is
 * nothing to hand over.
 */
trait HasPortalLinkAction
{
    /**
     * Build the Get-link action for a portal route.
     */
    public static function portalLinkAction(string $routeName): Action
    {
        // Xero's link per invoice, looked up at most once per action. Only the
        // modal's own closures ask, so a table never calls Xero per row.
        $xeroLinks = [];
        $xeroLink = function (Model $record) use (&$xeroLinks): ?string {
            if (! $record instanceof Invoice) {
                return null;
            }

            $key = (string) $record->getKey();

            if (! array_key_exists($key, $xeroLinks)) {
                $xeroLinks[$key] = XeroInvoiceDocument::onlineUrl($record);
            }

            return $xeroLinks[$key];
        };

        return Action::make('getPortalLink')
            ->label(__('laravel-crm-filament::labels.actions.get_link'))
            ->icon('heroicon-o-link')
            ->color('gray')
            ->modalHeading(__('laravel-crm-filament::labels.actions.get_link_heading'))
            ->modalDescription(fn (?Model $record): string => $record !== null && $xeroLink($record) !== null
                ? ucfirst(__('laravel-crm::lang.xero_online_invoice_link_hint'))
                : __('laravel-crm-filament::labels.actions.get_link_description', [
                    'days' => PortalLink::DAYS,
                ]))
            ->modalSubmitAction(false)
            ->modalCancelAction(false)
            ->schema(fn (Model $record): array => [
                TextInput::make('portal_link')
                    ->label(__('laravel-crm-filament::labels.actions.get_link'))
                    ->default(static::portalLinkFor($routeName, $record, $xeroLink($record)))
                    ->readOnly()
                    ->copyable()
                    ->extraInputAttributes(['onclick' => 'this.select()']),
            ])
            // Hidden, not dead, when core does not register the route — which
            // is what `laravel-crm.user_interface=false` produces, and that is
            // the configuration this plugin's installer recommends.
            ->visible(fn (): bool => PortalUrl::exists($routeName));
    }

    /**
     * The link the modal hands over: Xero's online invoice link when the
     * invoice is in Xero (as core 2.7.6's GetLink and InvoiceSend do), the
     * signed portal link otherwise.
     */
    public static function portalLinkFor(string $routeName, Model $record, ?string $xeroLink = null): ?string
    {
        return $xeroLink ?? PortalUrl::signedFor($routeName, $record);
    }
}
