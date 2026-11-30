<?php

use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Models\Task;
use VentureDrake\LaravelCrm\Support\CrmTimezone;
use VentureDrake\LaravelCrmFilament\Pages\CalendarPage;
use VentureDrake\LaravelCrmFilament\RelationManagers\CrmTasksRelationManager;
use VentureDrake\LaravelCrmFilament\RelationManagers\TasksRelationManager;
use VentureDrake\LaravelCrmFilament\Resources\Leads\Pages\EditLead;
use VentureDrake\LaravelCrmFilament\Resources\People\Pages\ViewPerson;
use VentureDrake\LaravelCrmFilament\Resources\Tasks\Pages\CreateTask;
use VentureDrake\LaravelCrmFilament\Resources\Tasks\Pages\EditTask;
use VentureDrake\LaravelCrmFilament\Resources\Tasks\Pages\ListTasks;
use VentureDrake\LaravelCrmFilament\Resources\Tasks\Pages\TaskKanban;
use VentureDrake\LaravelCrmFilament\Support\NextActivity;
use VentureDrake\LaravelCrmFilament\Widgets\TasksDueTodayList;

use function Pest\Livewire\livewire;

/**
 * Core 2.7.3 casts Task::start_at / due_at with CrmLocalDateTime: the columns
 * hold wall-clock time in the CRM timezone, which can differ from app.timezone.
 *
 * Here the app runs in UTC and the CRM in Australia/Sydney (UTC+11 in summer),
 * so every form, tab, board, widget and calendar query that still worked on the
 * app clock would be eleven hours out. The raw column value is what is asserted:
 * it must be exactly the wall time the user typed.
 */
beforeEach(function () {
    config(['app.timezone' => 'UTC']);
    date_default_timezone_set('UTC');

    $this->user = actingAsCrmAdmin();

    app('laravel-crm.settings')->set('timezone', 'Australia/Sydney');
    app('laravel-crm.settings')->forgetCache();

    // 14:00 UTC on 30 Nov is 01:00 on 1 Dec in Sydney: the two clocks are on
    // different calendar days.
    $this->travelTo(Carbon::parse('2026-11-30 14:00:00', 'UTC'));
});

afterEach(function () {
    $this->travelBack();
});

function crmTzTask(array $attributes = []): Task
{
    return Task::create(array_merge([
        'external_id' => (string) Str::uuid(),
        'name' => 'Timezone task',
    ], $attributes));
}

function crmTzPerson(): Person
{
    return Person::create([
        'external_id' => (string) Str::uuid(),
        'first_name' => 'Zone',
        'last_name' => 'Tester',
    ]);
}

it('runs with a CRM timezone that differs from the app timezone', function () {
    expect(CrmTimezone::name())->toBe('Australia/Sydney')
        ->and(config('app.timezone'))->toBe('UTC');
});

