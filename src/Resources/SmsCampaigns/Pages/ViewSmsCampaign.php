<?php

namespace VentureDrake\LaravelCrmFilament\Resources\SmsCampaigns\Pages;

use Filament\Actions;
use Filament\Forms\Components\DateTimePicker;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Support\HtmlString;
use VentureDrake\LaravelCrm\Models\SmsCampaign;
use VentureDrake\LaravelCrm\Services\SmsCampaignService;
use VentureDrake\LaravelCrm\Sms\SmsCampaignMessage;
use VentureDrake\LaravelCrmFilament\Resources\SmsCampaigns\Pages\Concerns\HasSmsCampaignSendNowAction;
use VentureDrake\LaravelCrmFilament\Resources\SmsCampaigns\SmsCampaignResource;
use VentureDrake\LaravelCrmFilament\Support\SmsPlaceholders;
use VentureDrake\LaravelCrmFilament\Widgets\SmsCampaignSendsOverTimeChart;
use VentureDrake\LaravelCrmFilament\Widgets\SmsCampaignStatsWidget;
use VentureDrake\LaravelCrmFilament\Widgets\SmsCampaignTopUrlsWidget;

class ViewSmsCampaign extends ViewRecord
{
    use HasSmsCampaignSendNowAction;

    protected static string $resource = SmsCampaignResource::class;

    protected function getHeaderActions(): array
    {
        return [
            SmsCampaignResource::backToIndexAction(),
            Actions\Action::make('preview')
                ->label(__('laravel-crm-filament::labels.actions.preview'))
                ->icon('heroicon-o-eye')
                ->color('gray')
                ->modalHeading(fn (SmsCampaign $record) => 'Preview: ' . $record->name)
                ->modalSubmitAction(false)
                ->modalCancelActionLabel('Close')
                ->modalContent(function (SmsCampaign $record) {
                    $rendered = SmsCampaignMessage::renderPreview($record->body ?? '');
                    $segments = SmsCampaignMessage::segmentCount($record->body ?? '');

                    return new HtmlString(
                        SmsPlaceholders::html(SmsPlaceholders::campaignWarning($record)) .
                        '<div class="text-sm text-gray-500 mb-2">' . $segments . ' SMS segment(s)</div>' .
                        '<pre class="text-sm whitespace-pre-wrap font-sans">' . e($rendered) . '</pre>'
                    );
                }),
            $this->smsCampaignSendNowAction(),
            Actions\Action::make('schedule')
                ->label(__('laravel-crm-filament::labels.actions.schedule'))
                ->icon('heroicon-o-calendar')
                ->color('primary')
                ->visible(fn (SmsCampaign $record) => $record->isEditable())
                ->schema([
                    DateTimePicker::make('scheduled_at')
                        ->label(__('laravel-crm-filament::labels.campaign.send_at'))
                        ->required(),
                ])
                ->modalDescription(fn (SmsCampaign $record): ?string => SmsPlaceholders::campaignWarning($record))
                ->action(function (array $data, SmsCampaign $record): void {
                    app(SmsCampaignService::class)->schedule($record, $data['scheduled_at']);
                    Notification::make()->title('Campaign scheduled')->success()->send();
                }),
            Actions\Action::make('cancel')
                ->label(__('laravel-crm-filament::labels.actions.cancel'))
                ->icon('heroicon-o-x-circle')
                ->color('danger')
                ->requiresConfirmation()
                ->visible(fn (SmsCampaign $record) => $record->isCancellable())
                ->action(function (SmsCampaign $record): void {
                    app(SmsCampaignService::class)->cancel($record);
                    Notification::make()->title('Campaign cancelled')->success()->send();
                }),
            Actions\EditAction::make()
                ->visible(fn (SmsCampaign $record) => $record->isEditable())
                ->button()
                ->hiddenLabel()
                ->icon('heroicon-m-pencil-square'),
            Actions\DeleteAction::make()
                ->button()
                ->hiddenLabel()
                ->icon('heroicon-m-trash')
                ->requiresConfirmation(),
        ];
    }

    protected function getHeaderWidgets(): array
    {
        return [
            SmsCampaignStatsWidget::class,
        ];
    }

    public function getHeaderWidgetsColumns(): int | array
    {
        return 4;
    }

    protected function getFooterWidgets(): array
    {
        return [
            SmsCampaignSendsOverTimeChart::class,
            SmsCampaignTopUrlsWidget::class,
        ];
    }
}
