<?php

namespace Tests\Feature;

use App\Services\VatssaDiscordState;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * VATSSA: tech hears when the Discord bot stops calling CC, and when it is back (22 Dec).
 */
class VatssaBotWatchTest extends TestCase
{
    use RefreshDatabase;

    private const BOT = 'test-bot-token-0123456789abcdefghijklmnop';

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Http::fake(['hooks.test/*' => Http::response([], 204)]);
        config(['vatssa.discord_bot_token' => self::BOT, 'vatssa.tech_alert_email' => 'tech@vatssa.test', 'vatssa.tech_alert_webhook' => 'https://hooks.test/abc']);
    }

    #[Test]
    public function the_bots_queue_claim_is_its_heartbeat(): void
    {
        $this->postJson(route('api.vatssa.discord-queue.claim'), [], ['Authorization' => 'Bearer ' . self::BOT])->assertOk();
        $this->assertNotNull(VatssaDiscordState::get('bot_seen_at'));
    }

    #[Test]
    public function tech_is_told_once_when_the_bot_goes_quiet_and_once_when_it_is_back(): void
    {
        $this->artisan('vatssa:bot-watch')->assertSuccessful();
        Http::assertNothingSent(); // never heard from the bot: nothing to say

        VatssaDiscordState::put('bot_seen_at', now()->subMinutes(5)->toIso8601String());
        $this->artisan('vatssa:bot-watch')->assertSuccessful();
        Http::assertNothingSent(); // five quiet minutes are not an outage

        VatssaDiscordState::put('bot_seen_at', now()->subMinutes(15)->toIso8601String());
        $this->artisan('vatssa:bot-watch')->assertSuccessful();
        $this->artisan('vatssa:bot-watch')->assertSuccessful();
        Http::assertSentCount(1);
        Http::assertSent(fn ($r) => str_contains($r['content'], 'bot offline'));

        $this->travel(1)->minutes();
        VatssaDiscordState::put('bot_seen_at', now()->toIso8601String());
        $this->artisan('vatssa:bot-watch')->assertSuccessful();
        $this->artisan('vatssa:bot-watch')->assertSuccessful();
        Http::assertSentCount(2);
        Http::assertSent(fn ($r) => str_contains($r['content'], 'back online'));
        $this->assertNull(VatssaDiscordState::get('bot_offline_alerted_at'));
    }

    #[Test]
    public function the_email_goes_without_a_webhook(): void
    {
        config(['vatssa.tech_alert_webhook' => null]);
        VatssaDiscordState::put('bot_seen_at', now()->subHour()->toIso8601String());
        $this->artisan('vatssa:bot-watch')->expectsOutputToContain('has not called Control Center')->assertSuccessful();
        Http::assertNothingSent();
    }
}
