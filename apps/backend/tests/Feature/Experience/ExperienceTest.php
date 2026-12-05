<?php

namespace Tests\Feature\Experience;

use EventOS\Modules\Events\Enums\EventStatus;
use EventOS\Modules\Events\Models\Event;
use EventOS\Modules\Experience\Models\EventExperience;
use EventOS\Modules\Experience\Models\PushDevice;
use EventOS\Modules\Experience\Models\PushNotification;
use EventOS\Modules\Experience\Push\FcmPushGateway;
use EventOS\Modules\Experience\Push\PushGateway;
use EventOS\Modules\Experience\Push\PushMessage;
use EventOS\Modules\Experience\Push\PushResult;
use EventOS\Modules\Identity\Authorization\SystemRoles;
use EventOS\Modules\Identity\Models\User;
use EventOS\Modules\Tenancy\Models\Organization;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ExperienceTest extends TestCase
{
    private Organization $org;

    private Event $event;

    private User $admin;

    /** @var list<PushMessage> */
    private array $sent = [];

    /** @var array<string, PushResult> token => forced result */
    private array $results = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->org = $this->organization();
        $this->event = $this->event($this->org, [
            'starts_at' => now()->addDays(10)->setTime(12, 0), 'ends_at' => now()->addDays(12)->setTime(23, 0), 'timezone' => 'Europe/Brussels',
        ], EventStatus::Published);
        $this->admin = $this->member($this->org);

        $test = $this;
        $this->app->instance(PushGateway::class, new class($test) implements PushGateway
        {
            public function __construct(private readonly ExperienceTest $test) {}

            public function send(array $messages): array
            {
                return array_map(fn (PushMessage $m) => $this->test->record($m), $messages);
            }
        });
    }

    public function record(PushMessage $m): PushResult
    {
        $this->sent[] = $m;

        return $this->results[$m->token] ?? PushResult::delivered();
    }

    private function as(User $user, string $method, string $path, array $data = [], array $headers = [], ?Event $event = null): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $this->app->forgetScopedInstances();
        Sanctum::actingAs($user);
        $event ??= $this->event;
        $org = Organization::query()->findOrFail($event->organization_id);

        return $this->json($method, $this->orgUrl($org, 'events/'.$event->uuid.'/'.ltrim($path, '/')), $data, $headers);
    }

    private function enableLanguages(): void
    {
        $this->as($this->admin, 'PATCH', 'experience', ['locales' => ['nl', 'en', 'fr'], 'default_locale' => 'nl'])->assertOk();
    }

    /** @return array{stage: string, artist: string, performance: string} */
    private function lineup(): array
    {
        $this->enableLanguages();
        $stage = $this->as($this->admin, 'POST', 'stages', ['name' => ['nl' => 'Hoofdpodium', 'en' => 'Main stage']])->assertCreated()->json('data.id');
        $artist = $this->as($this->admin, 'POST', 'artists', ['name' => 'The Testers', 'bio' => ['nl' => 'Belgische band'], 'country' => 'be'])->assertCreated()->json('data.id');
        $performance = $this->as($this->admin, 'POST', 'performances', [
            'artist' => $artist, 'stage' => $stage,
            'starts_at' => $this->event->starts_at->copy()->addHours(8)->toIso8601String(),
            'ends_at' => $this->event->starts_at->copy()->addHours(9)->toIso8601String(),
        ])->assertCreated()->json('data.id');

        return compact('stage', 'artist', 'performance');
    }

    /** @return array{id: string, secret: string} */
    private function device(string $token, string $locale = 'nl'): array
    {
        return $this->postJson(self::API.'/public/push-devices', ['platform' => 'android', 'token' => $token, 'locale' => $locale])->assertCreated()->json('data');
    }

    private function follow(array $device, array $data = [], ?Event $event = null): TestResponse
    {
        $event ??= $this->event;

        return $this->putJson(self::API.'/public/push-devices/'.$device['id'].'/subscriptions/'.$event->uuid, $data, ['X-Device-Secret' => $device['secret']]);
    }

    private function content(array $headers = []): TestResponse
    {
        return $this->getJson(self::API.'/public/events/'.$this->event->uuid.'/content', $headers);
    }

    // ---------------------------------------------------------------------------------

    public function test_settings_languages_branding_and_contact(): void
    {
        $this->as($this->admin, 'GET', 'experience')->assertOk()->assertJsonPath('data.locales', ['nl'])->assertJsonPath('data.default_locale', 'nl');

        $this->as($this->admin, 'PATCH', 'experience', ['locales' => ['en'], 'default_locale' => 'nl'])->assertUnprocessable()->assertJsonValidationErrors('default_locale');
        $this->as($this->admin, 'PATCH', 'experience', ['locales' => ['nl', 'xx']])->assertUnprocessable();
        $this->as($this->admin, 'PATCH', 'experience', ['primary_color' => 'red'])->assertUnprocessable()->assertJsonValidationErrors('primary_color');
        $this->as($this->admin, 'PATCH', 'experience', ['contact' => ['website' => 'javascript:alert(1)']])->assertUnprocessable();

        $this->as($this->admin, 'PATCH', 'experience', [
            'locales' => ['nl', 'en'], 'default_locale' => 'en', 'primary_color' => '#112233',
            'contact' => ['email' => 'info@festival.test', 'phone' => '+32 9 123 45 67', 'socials' => ['instagram' => 'https://instagram.com/festival']],
        ])->assertOk()
            ->assertJsonPath('data.default_locale', 'en')
            ->assertJsonPath('data.branding.primary_color', '#112233')
            ->assertJsonPath('data.event_branding.accent_color', null)
            ->assertJsonPath('data.contact.email', 'info@festival.test')
            ->assertJsonPath('data.contact.socials.instagram', 'https://instagram.com/festival')
            ->assertJsonPath('data.content_version', 2);

        // The public event (catalogue) shows the event's branding.
        $this->getJson(self::API.'/public/events/'.$this->event->uuid)->assertOk()->assertJsonPath('data.branding.primary_color', '#112233');
    }

    public function test_event_logo_and_artist_image_are_reencoded_and_replaced(): void
    {
        Storage::fake('public');
        $logo = $this->as($this->admin, 'POST', 'experience/logo', ['logo' => UploadedFile::fake()->image('logo.png', 1200, 600)])->assertOk()->json('data.event_branding.logo_url');
        $this->assertNotNull($logo);
        $path = EventExperience::acrossTenants()->where('event_id', $this->event->id)->value('logo_path');
        Storage::disk('public')->assertExists($path);
        $this->assertSame(512, getimagesizefromstring(Storage::disk('public')->get($path))[0]);

        $this->as($this->admin, 'POST', 'experience/logo', ['logo' => UploadedFile::fake()->create('x.svg', 2, 'image/svg+xml')])->assertUnprocessable()->assertJsonPath('code', 'invalid_image');
        $this->as($this->admin, 'DELETE', 'experience/logo')->assertOk()->assertJsonPath('data.event_branding.logo_url', null);
        Storage::disk('public')->assertMissing($path);

        $artist = $this->as($this->admin, 'POST', 'artists', ['name' => 'Foto'])->json('data.id');
        $this->as($this->admin, 'POST', "artists/{$artist}/image", ['image' => UploadedFile::fake()->image('a.jpg', 2000, 2000)])->assertOk()
            ->assertJsonPath('data.image_url', fn ($url) => str_ends_with($url, '.jpg'));
    }

    public function test_program_crud_validation_and_overlap(): void
    {
        $this->enableLanguages();
        ['stage' => $stage, 'artist' => $artist, 'performance' => $performance] = $this->lineup();

        // Default language required, disabled languages refused.
        $this->as($this->admin, 'POST', 'stages', ['name' => ['en' => 'Only English']])->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->as($this->admin, 'POST', 'stages', ['name' => ['nl' => 'X', 'de' => 'Y']])->assertUnprocessable()->assertJsonValidationErrors('name');

        $start = $this->event->starts_at->copy()->addHours(8);
        $this->as($this->admin, 'POST', 'performances', ['artist' => $artist, 'stage' => $stage, 'starts_at' => $start->copy()->addMinutes(30)->toIso8601String(), 'ends_at' => $start->copy()->addHours(2)->toIso8601String()])
            ->assertStatus(409)->assertJsonPath('code', 'stage_overlap');
        $this->as($this->admin, 'POST', 'performances', ['artist' => $artist, 'stage' => $stage, 'starts_at' => $start->toIso8601String(), 'ends_at' => $start->copy()->subHour()->toIso8601String()])
            ->assertUnprocessable()->assertJsonValidationErrors('ends_at');
        $this->as($this->admin, 'POST', 'performances', ['artist' => $artist, 'stage' => $stage, 'starts_at' => now()->addYears(2)->toIso8601String(), 'ends_at' => now()->addYears(2)->addHour()->toIso8601String()])
            ->assertUnprocessable()->assertJsonValidationErrors('starts_at');

        $program = $this->as($this->admin, 'GET', 'program')->assertOk()->json('data');
        $this->assertCount(1, $program['performances']);
        $this->assertSame($artist, $program['performances'][0]['artist']);

        $this->as($this->admin, 'DELETE', "stages/{$stage}")->assertStatus(409)->assertJsonPath('code', 'stage_has_performances');
        $this->as($this->admin, 'DELETE', "artists/{$artist}")->assertStatus(409)->assertJsonPath('code', 'artist_has_performances');
        $this->as($this->admin, 'DELETE', "performances/{$performance}")->assertNoContent();
        $this->as($this->admin, 'DELETE', "artists/{$artist}")->assertNoContent();
        $this->as($this->admin, 'DELETE', "stages/{$stage}")->assertNoContent();
    }

    public function test_content_bundle_is_versioned_with_etag_and_hides_unpublished_content(): void
    {
        $this->enableLanguages();
        $ids = $this->lineup();
        $hidden = $this->as($this->admin, 'POST', 'artists', ['name' => 'Secret act', 'published' => false])->json('data.id');
        $this->as($this->admin, 'POST', 'faq', ['question' => ['nl' => 'Mag ik een drinkbus meenemen?', 'en' => 'Can I bring a bottle?'], 'answer' => ['nl' => 'Ja, leeg.']])->assertCreated();
        $this->as($this->admin, 'POST', 'faq', ['question' => ['nl' => 'Concept'], 'answer' => ['nl' => '…'], 'published' => false])->assertCreated();
        $this->as($this->admin, 'POST', 'info-pages', ['category' => 'getting_there', 'title' => ['nl' => 'Bereikbaarheid'], 'body' => ['nl' => 'Met de trein tot Gent.']])->assertCreated();
        $this->as($this->admin, 'POST', 'info-pages', ['category' => 'nope', 'title' => ['nl' => 'x'], 'body' => ['nl' => 'y']])->assertUnprocessable();
        $this->as($this->admin, 'POST', 'news', ['title' => ['nl' => 'Welkom'], 'body' => ['nl' => 'De deuren gaan open om 12u.'], 'publish' => 'now'])->assertCreated();
        $this->as($this->admin, 'POST', 'news', ['title' => ['nl' => 'Concept'], 'body' => ['nl' => 'Nog niet']])->assertCreated()->assertJsonPath('data.status', 'draft');
        $this->as($this->admin, 'POST', 'news', ['title' => ['nl' => 'Later'], 'body' => ['nl' => 'Straks'], 'publish' => now()->addHour()->toIso8601String()])->assertCreated()->assertJsonPath('data.status', 'scheduled');

        $response = $this->content()->assertOk()
            ->assertJsonPath('data.format', 1)
            ->assertJsonPath('data.locales', ['nl', 'en', 'fr'])
            ->assertJsonPath('data.stages.0.name.en', 'Main stage')
            ->assertJsonCount(1, 'data.artists')
            ->assertJsonPath('data.performances.0.id', $ids['performance'])
            ->assertJsonCount(1, 'data.faq')
            ->assertJsonPath('data.faq.0.question.en', 'Can I bring a bottle?')
            ->assertJsonCount(1, 'data.info')
            ->assertJsonCount(1, 'data.news')
            ->assertJsonPath('data.news.0.title.nl', 'Welkom');
        $this->assertStringNotContainsString($hidden, $response->getContent());
        $this->assertStringNotContainsString('Concept', $response->getContent());
        $etag = $response->headers->get('ETag');
        $this->assertNotEmpty($etag);

        // Day schedule: festival day of the performance (local date, 06:00 cutoff).
        $this->assertSame($this->event->starts_at->copy()->setTimezone('Europe/Brussels')->addHours(8)->subHours(6)->toDateString(), $response->json('data.performances.0.day'));

        $this->assertSame($this->event->starts_at->copy()->setTimezone('Europe/Brussels')->addHours(8)->format('Y-m-d\\TH:i'), $response->json('data.performances.0.starts_local'));

        $this->content(['If-None-Match' => $etag])->assertStatus(304);

        // Any change: a new etag. A scheduled news post that comes due: a new etag too.
        $this->as($this->admin, 'PATCH', 'stages/'.$ids['stage'], ['color' => '#FF0000'])->assertOk();
        $etag2 = $this->content(['If-None-Match' => $etag])->assertOk()->headers->get('ETag');
        $this->assertNotSame($etag, $etag2);
        $this->travel(2)->hours();
        $this->content(['If-None-Match' => $etag2])->assertOk()->assertJsonCount(2, 'data.news');
    }

    public function test_content_of_a_draft_event_or_unknown_event_is_not_public(): void
    {
        $draft = $this->event($this->org, [], EventStatus::Draft);
        $this->getJson(self::API.'/public/events/'.$draft->uuid.'/content')->assertNotFound();
        $this->getJson(self::API.'/public/events/'.fake()->uuid().'/content')->assertNotFound();
    }

    public function test_announcement_reaches_followers_in_their_language(): void
    {
        $this->enableLanguages();
        $nl = $this->device(str_repeat('a', 40), 'nl');
        $fr = $this->device(str_repeat('b', 40), 'fr');
        $de = $this->device(str_repeat('c', 40), 'de');           // de not offered → default language
        $muted = $this->device(str_repeat('d', 40), 'en');
        $this->follow($nl)->assertOk()->assertJsonPath('data.push_enabled', true);
        $this->follow($fr)->assertOk();
        $this->follow($de)->assertOk();
        $this->follow($muted, ['news' => false])->assertOk();

        $this->as($this->admin, 'POST', 'push', ['title' => ['nl' => 'Regen', 'fr' => 'Pluie'], 'body' => ['nl' => 'Neem een poncho mee.', 'fr' => 'Prenez un poncho.']])
            ->assertStatus(202)->assertJsonPath('data.kind', 'announcement');

        $byToken = collect($this->sent)->keyBy('token');
        $this->assertCount(3, $byToken);
        $this->assertSame('Pluie', $byToken[str_repeat('b', 40)]->title);
        $this->assertSame('Regen', $byToken[str_repeat('a', 40)]->title);
        $this->assertSame('Regen', $byToken[str_repeat('c', 40)]->title);
        $this->assertSame('announcement', $byToken[str_repeat('a', 40)]->data['kind']);

        $push = PushNotification::acrossTenants()->firstOrFail();
        $this->assertSame(['sent', 3, 3, 0], [$push->status, $push->recipients, $push->delivered, $push->failed]);
        $this->as($this->admin, 'GET', 'push')->assertOk()->assertJsonPath('data.0.delivered', 3)->assertJsonPath('meta.news_subscribers', 3);
    }

    public function test_program_change_notifies_only_favoriters_and_invalid_tokens_are_retired(): void
    {
        $ids = $this->lineup();
        $fan = $this->device(str_repeat('f', 40));
        $other = $this->device(str_repeat('o', 40));
        $gone = $this->device(str_repeat('g', 40));
        $this->follow($fan, ['favorites' => [$ids['performance'], fake()->uuid()]])->assertOk()->assertJsonPath('data.subscriptions.0.favorites', [$ids['performance']]);
        $this->follow($other)->assertOk();
        $this->follow($gone, ['favorites' => [$ids['performance']]])->assertOk();
        $this->results[str_repeat('g', 40)] = PushResult::invalidToken('UNREGISTERED');

        // A change without notify_favorites sends nothing; a text-only change never notifies.
        $this->as($this->admin, 'PATCH', 'performances/'.$ids['performance'], ['title' => ['nl' => 'Akoestisch'], 'notify_favorites' => true])->assertOk()->assertJsonPath('data.push', null);
        $this->as($this->admin, 'PATCH', 'performances/'.$ids['performance'], ['status' => 'cancelled', 'notify_favorites' => true])->assertOk()
            ->assertJsonPath('data.status', 'cancelled')->assertJsonPath('data.push.audience', 'favorites')->assertJsonPath('data.push.delivered', 1)->assertJsonPath('data.push.failed', 1);

        $this->assertSame([str_repeat('f', 40), str_repeat('g', 40)], collect($this->sent)->pluck('token')->sort()->values()->all());
        $this->assertStringContainsString('Geannuleerd: The Testers', $this->sent[0]->body);
        $this->assertNotNull(PushDevice::query()->where('uuid', $gone['id'])->value('token_invalid_at'));

        $this->content()->assertJsonPath('data.performances.0.status', 'cancelled')->assertJsonPath('data.performances.0.changed_at', fn ($v) => $v !== null);
    }

    public function test_news_publish_can_push_once(): void
    {
        $device = $this->device(str_repeat('n', 40));
        $this->follow($device)->assertOk();

        $this->as($this->admin, 'POST', 'news', ['title' => ['nl' => 'Draft'], 'body' => ['nl' => 'x'], 'push' => true])->assertUnprocessable()->assertJsonPath('code', 'news_not_published');
        $post = $this->as($this->admin, 'POST', 'news', ['title' => ['nl' => 'Line-up compleet'], 'body' => ['nl' => str_repeat('Lang bericht. ', 50)], 'publish' => 'now', 'push' => true])
            ->assertCreated()->assertJsonPath('data.status', 'published')->assertJsonPath('data.push.status', 'sent')->json('data.id');
        $this->assertCount(1, $this->sent);
        $this->assertLessThanOrEqual(240, mb_strlen($this->sent[0]->body));
        $this->assertSame(['type' => 'news', 'id' => $post], array_intersect_key($this->sent[0]->data, ['type' => 1, 'id' => 1]));

        $this->as($this->admin, 'PATCH', 'news/'.$post, ['pinned' => true, 'push' => true])->assertOk()->assertJsonPath('data.pinned', true);
        $this->assertCount(1, $this->sent, 'a news post is pushed at most once');
    }

    public function test_push_rate_limit_per_event(): void
    {
        config(['eventos.push.max_per_event_per_hour' => 2]);
        $payload = ['title' => ['nl' => 'T'], 'body' => ['nl' => 'B']];
        $this->as($this->admin, 'POST', 'push', $payload)->assertStatus(202);
        $this->as($this->admin, 'POST', 'push', $payload)->assertStatus(202);
        $this->as($this->admin, 'POST', 'push', $payload)->assertStatus(429)->assertJsonPath('code', 'push_limit_reached');

        // A program change is still saved when its push is refused.
        $ids = $this->lineup();
        $this->as($this->admin, 'PATCH', 'performances/'.$ids['performance'], ['status' => 'cancelled', 'notify_favorites' => true])->assertOk()
            ->assertJsonPath('data.status', 'cancelled')->assertJsonPath('data.push_error.code', 'push_limit_reached');
    }

    public function test_push_device_secret_and_token_handling(): void
    {
        $device = $this->device(str_repeat('t', 40));
        $url = self::API.'/public/push-devices/'.$device['id'];
        $this->patchJson($url, ['locale' => 'en'])->assertNotFound();
        $this->patchJson($url, ['locale' => 'en'], ['X-Device-Secret' => 'wrong'])->assertNotFound();
        $this->patchJson($url, ['locale' => 'en'], ['X-Device-Secret' => $device['secret']])->assertOk()->assertJsonPath('data.locale', 'en');

        $stored = PushDevice::query()->where('uuid', $device['id'])->firstOrFail();
        $this->assertNotSame(str_repeat('t', 40), $stored->getRawOriginal('token'), 'token encrypted at rest');
        $this->assertNotSame($device['secret'], $stored->secret_hash);
        $this->assertArrayNotHasKey('secret_hash', $stored->toArray());

        // Reinstall: the same token on a new device is removed from the old one.
        $this->device(str_repeat('t', 40));
        $this->assertNull($stored->refresh()->token);

        // Following a draft event is impossible.
        $draft = $this->event($this->org, [], EventStatus::Draft);
        $this->follow($device, [], $draft)->assertNotFound();

        $this->follow($device)->assertOk();
        $this->deleteJson($url.'/subscriptions/'.$this->event->uuid, [], ['X-Device-Secret' => $device['secret']])->assertNoContent();
        $this->deleteJson($url, [], ['X-Device-Secret' => $device['secret']])->assertNoContent();
        $this->assertDatabaseMissing('push_devices', ['uuid' => $device['id']]);
    }

    public function test_fcm_gateway_payload_and_invalid_token(): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $pem);
        $credentials = tempnam(sys_get_temp_dir(), 'fcm');
        file_put_contents($credentials, json_encode(['client_email' => 'push@test.iam.gserviceaccount.com', 'private_key' => $pem, 'token_uri' => 'https://oauth2.googleapis.com/token']));

        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'ya29.test', 'expires_in' => 3600]),
            'fcm.googleapis.com/*' => fn (HttpRequest $r) => str_contains($r->body(), 'dead-token')
                ? Http::response(['error' => ['status' => 'NOT_FOUND', 'details' => [['errorCode' => 'UNREGISTERED']]]], 404)
                : Http::response(['name' => 'projects/p/messages/1']),
        ]);

        $gateway = new FcmPushGateway('demo-project', $credentials);
        $results = $gateway->send([
            new PushMessage('live-token-'.str_repeat('x', 20), 'android', 'Titel', 'Tekst', ['kind' => 'news']),
            new PushMessage('dead-token-'.str_repeat('x', 20), 'ios', 'Titel', 'Tekst', []),
        ]);
        unlink($credentials);

        $this->assertTrue($results[0]->delivered);
        $this->assertTrue($results[1]->tokenInvalid);
        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), 'projects/demo-project/messages:send')
            && $r->hasHeader('Authorization', 'Bearer ya29.test')
            && $r['message']['notification']['title'] === 'Titel'
            && ($r['message']['data']['kind'] ?? null) === 'news');
    }

    public function test_permissions_and_tenant_isolation(): void
    {
        $ids = $this->lineup();
        $staff = $this->member($this->org, SystemRoles::STAFF);
        $this->assign($this->event, $staff, SystemRoles::EVENT_STAFF);
        $this->as($staff, 'GET', 'program')->assertOk();
        $this->as($staff, 'POST', 'stages', ['name' => ['nl' => 'X']])->assertForbidden();
        $this->as($staff, 'POST', 'push', ['title' => ['nl' => 'X'], 'body' => ['nl' => 'Y']])->assertForbidden();
        $this->as($staff, 'PATCH', 'experience', ['primary_color' => '#000000'])->assertForbidden();

        $manager = $this->member($this->org, SystemRoles::STAFF);
        $this->assign($this->event, $manager, SystemRoles::EVENT_EVENT_MANAGER);
        $this->as($manager, 'POST', 'faq', ['question' => ['nl' => 'Q'], 'answer' => ['nl' => 'A']])->assertCreated();

        // Another organization: its admin cannot reach this event's content, not even by uuid
        // through its own event.
        $otherOrg = $this->organization();
        $otherEvent = $this->event($otherOrg, [], EventStatus::Published);
        $intruder = $this->member($otherOrg);
        $this->as($intruder, 'GET', 'program')->assertNotFound();  // not a member: the organization does not exist for them
        $this->as($intruder, 'PATCH', 'stages/'.$ids['stage'], ['color' => '#000000'], [], $otherEvent)->assertNotFound();
        $this->as($intruder, 'DELETE', 'performances/'.$ids['performance'], [], [], $otherEvent)->assertNotFound();
        $this->as($intruder, 'POST', 'performances', ['artist' => $ids['artist'], 'stage' => $ids['stage'], 'starts_at' => $otherEvent->starts_at->toIso8601String(), 'ends_at' => $otherEvent->starts_at->copy()->addHour()->toIso8601String()], [], $otherEvent)->assertNotFound();
        $this->assertSame([], $this->as($intruder, 'GET', 'program', [], [], $otherEvent)->assertOk()->json('data.stages'));

        // Push to the other event never reaches this event's followers.
        $device = $this->device(str_repeat('i', 40));
        $this->follow($device)->assertOk();
        $this->as($intruder, 'POST', 'push', ['title' => ['nl' => 'X'], 'body' => ['nl' => 'Y']], [], $otherEvent)->assertStatus(202);
        $this->assertSame([], $this->sent);
    }
}
