<?php

namespace VentureDrake\LaravelCrmFilament\Resources\SmsCampaigns\Pages;

use Filament\Actions\Action;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use VentureDrake\LaravelCrm\Services\SmsCampaignService;
use VentureDrake\LaravelCrmFilament\Resources\SmsCampaigns\SmsCampaignResource;
use VentureDrake\LaravelCrmFilament\Support\FormPayload;
use VentureDrake\LaravelCrmFilament\Support\SmsPlaceholders;

class CreateSmsCampaign extends CreateRecord
{
    protected static string $resource = SmsCampaignResource::class;

    /** Set for the one request in which the user confirmed the warning. */
    protected bool $placeholdersConfirmed = false;

    protected bool $creatingAnother = false;

    public function create(bool $another = false): void
    {
        $this->creatingAnother = $another;

        parent::create($another);
    }

    /**
     * A message with a placeholder that cannot be filled in is saved only once
     * the user has confirmed it, as in core 2.8.0. Runs after validation, so
     * the question is asked about a form that can be saved.
     */
    protected function beforeCreate(): void
    {
        if ($this->placeholdersConfirmed || SmsPlaceholders::warning($this->data['body'] ?? null) === null) {
            return;
        }

        $this->mountAction('confirmPlaceholders', ['another' => $this->creatingAnother]);

        $this->halt();
    }

    public function confirmPlaceholdersAction(): Action
    {
        return Action::make('confirmPlaceholders')
            ->requiresConfirmation()
            ->color('warning')
            ->modalHeading(ucfirst(__('laravel-crm::lang.sms_unsupported_placeholders_title')))
            ->modalDescription(fn (): ?string => SmsPlaceholders::warning($this->data['body'] ?? null))
            // The campaign starts as a draft, so nothing is sent yet.
            ->modalSubmitActionLabel(__('filament-panels::resources/pages/create-record.form.actions.create.label'))
            ->modalCancelActionLabel(ucfirst(__('laravel-crm::lang.go_back')))
            ->action(function (array $arguments): void {
                $this->placeholdersConfirmed = true;
                $this->create((bool) ($arguments['another'] ?? false));
            });
    }

    protected function handleRecordCreation(array $data): Model
    {
        return app(SmsCampaignService::class)->create(FormPayload::wrap($data)->toArray());
    }
}
