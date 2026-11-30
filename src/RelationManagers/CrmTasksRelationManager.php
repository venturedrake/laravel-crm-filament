<?php

namespace VentureDrake\LaravelCrmFilament\RelationManagers;

use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use VentureDrake\LaravelCrm\Models\Task;
use VentureDrake\LaravelCrmFilament\Concerns\RollsUpRelatedActivity;
use VentureDrake\LaravelCrmFilament\Support\CrmTaskTime;

class CrmTasksRelationManager extends TasksRelationManager
{
    use RollsUpRelatedActivity;

    protected string $view = 'laravel-crm-filament::crm-tasks';

    /**
     * @var array<string, mixed>|null
     */
    public ?array $data = [];

    public ?int $editingId = null;

    public function mount(): void
    {
        parent::mount();

        $this->form->fill([
            'name' => null,
            'description' => null,
            'start_at' => null,
            'due_at' => now()->startOfMinute(),
            'user_owner_id' => auth()->id(),
            'user_assigned_id' => null,
        ]);
    }

    public function form(Schema $schema): Schema
    {
        // The schema is a standalone Livewire form, so nothing binds a model to
        // it. The owner/assignee Selects use ->relationship(), which resolves
        // the relationship off the model; without one it hits null and the tab
        // 500s ("hasAttribute() on null"). The class string is enough: no
        // record means fill() still takes the plain arrays used below.
        return $schema
            ->model(Task::class)
            ->statePath('data')
            ->components([
                Forms\Components\TextInput::make('name')
                    ->label(__('laravel-crm-filament::labels.fields.task'))
                    ->required()
                    ->maxLength(255)
                    ->columnSpanFull(),
                Forms\Components\Textarea::make('description')
                    ->label(__('laravel-crm-filament::labels.fields.further_details'))
                    ->rows(3)
                    ->columnSpanFull(),
                // core's TaskService writes start_at unconditionally, so this
                // field has to exist or every save through here clears it.
                // Both run on the CRM clock (core 2.7.3), see CrmTaskTime.
                CrmTaskTime::picker('start_at')
                    ->label(__('laravel-crm-filament::labels.fields.when_does_it_start'))
                    ->seconds(false)
                    ->minutesStep(15),
                CrmTaskTime::picker('due_at')
                    ->label(__('laravel-crm-filament::labels.fields.whens_it_due'))
                    ->seconds(false)
                    // Same rule as core 2.7.0: only compare when a start was
                    // entered, so a due-only task still saves.
                    ->afterOrEqual(fn (Get $get): ?string => filled($get('start_at')) ? 'start_at' : null),
                Grid::make(2)->schema([
                    Forms\Components\Select::make('user_owner_id')
                        ->label(__('laravel-crm-filament::labels.fields.who_requested_the_task'))
                        ->relationship('ownerUser', 'name')
                        ->searchable()
                        ->preload(),
                    Forms\Components\Select::make('user_assigned_id')
                        ->label(__('laravel-crm-filament::labels.fields.who_is_responsible'))
                        ->relationship('assignedToUser', 'name')
                        ->searchable()
                        ->preload(),
                ]),
            ]);
    }

    public function createTask(): void
    {
        $data = $this->form->getState();

        $task = $this->getOwnerRecord()->tasks()->create([
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'start_at' => $data['start_at'] ?? null,
            'due_at' => $data['due_at'] ?? null,
            'user_owner_id' => $data['user_owner_id'] ?? auth()->id(),
            'user_assigned_id' => $data['user_assigned_id'] ?? null,
            'user_created_id' => auth()->id(),
        ]);

        static::logCrmActivity($this->getOwnerRecord(), $task);

        $this->form->fill([
            'name' => null,
            'description' => null,
            'start_at' => null,
            'due_at' => now()->startOfMinute(),
            'user_owner_id' => auth()->id(),
            'user_assigned_id' => null,
        ]);

        Notification::make()
            ->title('Task added')
            ->success()
            ->send();
    }

    public function editTask(int $id): void
    {
        $task = $this->getOwnerRecord()->tasks()->whereKey($id)->first();

        if ($task === null) {
            return;
        }

        $this->editingId = (int) $task->id;

        $this->form->fill([
            'name' => $task->name,
            'description' => $task->description,
            'start_at' => $task->start_at,
            'due_at' => $task->due_at,
            'user_owner_id' => $task->user_owner_id,
            'user_assigned_id' => $task->user_assigned_id,
        ]);
    }

    public function cancelEdit(): void
    {
        $this->editingId = null;

        $this->form->fill([
            'name' => null,
            'description' => null,
            'start_at' => null,
            'due_at' => now()->startOfMinute(),
            'user_owner_id' => auth()->id(),
            'user_assigned_id' => null,
        ]);
    }

    public function updateTask(): void
    {
        if ($this->editingId === null) {
            return;
        }

        $data = $this->form->getState();

        $task = $this->getOwnerRecord()->tasks()->whereKey($this->editingId)->first();

        if ($task === null) {
            $this->cancelEdit();

            return;
        }

        $task->update([
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'start_at' => $data['start_at'] ?? null,
            'due_at' => $data['due_at'] ?? null,
            'user_owner_id' => $data['user_owner_id'] ?? null,
            'user_assigned_id' => $data['user_assigned_id'] ?? null,
            'user_updated_id' => auth()->id(),
        ]);

        static::logCrmActivity($this->getOwnerRecord(), $task);

        $this->editingId = null;

        $this->form->fill([
            'name' => null,
            'description' => null,
            'start_at' => null,
            'due_at' => now()->startOfMinute(),
            'user_owner_id' => auth()->id(),
            'user_assigned_id' => null,
        ]);

        Notification::make()
            ->title('Task updated')
            ->success()
            ->send();
    }

    public function completeTask(int $id): void
    {
        $task = $this->getOwnerRecord()->tasks()->whereKey($id)->first();

        if ($task === null) {
            return;
        }

        $task->update([
            'completed_at' => now(),
            'user_updated_id' => auth()->id(),
        ]);

        static::logCrmActivity($this->getOwnerRecord(), $task);

        Notification::make()
            ->title('Task completed')
            ->success()
            ->send();
    }

    public function deleteTask(int $id): void
    {
        $task = $this->getOwnerRecord()->tasks()->whereKey($id)->first();

        if ($task === null) {
            return;
        }

        $task->delete();

        if ($this->editingId === (int) $id) {
            $this->editingId = null;
            $this->form->fill([
                'name' => null,
                'description' => null,
                'due_at' => now()->startOfMinute(),
                'user_owner_id' => auth()->id(),
                'user_assigned_id' => null,
            ]);
        }

        Notification::make()
            ->title('Task deleted')
            ->success()
            ->send();
    }
}
