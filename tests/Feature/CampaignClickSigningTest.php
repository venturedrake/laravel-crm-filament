<?php

use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use VentureDrake\LaravelCrm\Jobs\SendEmailCampaignRecipient;
use VentureDrake\LaravelCrm\Jobs\SendSmsCampaignRecipient;
use VentureDrake\LaravelCrm\Mail\EmailCampaignMessage;
use VentureDrake\LaravelCrm\Models\EmailCampaign;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Models\SmsCampaign;
use VentureDrake\LaravelCrm\Services\ClickSendService;
use VentureDrake\LaravelCrm\Services\SettingService;
use VentureDrake\LaravelCrmFilament\Resources\EmailCampaigns\Pages\ViewEmailCampaign;
use VentureDrake\LaravelCrmFilament\Resources\SmsCampaigns\Pages\ViewSmsCampaign;

use function Pest\Livewire\livewire;

/**
 * Core 2.7.2 security release: campaign click links are signed.
 *
 * Before 2.7.2 a click link was `/p/{email|sms}/c/{token}?u=<base64 url>` with
 * nothing tying `u` to the token, so anyone with (or guessing) a recipient
 * token could record clicks for them and bounce visitors through the CRM's
 * host to any http(s) URL.
 *
 * The panel never builds these links: its Send now action dispatches core's
 * send jobs, which render the message. These tests send through the panel and
 * check the links that come out are signed, and that the Clicks tab (the
 * campaign's `clicks` relation) only records clicks that pass the signature.
 */
const SIGNING_DESTINATION = 'https://example.com/offer?ref=spring';

beforeEach(function () {
    actingAsCrmAdmin();
});

function signingBase64Url(string $url): string
{
    return rtrim(strtr(base64_encode($url), '+/', '-_'), '=');
}

/**
 * Send a one-recipient campaign through the panel's View page "Send now"
 * action, run the queued core job, and return the click link it sent.
 *
 * @return array{campaign: EmailCampaign|SmsCampaign, recipient: mixed, link: string, route: string}
 */
function signingSendThroughPanel(string $channel): array
{
    Queue::fake();

    $person = Person::create(['first_name' => 'Ann', 'last_name' => 'Signing']);

    if ($channel === 'email') {
        $person->emails()->create(['address' => 'ann@example.com', 'primary' => true, 'subscribed' => true]);

        $campaign = EmailCampaign::create([
            'name' => 'Spring sale',
            'subject' => 'Hello {first_name}',
            'body' => '<p><a href="' . e(SIGNING_DESTINATION) . '">See the offer</a></p>',
            'status' => 'draft',
            'audience_type' => EmailCampaign::AUDIENCE_ALL,
        ]);

        livewire(ViewEmailCampaign::class, ['record' => $campaign->external_id])
            ->callAction('sendNow');

        $job = Queue::pushed(SendEmailCampaignRecipient::class)->sole();

        Mail::fake();
        $job->handle();

        $html = Mail::sent(EmailCampaignMessage::class)->sole()->render();
        preg_match('#href="([^"]*/p/email/c/[^"]+)"#', $html, $match);

        return [
            'campaign' => $campaign->fresh(),
            'recipient' => $job->recipient->fresh(),
            'link' => html_entity_decode($match[1] ?? '', ENT_QUOTES | ENT_HTML5),
            'route' => 'laravel-crm.email-tracking.click',
        ];
    }

    $person->phones()->create(['number' => '+15555550100', 'primary' => true, 'type' => 'mobile', 'subscribed' => true]);

    $campaign = SmsCampaign::create([
        'name' => 'Spring sale',
        'body' => 'Spring sale: ' . SIGNING_DESTINATION . ' today only.',
        'status' => 'draft',
    ]);

    livewire(ViewSmsCampaign::class, ['record' => $campaign->external_id])
        ->callAction('sendNow');

    $job = Queue::pushed(SendSmsCampaignRecipient::class)->sole();

    $clickSend = new class(app(SettingService::class)) extends ClickSendService
    {
        public ?string $body = null;

        public function defaultFrom(): ?string
        {
            return null;
        }

        public function sendSms(string $to, string $body, ?string $from = null, ?string $customString = null): array
        {
            $this->body = $body;

            return ['ok' => true, 'message_id' => 'test-1', 'status' => 'SUCCESS', 'error' => null];
        }
    };

    $job->handle($clickSend);

    preg_match('#\S*/p/sms/c/\S+#', (string) $clickSend->body, $match);

    return [
        'campaign' => $campaign->fresh(),
        'recipient' => $job->recipient->fresh(),
        'link' => $match[0] ?? '',
        'route' => 'laravel-crm.sms-tracking.click',
    ];
}

it('sends signed click links from the panel Send now action', function (string $channel) {
    ['recipient' => $recipient, 'link' => $link] = signingSendThroughPanel($channel);

    expect($recipient->status)->toBe('sent')
        ->and($link)->toContain('/p/' . $channel . '/c/' . $recipient->tracking_token)
        ->and($link)->toContain('signature=')
        ->and($link)->toContain('u=' . signingBase64Url(SIGNING_DESTINATION));
})->with(['email', 'sms']);

it('records a click on the Clicks tab and redirects for a signed link', function (string $channel) {
    ['campaign' => $campaign, 'recipient' => $recipient, 'link' => $link] = signingSendThroughPanel($channel);

    $this->withHeader('User-Agent', 'Mozilla/5.0 (Macintosh)')
        ->get($link)
        ->assertRedirect(SIGNING_DESTINATION);

    expect($campaign->clicks()->pluck('original_url')->all())->toBe([SIGNING_DESTINATION])
        ->and($recipient->fresh()->clicks_count)->toBe(1)
        ->and($campaign->fresh()->clicks_count)->toBe(1)
        ->and($campaign->fresh()->unique_clicks_count)->toBe(1);
})->with(['email', 'sms']);

it('refuses an unsigned legacy click link without recording it', function (string $channel) {
    ['campaign' => $campaign, 'recipient' => $recipient, 'route' => $route] = signingSendThroughPanel($channel);

    $legacy = route($route, ['token' => $recipient->tracking_token]) . '?u=' . signingBase64Url('https://evil.example/phish');

    $this->withHeader('User-Agent', 'Mozilla/5.0 (Macintosh)')
        ->get($legacy)
        ->assertForbidden();

    expect($campaign->clicks()->count())->toBe(0)
        ->and($recipient->fresh()->clicks_count)->toBe(0)
        ->and($campaign->fresh()->clicks_count)->toBe(0)
        ->and($campaign->fresh()->unique_clicks_count)->toBe(0);
})->with(['email', 'sms']);

it('refuses a signed link whose destination was swapped', function (string $channel) {
    ['campaign' => $campaign, 'recipient' => $recipient, 'link' => $link] = signingSendThroughPanel($channel);

    $tampered = str_replace(
        'u=' . signingBase64Url(SIGNING_DESTINATION),
        'u=' . signingBase64Url('https://evil.example/phish'),
        $link,
    );

    expect($tampered)->not->toBe($link);

    $this->withHeader('User-Agent', 'Mozilla/5.0 (Macintosh)')
        ->get($tampered)
        ->assertForbidden();

    expect($campaign->clicks()->count())->toBe(0)
        ->and($recipient->fresh()->clicks_count)->toBe(0);
})->with(['email', 'sms']);
