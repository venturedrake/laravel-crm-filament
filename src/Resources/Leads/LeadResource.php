<?php

namespace VentureDrake\LaravelCrmFilament\Resources\Leads;

use BackedEnum;
use Filament\Actions;
use Filament\Actions\Action;
use Filament\Forms;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Fluent;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use VentureDrake\LaravelCrm\Models\Deal;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\LeadSource;
use VentureDrake\LaravelCrm\Models\LeadStatus;
use VentureDrake\LaravelCrm\Models\Pipeline;
use VentureDrake\LaravelCrm\Models\PipelineStage;
use VentureDrake\LaravelCrm\Services\DealService;
use VentureDrake\LaravelCrm\Services\LeadService;
use VentureDrake\LaravelCrm\Support\RecordSearch;
use VentureDrake\LaravelCrmFilament\Concerns\ExportsCsv;
use VentureDrake\LaravelCrmFilament\Concerns\Forms\LeadDealContactSection;
use VentureDrake\LaravelCrmFilament\Concerns\HasCrmCustomFieldEntries;
use VentureDrake\LaravelCrmFilament\Concerns\HasCrmCustomFields;
use VentureDrake\LaravelCrmFilament\Concerns\HasEncryptedGlobalSearch;
use VentureDrake\LaravelCrmFilament\Concerns\HasLabels;
use VentureDrake\LaravelCrmFilament\Concerns\HasPrimaryBulkActions;
use VentureDrake\LaravelCrmFilament\Concerns\SurfacesServiceValidation;
use VentureDrake\LaravelCrmFilament\Concerns\UsesExternalIdRouting;
use VentureDrake\LaravelCrmFilament\LaravelCrmPlugin;
use VentureDrake\LaravelCrmFilament\RelationManagers\CrmActivitiesRelationManager;
use VentureDrake\LaravelCrmFilament\RelationManagers\CrmCallsRelationManager;
use VentureDrake\LaravelCrmFilament\RelationManagers\CrmFilesRelationManager;
use VentureDrake\LaravelCrmFilament\RelationManagers\CrmLunchesRelationManager;
use VentureDrake\LaravelCrmFilament\RelationManagers\CrmMeetingsRelationManager;
use VentureDrake\LaravelCrmFilament\RelationManagers\CrmNotesRelationManager;
use VentureDrake\LaravelCrmFilament\RelationManagers\CrmTasksRelationManager;
use VentureDrake\LaravelCrmFilament\Resources\Deals\DealResource;
use VentureDrake\LaravelCrmFilament\Resources\Leads\Pages\CreateLead;
use VentureDrake\LaravelCrmFilament\Resources\Leads\Pages\EditLead;
use VentureDrake\LaravelCrmFilament\Resources\Leads\Pages\LeadKanban;
use VentureDrake\LaravelCrmFilament\Resources\Leads\Pages\ListLeads;
use VentureDrake\LaravelCrmFilament\Resources\Leads\Pages\ViewLead;
use VentureDrake\LaravelCrmFilament\Support\CrmMoney;
use VentureDrake\LaravelCrmFilament\Support\EncryptedContactSearch;

class LeadResource extends Resource
{
    use HasCrmCustomFieldEntries;
    use HasCrmCustomFields;
    use HasEncryptedGlobalSearch;
    use HasLabels;
    use HasPrimaryBulkActions;
    use SurfacesServiceValidation;
    use UsesExternalIdRouting;

    protected static ?string $model = Lead::class;

    protected static ?string $slug = 'leads';

    protected static ?string $recordTitleAttribute = 'title';

    protected static string | BackedEnum | null $navigationIcon = 'heroicon-o-funnel';

    protected static ?int $navigationSort = 10;

    public static function getNavigationGroup(): ?string
    {
        return LaravelCrmPlugin::get()->getNavigationGroup() ?? 'Sales';
    }

    public static function getNavigationBadge(): ?string
    {
        $count = Lead::query()->whereNull('converted_at')->count();

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'primary';
    }

