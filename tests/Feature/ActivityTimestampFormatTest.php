<?php

use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use VentureDrake\LaravelCrm\Models\Activity;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Models\Task;
use VentureDrake\LaravelCrmFilament\Pages\ActivityFeed;
use VentureDrake\LaravelCrmFilament\RelationManagers\CrmActivitiesRelationManager;
use VentureDrake\LaravelCrmFilament\Resources\People\Pages\ViewPerson;
use VentureDrake\LaravelCrmFilament\Resources\Tasks\Pages\CreateTask;

use function Pest\Livewire\livewire;

/**
 * Core 2.7.5 (#159) prints an activity's created_at on the CRM clock, in the
 * `date_format` and `time_format` settings, through CrmTimezone::formatDateTime().
 * The panel's timeline partial (crm-activity.blade.php) copied core's old
 * hard-coded `m/d/Y h:i A` in the app timezone, and must follow.
 *
 * The app runs in UTC and the CRM in Australia/Sydney (UTC+11 in summer), and
 * the activity is logged at a UTC time that is already the next day in Sydney.
 */
beforeEach(function () {
    config(['app.timezone' => 'UTC']);
    date_default_timezone_set('UTC');

    $this->user = actingAsCrmAdmin();

    app('laravel-crm.settings')->set('timezone', 'Australia/Sydney');
    app('laravel-crm.settings')->forgetCache();

    // 14:00 UTC on 30 Nov is 01:00 on 1 Dec in Sydney.
    $this->travelTo(Carbon::parse('2026-11-30 14:00:00', 'UTC'));

    // What the partial printed before 2.7.5: app clock, hard-coded format.
    $this->oldTimestamp = '11/30/2026 02:00 PM';
});

afterEach(function () {
    $this->travelBack();
});

function activityTimestampFormats(): void
{
    app('laravel-crm.settings')->set('date_format', 'd/m/Y');
    app('laravel-crm.settings')->set('time_format', 'H:i');
    app('laravel-crm.settings')->forgetCache();
}

function activityTimestampRow(object $causer, ?object $timelineable = null): Activity
{
    return Activity::create(array_filter([
        'external_id' => (string) Str::uuid(),
        'log_name' => 'crm',
        'event' => 'created',
        'causeable_type' => $causer->getMorphClass(),
        'causeable_id' => $causer->id,
        'timelineable_type' => $timelineable?->getMorphClass(),
        'timelineable_id' => $timelineable?->id,
    ], fn ($value) => $value !== null));
}

function activityTimestampPerson(): Person
{
    return Person::create([
        'external_id' => (string) Str::uuid(),
        'first_name' => 'Timeline',
        'last_name' => 'Tester',
    ]);
}

describe('the activity feed page', function () {
    it('prints created_at on the CRM clock in the configured formats', function () {
        activityTimestampFormats();
        activityTimestampRow($this->user);

        livewire(ActivityFeed::class)
            ->assertSee('01/12/2026 01:00')
            ->assertDontSee($this->oldTimestamp);
    });

    it('falls back to the default formats when none are set', function () {
        activityTimestampRow($this->user);

        livewire(ActivityFeed::class)
            ->assertSee('2026-12-01 1:00 AM')
            ->assertDontSee($this->oldTimestamp);
    });
});

describe('the activity timeline on a related record', function () {
    it('prints created_at on the CRM clock in the configured formats', function () {
        activityTimestampFormats();
        $person = activityTimestampPerson();
        activityTimestampRow($this->user, $person);

        livewire(CrmActivitiesRelationManager::class, ['ownerRecord' => $person, 'pageClass' => ViewPerson::class])
            ->assertSee('01/12/2026 01:00')
            ->assertDontSee($this->oldTimestamp);
    });

    it('falls back to the default formats when none are set', function () {
        $person = activityTimestampPerson();
        activityTimestampRow($this->user, $person);

        livewire(CrmActivitiesRelationManager::class, ['ownerRecord' => $person, 'pageClass' => ViewPerson::class])
            ->assertSee('2026-12-01 1:00 AM')
            ->assertDontSee($this->oldTimestamp);
    });
});

/**
 * Core 2.7.5 (#158): core's own user selects post `0` for "Unallocated", which
 * the users foreign key rejected. The panel's selects are relationship selects
 * that send null, never `0`, so an unallocated task saves as null.
 */
it('saves a task with no owner or assignee as null', function () {
    livewire(CreateTask::class)
        ->fillForm([
            'name' => 'Unallocated',
            'user_owner_id' => null,
            'user_assigned_id' => null,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $task = Task::query()->sole();

    expect($task->getRawOriginal('user_owner_id'))->toBeNull()
        ->and($task->getRawOriginal('user_assigned_id'))->toBeNull();
});
