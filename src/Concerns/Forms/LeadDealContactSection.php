<?php

namespace VentureDrake\LaravelCrmFilament\Concerns\Forms;

use Filament\Forms;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Illuminate\Database\Eloquent\Model;
use VentureDrake\LaravelCrm\Models\Organization;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Services\OrganizationService;
use VentureDrake\LaravelCrm\Services\PersonService;
use VentureDrake\LaravelCrmFilament\Concerns\ContactFieldsSchema;
use VentureDrake\LaravelCrmFilament\Resources\Organizations\OrganizationResource;
use VentureDrake\LaravelCrmFilament\Resources\People\PersonResource;
use VentureDrake\LaravelCrmFilament\Support\EncryptedContactSearch;
use VentureDrake\LaravelCrmFilament\Support\FormPayload;

/**
 * Shared "Contact" and "Organization" left-column Sections used by Lead +
 * Deal create/edit forms to mirror the core CRM /crm/leads/create layout.
 *
 * Each Section exposes a single searchable Select (person_id /
 * organization_id) with an inline `createOptionForm` modal. The modal
 * persists a fresh Person through createPerson(), or an Organization
 * through core's `OrganizationService::createFromRelated`, and returns its
 * id so the parent Select binds cleanly.
 *
 * The organization modal sends its address under core's column names
 * (`city`, not `suburb`) in a real Request (FormPayload::request()),
 * because core 2.7.8 reads the address with `$request->input()`.
 */
class LeadDealContactSection
{
    /**
     * Compose a person's display name (first + last), matching the
     * convention used by the contactColumn() Select's
     * getOptionLabelFromRecordUsing closure.
     */
    public static function personLabel(?Person $person): string
    {
        if ($person === null) {
            return '';
        }

        return trim(($person->first_name ?? '') . ' ' . ($person->last_name ?? ''));
    }

    /**
     * The contact on a lead or deal show page. Read through
     * personWithTrashed(), as core 2.7.0's show pages do, so a deleted
     * person reads "Name (deleted)" with no link instead of going blank.
     */
    public static function personEntry(string $name = 'person.name'): TextEntry
    {
        return TextEntry::make($name)
            ->label(__('laravel-crm-filament::labels.fields.contact'))
            ->state(function (?Model $record): ?string {
                $person = static::trashedContact($record, 'personWithTrashed');

                return $person instanceof Person
                    ? static::trashedAwareName($person, static::personLabel($person))
                    : null;
            })
            ->url(function (?Model $record): ?string {
                $person = static::trashedContact($record, 'personWithTrashed');

                return $person !== null && ! $person->trashed()
                    ? PersonResource::getUrl('view', ['record' => $person])
                    : null;
            });
    }

    public static function organizationEntry(string $name = 'organization.name'): TextEntry
    {
        return TextEntry::make($name)
            ->label(__('laravel-crm-filament::labels.fields.organization'))
            ->state(function (?Model $record): ?string {
                $organization = static::trashedContact($record, 'organizationWithTrashed');

                return $organization instanceof Organization
                    ? static::trashedAwareName($organization, (string) $organization->getAttribute('name'))
                    : null;
            })
            ->url(function (?Model $record): ?string {
                $organization = static::trashedContact($record, 'organizationWithTrashed');

                return $organization !== null && ! $organization->trashed()
                    ? OrganizationResource::getUrl('view', ['record' => $organization])
                    : null;
            });
    }

    /**
     * The contact off core's HasTrashedContacts relation, deleted or not.
     */
    protected static function trashedContact(?Model $record, string $relation): Person | Organization | null
    {
        $contact = $record?->getRelationValue($relation);

        return $contact instanceof Person || $contact instanceof Organization ? $contact : null;
    }

    protected static function trashedAwareName(Person | Organization $contact, string $label): string
    {
        return $contact->trashed()
            ? trim($label . ' (' . __('laravel-crm::lang.deleted') . ')')
            : $label;
    }

    public static function contactColumn(): Section
    {
        return Section::make(__('laravel-crm-filament::labels.fields.contact'))
            ->schema([
                Forms\Components\Select::make('person_id')
                    ->label(__('laravel-crm-filament::labels.fields.contact'))
                    ->relationship('person', 'first_name')
                    ->getOptionLabelFromRecordUsing(fn (Person $r) => trim(($r->first_name ?? '') . ' ' . ($r->last_name ?? '')))
                    ->searchable(['first_name', 'last_name', 'middle_name', 'maiden_name'])
                    ->preload()
                    ->tap(fn (Forms\Components\Select $select) => EncryptedContactSearch::personSelect($select))
                    ->nullable()
                    ->createOptionForm([
                        Grid::make(2)->schema([
                            Forms\Components\TextInput::make('first_name')
                                ->required()
                                ->maxLength(255),
                            Forms\Components\TextInput::make('last_name')
                                ->maxLength(255),
                        ]),
                        Grid::make(2)->schema([
                            ContactFieldsSchema::phoneInput('phone', forRecord: false),
                            ContactFieldsSchema::phoneTypeSelect('phone_type')
                                ->requiredWith('phone'),
                        ]),
                        Grid::make(2)->schema([
                            ContactFieldsSchema::emailInput('email', forRecord: false),
                            ContactFieldsSchema::emailTypeSelect('email_type')
                                ->requiredWith('email'),
                        ]),
                    ])
                    ->createOptionUsing(fn (array $data): int => static::createPerson($data)),
            ]);
    }

