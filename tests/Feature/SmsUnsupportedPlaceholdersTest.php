<?php

use VentureDrake\LaravelCrm\Models\SmsCampaign;
use VentureDrake\LaravelCrm\Models\SmsTemplate;
use VentureDrake\LaravelCrmFilament\Resources\SmsCampaigns\Pages\CreateSmsCampaign;
use VentureDrake\LaravelCrmFilament\Resources\SmsCampaigns\Pages\EditSmsCampaign;
use VentureDrake\LaravelCrmFilament\Resources\SmsCampaigns\Pages\ViewSmsCampaign;
use VentureDrake\LaravelCrmFilament\Resources\SmsTemplates\Pages\CreateSmsTemplate;
use VentureDrake\LaravelCrmFilament\Support\SmsPlaceholders;

use function Pest\Livewire\livewire;

/**
 * Core 2.8.0 (#182): a placeholder an SMS cannot fill in is sent as written,
 * so the panel says so before it is.
 */
beforeEach(function () {
    actingAsCrmAdmin();
});

const SMS_BAD_BODY = 'Hi {first_name}, mail us at {email}';

function smsWarning(): string
{
    return __('laravel-crm::lang.sms_unsupported_placeholders', ['placeholders' => '{email}']);
}

function smsCampaign(string $status, string $body = SMS_BAD_BODY): SmsCampaign
{
    return tap(SmsCampaign::create(['name' => 'Sale', 'body' => $body, 'status' => $status]))->refresh();
}

it('names only the placeholders that are not supported', function () {
    expect(SmsPlaceholders::warning(SMS_BAD_BODY))->toBe(smsWarning())
        ->and(SmsPlaceholders::warning('Hi {first_name}'))->toBeNull()
        ->and(SmsPlaceholders::warning(null))->toBeNull();
});

it('warns on the campaign and template forms', function (string $page) {
    livewire($page)
        ->fillForm(['body' => 'Hi {first_name}'])
        ->assertDontSee(smsWarning())
        ->fillForm(['body' => SMS_BAD_BODY])
        ->assertSee(smsWarning());
})->with(['campaign' => CreateSmsCampaign::class, 'template' => CreateSmsTemplate::class]);

it('warns when a template brings the placeholder in, and on the edit form', function () {
    $template = SmsTemplate::create(['name' => 'Old', 'body' => SMS_BAD_BODY]);

    livewire(CreateSmsCampaign::class)->set('data.sms_template_id', $template->id)->assertSee(smsWarning());
    livewire(EditSmsCampaign::class, ['record' => smsCampaign('draft')->external_id])->assertSee(smsWarning());
});

it('asks before creating a campaign with one', function (bool $another) {
    $page = livewire(CreateSmsCampaign::class)
        ->fillForm(['name' => 'Sale', 'body' => SMS_BAD_BODY])
        ->call('create', $another)
        ->assertHasNoErrors()
        ->assertActionMounted('confirmPlaceholders');
    expect(SmsCampaign::query()->count())->toBe(0);

    $page->callMountedAction();
    expect(SmsCampaign::query()->sole())->body->toBe(SMS_BAD_BODY)->status->toBe('draft');

    $another ? $page->assertNoRedirect()->assertSchemaStateSet(['body' => null]) : $page->assertRedirect();
})->with(['create' => false, 'create another' => true]);

it('creates a campaign without one straight away', function () {
    livewire(CreateSmsCampaign::class)
        ->fillForm(['name' => 'Sale', 'body' => 'Hi {first_name}'])
        ->call('create')
        ->assertHasNoFormErrors()
        ->assertActionNotMounted('confirmPlaceholders');

    expect(SmsCampaign::query()->count())->toBe(1);
});

it('reports an invalid form before asking', function () {
    livewire(CreateSmsCampaign::class)
        ->fillForm(['body' => SMS_BAD_BODY])
        ->call('create')
        ->assertHasFormErrors(['name'])
        ->assertActionNotMounted('confirmPlaceholders');
});

it('warns on a campaign that can still be stopped', function (string $status, bool $warned) {
    $page = livewire(ViewSmsCampaign::class, ['record' => smsCampaign($status)->external_id]);
    $warned ? $page->assertSee(smsWarning()) : $page->assertDontSee(smsWarning());

    $page->mountAction('preview');
    $preview = (string) $page->instance()->getMountedAction()->getModalContent();
    expect(str_contains($preview, e(smsWarning())))->toBe($warned);
})->with([['draft', true], ['scheduled', true], ['sent', false]]);

it('repeats the warning where the campaign is sent or scheduled', function () {
    $page = livewire(ViewSmsCampaign::class, ['record' => smsCampaign('draft')->external_id]);

    foreach (['sendNow', 'schedule'] as $action) {
        $page->mountAction($action);
        expect((string) $page->instance()->getMountedAction()->getModalDescription())->toContain(smsWarning());
        $page->unmountAction();
    }
});