describe('the task resource form', function () {
    it('stores the typed wall time on create', function () {
        livewire(CreateTask::class)
            ->fillForm([
                'name' => 'Created',
                'start_at' => '2026-12-01 09:00',
                'due_at' => '2026-12-01 17:00:00',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $task = Task::query()->sole();

        expect($task->getRawOriginal('start_at'))->toBe('2026-12-01 09:00:00')
            ->and($task->getRawOriginal('due_at'))->toBe('2026-12-01 17:00:00');
    });

    it('stores the typed wall time on edit', function () {
        $task = crmTzTask(['start_at' => '2026-12-01 09:00:00', 'due_at' => '2026-12-01 17:00:00']);

        livewire(EditTask::class, ['record' => $task->external_id])
            ->fillForm([
                'start_at' => '2026-12-02 08:00',
                'due_at' => '2026-12-02 12:30:00',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $task->refresh();

        expect($task->getRawOriginal('start_at'))->toBe('2026-12-02 08:00:00')
            ->and($task->getRawOriginal('due_at'))->toBe('2026-12-02 12:30:00');
    });

    it('shows the stored CRM wall time in the pickers', function () {
        $task = crmTzTask(['start_at' => '2026-12-01 09:00:00', 'due_at' => '2026-12-01 17:00:00']);

        $state = livewire(EditTask::class, ['record' => $task->external_id])->get('data');

        expect($state['start_at'])->toBe('2026-12-01 09:00')
            ->and($state['due_at'])->toBe('2026-12-01 17:00:00');
    });

    it('does not move the task when saved without changes', function () {
        $task = crmTzTask(['start_at' => '2026-12-01 09:00:00', 'due_at' => '2026-12-01 17:00:00']);

        foreach (range(1, 3) as $ignored) {
            livewire(EditTask::class, ['record' => $task->external_id])
                ->call('save')
                ->assertHasNoFormErrors();
        }

        $task->refresh();

        expect($task->getRawOriginal('start_at'))->toBe('2026-12-01 09:00:00')
            ->and($task->getRawOriginal('due_at'))->toBe('2026-12-01 17:00:00');
    });
});

describe('the table-style tasks relation manager', function () {
    beforeEach(function () {
        $this->lead = Lead::create(['external_id' => (string) Str::uuid(), 'title' => 'Zone lead', 'currency' => 'USD']);
    });

    it('stores the typed wall time on create', function () {
        livewire(TasksRelationManager::class, ['ownerRecord' => $this->lead, 'pageClass' => EditLead::class])
            ->callAction(TestAction::make('create')->table(), data: [
                'name' => 'Created',
                'start_at' => '2026-12-01 09:00',
                'due_at' => '2026-12-01 17:00',
            ])
            ->assertHasNoActionErrors();

        $task = Task::query()->sole();

        expect($task->getRawOriginal('start_at'))->toBe('2026-12-01 09:00:00')
            ->and($task->getRawOriginal('due_at'))->toBe('2026-12-01 17:00:00');
    });

    it('stores the typed wall time on edit and keeps it on an unchanged save', function () {
        $task = $this->lead->tasks()->create([
            'name' => 'Edited',
            'start_at' => '2026-12-01 09:00:00',
            'due_at' => '2026-12-01 17:00:00',
        ]);

        $manager = livewire(TasksRelationManager::class, ['ownerRecord' => $this->lead, 'pageClass' => EditLead::class]);

        $manager->callAction(TestAction::make('edit')->table($task))
            ->assertHasNoActionErrors();

        $task->refresh();

        expect($task->getRawOriginal('start_at'))->toBe('2026-12-01 09:00:00')
            ->and($task->getRawOriginal('due_at'))->toBe('2026-12-01 17:00:00');

        $manager->callAction(TestAction::make('edit')->table($task), data: [
            'due_at' => '2026-12-03 11:00',
        ])->assertHasNoActionErrors();

        $task->refresh();

        expect($task->getRawOriginal('start_at'))->toBe('2026-12-01 09:00:00')
            ->and($task->getRawOriginal('due_at'))->toBe('2026-12-03 11:00:00');
    });
});

describe('the inline tasks relation manager', function () {
    beforeEach(function () {
        $this->person = crmTzPerson();
    });

    it('stores the typed wall time on create', function () {
        livewire(CrmTasksRelationManager::class, ['ownerRecord' => $this->person, 'pageClass' => ViewPerson::class])
            ->set('data.name', 'Created')
            // What the view's datetime-local input sends.
            ->set('data.due_at', '2026-12-01T17:00')
            ->call('createTask')
            ->assertHasNoErrors();

        expect(Task::query()->sole()->getRawOriginal('due_at'))->toBe('2026-12-01 17:00:00');
    });

    it('defaults a new task to now on the CRM clock', function () {
        livewire(CrmTasksRelationManager::class, ['ownerRecord' => $this->person, 'pageClass' => ViewPerson::class])
            ->set('data.name', 'Defaulted')
            ->call('createTask')
            ->assertHasNoErrors();

        expect(Task::query()->sole()->getRawOriginal('due_at'))->toBe('2026-12-01 01:00:00');
    });

    it('keeps the time on an unchanged update and stores a typed one', function () {
        $task = $this->person->tasks()->create([
            'name' => 'Inline',
            'start_at' => '2026-12-01 09:00:00',
            'due_at' => '2026-12-01 17:00:00',
        ]);

        livewire(CrmTasksRelationManager::class, ['ownerRecord' => $this->person, 'pageClass' => ViewPerson::class])
            ->call('editTask', $task->id)
            ->assertSet('data.due_at', '2026-12-01 17:00')
            ->call('updateTask')
            ->assertHasNoErrors()
            ->call('editTask', $task->id)
            ->set('data.due_at', '2026-12-04T10:15')
            ->call('updateTask')
            ->assertHasNoErrors();

        $task->refresh();

        expect($task->getRawOriginal('start_at'))->toBe('2026-12-01 09:00:00')
            ->and($task->getRawOriginal('due_at'))->toBe('2026-12-04 10:15:00');
    });
});

describe('the CRM clock near midnight', function () {
    beforeEach(function () {
        // Now is 2026-12-01 01:00 in Sydney.
        $this->dueToday = crmTzTask(['name' => 'Due today', 'due_at' => '2026-12-01 09:00:00']);
        // Yesterday on the CRM clock, but 30 Nov on the app clock too ("today").
        $this->overdue = crmTzTask(['name' => 'Overdue', 'due_at' => '2026-11-30 20:00:00']);
        // Already past on the CRM clock (00:30 < 01:00), but still in the
        // future if read as app-clock time.
        $this->justPast = crmTzTask(['name' => 'Just past', 'due_at' => '2026-12-01 00:30:00']);
        $this->later = crmTzTask(['name' => 'Later', 'due_at' => '2026-12-03 09:00:00']);
    });

    it('fills the Today and Overdue tabs by the CRM date', function () {
        livewire(ListTasks::class)
            ->set('activeTab', 'today')
            ->assertCanSeeTableRecords([$this->dueToday, $this->justPast])
            ->assertCanNotSeeTableRecords([$this->overdue, $this->later]);

        livewire(ListTasks::class)
            ->set('activeTab', 'overdue')
            ->assertCanSeeTableRecords([$this->overdue])
            ->assertCanNotSeeTableRecords([$this->dueToday, $this->justPast, $this->later]);
    });

    it('sorts the Kanban columns by the CRM date', function () {
        $columns = (new TaskKanban)->getTasksByStatus();

        $ids = fn (string $column): array => $columns[$column]->pluck('id')->sort()->values()->all();

        expect($ids('today'))->toBe(collect([$this->dueToday->id, $this->justPast->id])->sort()->values()->all())
            ->and($ids('overdue'))->toBe([$this->overdue->id])
            ->and($ids('open'))->toBe([$this->later->id]);
    });

    it('counts overdue tasks on the CRM clock in the dashboard widget', function () {
        $count = (new ReflectionMethod(TasksDueTodayList::class, 'overdueCount'))->invoke(null);

        expect($count)->toBe(2);
    });

    it('skips a task that is overdue on the CRM clock for Next activity', function () {
        $person = crmTzPerson();
        $person->tasks()->create(['name' => 'Just past', 'due_at' => '2026-12-01 00:30:00']);
        $person->tasks()->create(['name' => 'Next', 'due_at' => '2026-12-01 09:00:00']);

        $listed = NextActivity::eagerLoad(Person::query())->whereKey($person->id)->first();

        foreach ([NextActivity::for($listed), NextActivity::for($person->fresh())] as $next) {
            expect($next)->toBeInstanceOf(Carbon::class)
                ->and($next->format('Y-m-d H:i'))->toBe('2026-12-01 09:00')
                ->and($next->getTimezone()->getName())->toBe('Australia/Sydney');
        }
    });
});

describe('the calendar', function () {
    it('matches tasks to the range on the CRM clock', function () {
        $inside = crmTzTask(['name' => 'Inside', 'due_at' => '2026-12-01 09:00:00']);
        $before = crmTzTask(['name' => 'Before', 'due_at' => '2026-11-30 20:00:00']);

        // The Sydney day of 1 Dec, as a browser running in UTC sends it.
        $events = collect(livewire(CalendarPage::class)->instance()->getEventsForRange(
            '2026-11-30T13:00:00Z',
            '2026-12-01T13:00:00Z',
        ));

        $event = $events->firstWhere('id', 'task:' . $inside->external_id);

        expect($event)->not->toBeNull()
            ->and($event['start'])->toBe('2026-12-01T09:00:00+11:00')
            ->and($events->firstWhere('id', 'task:' . $before->external_id))->toBeNull();
    });

    it('keeps the dropped time when a due-only task is rescheduled', function () {
        $task = crmTzTask(['due_at' => '2026-12-01 09:00:00']);

        livewire(CalendarPage::class)->call('moveEvent', $task->external_id, 'task', '2026-12-02T22:00:00.000Z');

        expect($task->fresh()->getRawOriginal('due_at'))->toBe('2026-12-03 09:00:00');
    });

    it('moves both ends of a span when it is rescheduled', function () {
        $task = crmTzTask(['start_at' => '2026-12-01 09:00:00', 'due_at' => '2026-12-01 17:00:00']);

        // 10:00 on 2 Dec in Sydney.
        livewire(CalendarPage::class)->call('moveEvent', $task->external_id, 'task', '2026-12-01T23:00:00.000Z');

        $task->refresh();

        expect($task->getRawOriginal('start_at'))->toBe('2026-12-02 10:00:00')
            ->and($task->getRawOriginal('due_at'))->toBe('2026-12-02 18:00:00');
    });
});