    /**
     * Save the contact entered in a Create contact dialog and return its id.
     * SalesDetailsSection's dialog uses it too.
     *
     * Goes through PersonService::create(), which takes the two names as they
     * are. createFromRelated() takes one name and splits it on the last word,
     * so "Mira" / "van Dijk" was saved as "Mira van" / "Dijk" (#12).
     *
     * @param  array<string, mixed>  $data
     */
    public static function createPerson(array $data): int
    {
        $phone = $data['phone'] ?? null;
        $email = $data['email'] ?? null;

        // Core marks a row primary only when it is sent as 'on'.
        $person = app(PersonService::class)->create(FormPayload::wrap([
            'first_name' => $data['first_name'] ?? null,
            'last_name' => $data['last_name'] ?? null,
            'user_owner_id' => auth()->id(),
            'phones' => filled($phone) ? [[
                'id' => null,
                'number' => $phone,
                'type' => ($data['phone_type'] ?? null) ?: 'mobile',
                'primary' => 'on',
            ]] : [],
            'emails' => filled($email) ? [[
                'id' => null,
                'address' => $email,
                'type' => ($data['email_type'] ?? null) ?: 'work',
                'primary' => 'on',
            ]] : [],
        ]));

        return (int) $person->getKey();
    }

    /**
     * The country a new organization's address starts on: the CRM country
     * setting, as on core 2.8.0's forms (#186). OrganizationService does not
     * save an address that has nothing but a country.
     */
    public static function defaultCountry(): string
    {
        return (string) app('laravel-crm.settings')->get('country', 'United States');
    }

    public static function organizationColumn(): Section
    {
        return Section::make(__('laravel-crm-filament::labels.fields.organization'))
            ->schema([
                Forms\Components\Select::make('organization_id')
                    ->label(__('laravel-crm-filament::labels.fields.organization'))
                    ->relationship('organization', 'name')
                    ->searchable(['name'])
                    ->preload()
                    ->tap(fn (Forms\Components\Select $select) => EncryptedContactSearch::organizationSelect($select))
                    ->nullable()
                    ->createOptionForm([
                        Forms\Components\TextInput::make('name')
                            ->required()
                            ->maxLength(255),
                        Forms\Components\TextInput::make('line1')
                            ->label(__('laravel-crm-filament::labels.contact.line1'))
                            ->maxLength(255),
                        Forms\Components\TextInput::make('line2')
                            ->label(__('laravel-crm-filament::labels.contact.line2'))
                            ->maxLength(255),
                        Forms\Components\TextInput::make('line3')
                            ->label(__('laravel-crm-filament::labels.contact.line3'))
                            ->maxLength(255),
                        Grid::make(2)->schema([
                            Forms\Components\TextInput::make('city')
                                ->label(__('laravel-crm-filament::labels.contact.city'))
                                ->maxLength(100),
                            Forms\Components\TextInput::make('state')
                                ->label(__('laravel-crm-filament::labels.contact.state'))
                                ->maxLength(100),
                        ]),
                        Grid::make(2)->schema([
                            Forms\Components\TextInput::make('code')
                                ->label(__('laravel-crm-filament::labels.contact.post_code'))
                                ->maxLength(20),
                            Forms\Components\TextInput::make('country')
                                ->label(__('laravel-crm-filament::labels.contact.country'))
                                ->default(fn (): string => static::defaultCountry())
                                ->maxLength(100),
                        ]),
                    ])
                    ->createOptionUsing(function (array $data): int {
                        $request = FormPayload::request([
                            'organization_name' => $data['name'] ?? null,
                            'line1' => $data['line1'] ?? null,
                            'line2' => $data['line2'] ?? null,
                            'line3' => $data['line3'] ?? null,
                            'city' => $data['city'] ?? null,
                            'state' => $data['state'] ?? null,
                            'code' => $data['code'] ?? null,
                            'country' => $data['country'] ?? null,
                            'user_owner_id' => auth()->id(),
                        ]);

                        $org = app(OrganizationService::class)->createFromRelated($request);

                        return (int) $org->getKey();
                    }),
            ]);
    }
}