    public static function form(Schema $schema): Schema
    {
        $details = [
            Forms\Components\TextInput::make('title')
                ->required()
                ->maxLength(255),

            Forms\Components\Textarea::make('description')
                ->rows(5)
                ->columnSpanFull(),

            Grid::make(2)->schema([
                Forms\Components\TextInput::make('amount')
                    ->label(__('laravel-crm-filament::labels.money.value'))
                    ->numeric()
                    ->prefix(fn ($get) => $get('currency') ?: config('laravel-crm.default_currency', 'USD')),

                Forms\Components\Select::make('currency')
                    ->label(__('laravel-crm-filament::labels.fields.currency'))
                    ->options(fn () => \VentureDrake\LaravelCrm\Http\Helpers\SelectOptions\currencies())
                    ->searchable()
                    ->default(config('laravel-crm.default_currency', 'USD')),
            ]),

            Forms\Components\Select::make('pipeline_stage_id')
                ->label(__('laravel-crm-filament::labels.sales.pipeline_stage'))
                ->options(fn () => PipelineStage::query()->orderBy('order')->pluck('name', 'id'))
                ->searchable()
                ->preload(),

            Forms\Components\Select::make('lead_source_id')
                ->label(__('laravel-crm-filament::labels.sales.lead_source'))
                ->options(fn () => LeadSource::query()->pluck('name', 'id'))
                ->searchable()
                ->preload(),

            Forms\Components\Select::make('lead_status_id')
                ->label(__('laravel-crm-filament::labels.sales.lead_status'))
                ->options(fn () => LeadStatus::query()->orderBy('order')->pluck('name', 'id'))
                ->searchable()
                ->preload(),

            Forms\Components\Select::make('user_owner_id')
                ->label(__('laravel-crm-filament::labels.fields.owner'))
                ->relationship('ownerUser', 'name')
                ->searchable()
                ->preload(),

            static::labelsField(),
        ];

        if ($customFields = static::crmCustomFieldsSection(Lead::class)) {
            $details[] = $customFields;
        }

        return $schema->components([
            Grid::make(['default' => 1, 'lg' => 2])->columnSpanFull()->schema([
                Grid::make(1)
                    ->columnSpan(['lg' => 1])
                    ->schema([
                        LeadDealContactSection::contactColumn(),
                        LeadDealContactSection::organizationColumn(),
                    ]),

                Section::make(__('laravel-crm-filament::labels.sections.details'))
                    ->columnSpan(['lg' => 1])
                    ->schema($details),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('created_at')
                    ->label(__('laravel-crm-filament::labels.fields.created'))
                    ->since()
                    ->sortable()
                    ->toggleable(),

                // Matched as core 2.7.0's index search matches it: the stored
                // number, or its prefix and digits, so LD-12 and 12 both find it.
                Tables\Columns\TextColumn::make('lead_id')
                    ->label(__('laravel-crm-filament::labels.fields.number'))
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->where(
                        fn (Builder $query) => RecordSearch::orNumber($query, $search),
                    ))
                    ->sortable(),

                Tables\Columns\TextColumn::make('title')
                    ->sortable()
                    ->limit(50)
                    ->searchable(query: fn (Builder $query, string $search): Builder => EncryptedContactSearch::titleOrContact($query, $search)),

                Tables\Columns\TextColumn::make('labels.name')
                    ->label(__('laravel-crm-filament::labels.fields.labels'))
                    ->badge()
                    ->limitList(3),

                CrmMoney::column('amount')
                    ->label(__('laravel-crm-filament::labels.money.value'))
                    ->sortable(),

                Tables\Columns\TextColumn::make('person.name')
                    ->label(__('laravel-crm-filament::labels.fields.contact'))
                    ->toggleable(),

                Tables\Columns\TextColumn::make('organization.name')
                    ->label(__('laravel-crm-filament::labels.fields.organization'))
                    ->toggleable(),

                Tables\Columns\TextColumn::make('pipelineStage.name')
                    ->label(__('laravel-crm-filament::labels.sales.stage'))
                    ->badge()
                    ->sortable(),

                Tables\Columns\TextColumn::make('leadSource.name')
                    ->label(__('laravel-crm-filament::labels.sales.lead_source'))
                    ->toggleable(),

                Tables\Columns\TextColumn::make('ownerUser.name')
                    ->label(__('laravel-crm-filament::labels.fields.owner'))
                    ->placeholder(__('laravel-crm-filament::labels.misc.unallocated'))
                    ->toggleable(),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                Tables\Filters\SelectFilter::make('user_owner_id')
                    ->label(__('laravel-crm-filament::labels.fields.owner'))
                    ->multiple()
                    ->relationship('ownerUser', 'name')
                    ->searchable()
                    ->preload(),

                Tables\Filters\SelectFilter::make('labels')
                    ->label(__('laravel-crm-filament::labels.fields.labels'))
                    ->multiple()
                    ->relationship('labels', 'name')
                    ->preload(),

                Tables\Filters\SelectFilter::make('lead_source_id')
                    ->label(__('laravel-crm-filament::labels.sales.lead_source'))
                    ->multiple()
                    ->options(fn () => LeadSource::query()->orderBy('name')->pluck('name', 'id')),

                Tables\Filters\SelectFilter::make('pipeline_stage_id')
                    ->label(__('laravel-crm-filament::labels.sales.stage'))
                    ->options(fn () => PipelineStage::query()->orderBy('order')->pluck('name', 'id')),
            ])
            ->recordActions([
                static::convertAction()
                    ->button()
                    ->label(__('laravel-crm-filament::labels.actions.convert')),
                Actions\ViewAction::make()
                    ->button()
                    ->hiddenLabel(),
                Actions\EditAction::make()
                    ->button()
                    ->hiddenLabel(),
                Actions\DeleteAction::make()
                    ->button()
                    ->hiddenLabel()
                    ->requiresConfirmation(),
            ])
            ->toolbarActions([
                static::primaryBulkActionGroup(withPipelineStage: true),
                Actions\BulkActionGroup::make([
                    ExportsCsv::action(
                        columns: [
                            'ID' => fn ($r) => $r->lead_id,
                            'Title' => fn ($r) => $r->title,
                            'Amount' => fn ($r) => ($r->amount ?? 0) / 100,
                            'Currency' => fn ($r) => $r->currency,
                            'Stage' => fn ($r) => optional($r->pipelineStage)->name,
                            'Owner' => fn ($r) => optional($r->ownerUser)->name,
                            'Created' => fn ($r) => $r->created_at,
                        ],
                        filename: 'leads',
                    ),
                ]),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            CrmActivitiesRelationManager::class,
            CrmNotesRelationManager::class,
            CrmTasksRelationManager::class,
            CrmCallsRelationManager::class,
            CrmMeetingsRelationManager::class,
            CrmLunchesRelationManager::class,
            CrmFilesRelationManager::class,
        ];
    }

    public static function getGloballySearchableAttributes(): array
    {
        return ['lead_id', 'title'];
    }

    public static function getGlobalSearchResultTitle(Model $record): string
    {
        return (string) ($record->title ?? $record->getKey());
    }

    public static function getGlobalSearchResultDetails(Model $record): array
    {
        return array_filter(['ID' => $record->lead_id]);
    }

    protected static function crmEncryptedSearchAccessor(): \Closure
    {
        return fn ($r) => trim(($r->lead_id ?? '') . ' ' . ($r->title ?? ''));
    }

    public static function getPages(): array
    {
        return [
            'index' => ListLeads::route('/'),
            'kanban' => LeadKanban::route('/kanban'),
            'create' => CreateLead::route('/create'),
            'view' => ViewLead::route('/{record}'),
            'edit' => EditLead::route('/{record}/edit'),
        ];
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('laravel-crm-filament::labels.sections.details'))
                ->schema(fn (?Lead $record) => array_merge([
                    TextEntry::make('created_at')
                        ->label(__('laravel-crm-filament::labels.fields.created'))
                        ->since(),

                    TextEntry::make('lead_id')
                        ->label(__('laravel-crm-filament::labels.fields.number')),

                    CrmMoney::entry('amount')
                        ->label(__('laravel-crm-filament::labels.money.value')),

                    TextEntry::make('description')
                        ->label(__('laravel-crm-filament::labels.fields.description'))
                        ->columnSpanFull(),

                    TextEntry::make('leadSource.name')
                        ->label(__('laravel-crm-filament::labels.sales.lead_source')),

                    TextEntry::make('labels.name')
                        ->label(__('laravel-crm-filament::labels.fields.labels'))
                        ->badge()
                        ->color(function ($state, $record) {
                            $label = $record?->labels?->firstWhere('name', $state);
                            $hex = $label?->hex;

                            if (! $hex) {
                                return 'gray';
                            }

                            return '#' . ltrim($hex, '#');
                        }),

                    TextEntry::make('ownerUser.name')
                        ->label(__('laravel-crm-filament::labels.fields.owner'))
                        ->placeholder(__('laravel-crm-filament::labels.misc.unallocated')),
                ], $record ? static::crmCustomFieldEntries($record, false) : [])),

            Section::make(__('laravel-crm-filament::labels.sections.lead_qualification'))
                ->schema(fn (?Lead $record) => $record ? static::crmCustomFieldEntries($record, true) : [])
                ->hidden(function ($record): bool {
                    if (! $record instanceof Lead) {
                        return true;
                    }

                    return ! $record->fields()
                        ->whereHas('field', fn ($q) => $q->whereNotNull('field_group_id'))
                        ->exists();
                }),

            Section::make(__('laravel-crm-filament::labels.sections.contact'))
                ->schema([
                    LeadDealContactSection::personEntry(),

                    LeadDealContactSection::organizationEntry(),

                    TextEntry::make('person_email')
                        ->label(__('laravel-crm-filament::labels.fields.email'))
                        ->state(function ($record) {
                            $email = $record?->person?->emails()->first();

                            if (! $email) {
                                return null;
                            }

                            return trim(($email->address ?? '') . ($email->type ? ' (' . $email->type . ')' : ''));
                        }),

                    TextEntry::make('person_phone')
                        ->label(__('laravel-crm-filament::labels.fields.phone'))
                        ->state(function ($record) {
                            $phone = $record?->person?->phones()->first();

                            if (! $phone) {
                                return null;
                            }

                            return trim(($phone->number ?? '') . ($phone->type ? ' (' . $phone->type . ')' : ''));
                        }),
                ]),
        ])->columns(1);
    }

    /**
     * Convert the lead into a deal, as core 2.7.0's DealCreate does from a
     * lead: the deal keeps the lead's id in `lead_id` and starts on the deal
     * pipeline's first stage, and LeadService::markConverted() stamps
     * `converted_at` and moves the lead to its pipeline's won stage.
     *
     * The lead is re-read inside the transaction, so a page or board opened
     * before someone else converted it makes no second deal. DealService
     * refuses a converted lead itself too; its ValidationException
     * (`lead_id`) is left to the caller.
     */
    public static function doConvertToDeal(Lead $lead): void
    {
        DB::transaction(function () use ($lead): void {
            $fresh = $lead->fresh();

            if ($fresh === null || $fresh->isConverted()) {
                return;
            }

            $payload = new Fluent([
                'lead_id' => $fresh->getKey(),
                'title' => $fresh->title,
                'description' => $fresh->description,
                'amount' => ($fresh->amount ?? 0) / 100,
                'currency' => $fresh->currency,
                'user_owner_id' => $fresh->user_owner_id,
                'pipeline_stage_id' => static::firstDealStageId(),
            ]);

            app(DealService::class)->create(
                $payload,
                $fresh->person,
                $fresh->organization,
            );

            app(LeadService::class)->markConverted($fresh);
        });

        $lead->refresh();
    }

    /**
     * The first stage of the first deal pipeline, where core 2.7.0 starts a
     * deal made from a lead.
     */
    protected static function firstDealStageId(): ?int
    {
        $stageId = Pipeline::query()
            ->where('model', Deal::class)
            ->first()
            ?->pipelineStages()
            ->orderBy('order')
            ->orderBy('id')
            ->value('id');

        return $stageId === null ? null : (int) $stageId;
    }

    /**
     * Whether the signed-in user may turn this lead into a deal: it is not
     * converted yet, Deals is enabled, and they may both edit the lead and
     * create a deal. Converting does both, and core 2.8.0 offers it on the
     * same terms (#185).
     */
    public static function canConvert(?Lead $lead): bool
    {
        return $lead !== null
            && ! $lead->isConverted()
            && static::mayConvert($lead);
    }

    /**
     * canConvert() without the lead's state, so that someone who may convert
     * it is told it already was rather than refused.
     */
    protected static function mayConvert(Lead $lead): bool
    {
        return LaravelCrmPlugin::get()->isModuleEnabled('deals')
            && static::canEdit($lead)
            && DealResource::canCreate();
    }

    public static function convertAction(): Action
    {
        return Action::make('convertToDeal')
            ->label(__('laravel-crm-filament::labels.actions.convert_to_deal'))
            ->icon('heroicon-o-arrow-right-circle')
            ->color('success')
            ->requiresConfirmation()
            ->visible(fn (?Lead $record): bool => static::canConvert($record))
            ->action(function (Lead $record): void {
                // Checked again as it runs: visible() decides what is drawn.
                abort_unless(static::mayConvert($record), Response::HTTP_FORBIDDEN);

                // The page may have been open since the lead was converted
                // elsewhere; core 2.7.0 turns such a lead away with this message.
                if ($record->fresh()?->isConverted()) {
                    static::refuseConversion(ucfirst(__('laravel-crm::lang.lead_already_converted')));

                    return;
                }

                try {
                    static::doConvertToDeal($record);
                } catch (ValidationException $exception) {
                    // DealService's own `lead_already_converted` check.
                    static::refuseConversion(static::firstServiceValidationMessage($exception));

                    return;
                }

                Notification::make()
                    ->title(__('laravel-crm-filament::labels.actions.convert_to_deal'))
                    ->success()
                    ->send();
            });
    }

    protected static function refuseConversion(string $message): void
    {
        Notification::make()
            ->title($message)
            ->danger()
            ->send();
    }

    /**
     * @return array<int, Action>
     */
    public static function listKanbanToggleActions(string $current): array
    {
        return [
            Action::make('viewToggle')
                ->label('')
                ->view('laravel-crm-filament::components.list-kanban-toggle', [
                    'current' => $current,
                    'listUrl' => static::getUrl('index'),
                    'kanbanUrl' => static::getUrl('kanban'),
                ]),
        ];
    }

    public static function backToIndexAction(): Action
    {
        return Action::make('backToIndex')
            ->label(__('laravel-crm-filament::labels.actions.back_to_leads'))
            ->icon('heroicon-o-arrow-left')
            ->color('gray')
            ->url(static::getUrl('index'));
    }
}
