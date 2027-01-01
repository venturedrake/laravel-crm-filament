<?php

use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use VentureDrake\LaravelCrm\Models\Deal;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\Pipeline;
use VentureDrake\LaravelCrmFilament\LaravelCrmPlugin;
use VentureDrake\LaravelCrmFilament\Resources\Leads\LeadResource;
use VentureDrake\LaravelCrmFilament\Resources\Leads\Pages\LeadKanban;
use VentureDrake\LaravelCrmFilament\Resources\Leads\Pages\ListLeads;
use VentureDrake\LaravelCrmFilament\Tests\RoleSeeder;
use VentureDrake\LaravelCrmFilament\Tests\Stubs\User;

use function Pest\Livewire\livewire;

/**
 * Core 2.8.0 (#185): Convert is for users who may edit the lead and create a
 * deal, with Deals enabled.
 */
beforeEach(function () {
    $pipeline = Pipeline::create(['external_id' => (string) Str::uuid(), 'name' => 'Leads', 'model' => Lead::class]);
    $stage = $pipeline->pipelineStages()->create(['external_id' => (string) Str::uuid(), 'name' => 'New', 'order' => 0]);

    $this->lead = Lead::create([
        'external_id' => (string) Str::uuid(), 'title' => 'Convert me', 'currency' => 'USD',
        'pipeline_id' => $pipeline->id, 'pipeline_stage_id' => $stage->id,
    ])->fresh();
});

function convertActingWith(array $permissions): void
{
    RoleSeeder::seed();

    $user = User::create(['name' => 'Rep', 'email' => 'rep-' . Str::random(8) . '@example.com', 'password' => bcrypt('secret')]);
    $user->givePermissionTo($permissions);
    test()->actingAs($user->fresh());
}

it('offers Convert only with both permissions', function (array $permissions, bool $offered) {
    convertActingWith(['view crm leads', ...$permissions]);

    $list = livewire(ListLeads::class);
    $board = livewire(LeadKanban::class)->assertSee('Convert me');

    if ($offered) {
        $list->assertTableActionVisible('convertToDeal', $this->lead);
        $board->assertSeeHtml('wire:click.stop="convertToDeal(');
    } else {
        $list->assertTableActionHidden('convertToDeal', $this->lead);
        $board->assertDontSeeHtml('wire:click.stop="convertToDeal(');
    }
})->with([
    'both' => [['edit crm leads', 'create crm deals'], true],
    'no deal permission' => [['edit crm leads'], false],
    'no lead permission' => [['create crm deals'], false],
]);

it('refuses a conversion the user may not make', function () {
    convertActingWith(['view crm leads', 'edit crm leads']);

    $action = LeadResource::convertAction()->record($this->lead);

    expect(fn () => $action->call())->toThrow(HttpException::class)
        ->and(fn () => (new LeadKanban)->convertToDeal($this->lead->external_id))->toThrow(HttpException::class)
        ->and(Deal::query()->count())->toBe(0);
});

it('does not convert when Deals is disabled', function () {
    actingAsCrmAdmin();
    config(['laravel-crm.modules' => ['leads']]);
    expect(LaravelCrmPlugin::get()->isModuleEnabled('deals'))->toBeFalse()
        ->and(LeadResource::canConvert($this->lead))->toBeFalse()
        ->and(fn () => LeadResource::convertAction()->record($this->lead)->call())->toThrow(HttpException::class)
        ->and(fn () => (new LeadKanban)->convertToDeal($this->lead->external_id))->toThrow(HttpException::class)
        ->and(Deal::query()->count())->toBe(0);
});
