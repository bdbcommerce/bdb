<?php

namespace Tests\Feature;

use App\Models\TelegramUser;
use App\Models\User;
use App\Models\UzqrInvoice;
use App\Services\Uzqr\UzqrDesk;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

/** Security review of the UzQR admin alerts (UzqrDesk::toAdmins) and the "Latest payment codes" table. */
class SecurityUzqrAlertsTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'hook-secret';

    private const ADMINS = '-100777';

    private int $mid = 10;

    private array $create = [['invoice_id' => 'INV123', 'qr_text' => 'https://pay.uzqr.test/q/INV123'], 200];

    private array $status = [['error' => ['error_code' => 3001, 'message' => 'Invoice was not found']], 404];

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.telegram.bot_token' => '123456:abcdefTOKEN', 'services.telegram.webhook_secret' => self::SECRET, 'services.telegram.chat_id' => '-100555',
            'services.telegram.alert_chat_id' => self::ADMINS,
            'services.uzqr.base_url' => 'https://uzqr.test', 'services.uzqr.inn' => '301234567', 'services.uzqr.key' => 'secret-key', 'services.uzqr.fiscal_module' => 'AB123456789012']);
        Http::fake([
            'uzqr.test/api/v1/pos/invoice/create' => fn () => Http::response(...$this->create),
            'uzqr.test/api/v1/pos/invoice/status*' => fn () => Http::response(...$this->status),
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 901]]),
            '*' => Http::response([], 500),
        ]);
        Sleep::fake();
    }

    private function hook(array $update): void
    {
        static $id = 500000;
        $this->postJson('/telegram/webhook', ['update_id' => ++$id] + $update, ['X-Telegram-Bot-Api-Secret-Token' => self::SECRET])->assertOk();
    }

    private function bot(string $text, int $from = 7005, string $name = 'Aziz'): void
    {
        $this->hook(['message' => ['message_id' => ++$this->mid, 'date' => now()->getTimestamp(), 'text' => $text,
            'chat' => ['id' => $from, 'type' => 'private'], 'from' => ['id' => $from, 'first_name' => $name]]]);
    }

    private function group(string $text, int $from, int $chat = -1009001): void
    {
        $this->hook(['message' => ['message_id' => ++$this->mid, 'date' => now()->getTimestamp(), 'text' => $text,
            'chat' => ['id' => $chat, 'type' => 'supergroup', 'title' => 'Team'], 'from' => ['id' => $from, 'first_name' => 'Aziz']]]);
    }

    private function employee(int $id = 7005): TelegramUser
    {
        return TelegramUser::create(['telegram_id' => (string) $id, 'name' => 'Aziz', 'locale' => 'ru', 'contact_type' => 'employee']);
    }

    /** @return list<string> texts sent to the admins' chat */
    private function alerts(): array
    {
        return Http::recorded(fn (Request $r) => str_contains($r->url(), '/sendMessage') && (string) ($r->data()['chat_id'] ?? '') === self::ADMINS)
            ->map(fn ($pair) => (string) $pair[0]->data()['text'])->values()->all();
    }

    private function refuse(string $words): void
    {
        $this->create = [['error' => ['error_code' => 1001, 'message' => 'x', 'user_message' => $words]], 400];
    }

    public function test_uzqr_words_cannot_add_telegram_markup_to_the_admin_alert(): void
    {
        $this->employee();
        $this->refuse('<a href="tg://user?id=1">tap</a> <b>bold</b> &lt; <code>x</code> \'q\' "d"');
        $this->bot('10000 uzqr');

        $alert = $this->alerts()[0] ?? '';
        $this->assertStringContainsString('&lt;a href=&quot;tg://user?id=1&quot;&gt;tap&lt;/a&gt;', $alert);
        $this->assertStringContainsString('&amp;lt;', $alert);
        // The only tags are ours.
        $this->assertSame(['<b>', '</b>', '<code>', '</code>'], array_values(array_unique(preg_match_all('#</?[a-z][^>]*>#i', $alert, $m) ? $m[0] : [])));
        $this->assertSame('HTML', Http::recorded(fn (Request $r) => (string) ($r->data()['chat_id'] ?? '') === self::ADMINS)->first()[0]->data()['parse_mode']);
    }

    public function test_cutting_the_alert_never_leaves_half_an_entity_or_tag(): void
    {
        // Callers other than UzqrClient could hand toAdmins a long text: every cut position around the 600 limit.
        $desk = app(UzqrDesk::class);
        $method = new \ReflectionMethod($desk, 'toAdmins');
        foreach (range(590, 600) as $pad) {
            $method->invoke($desk, 'test', str_repeat('a', $pad).'<&"\'>'.str_repeat('<', 50), 'cut-'.$pad); // each on its own allowance
        }
        foreach ($this->alerts() as $alert) {
            $body = substr($alert, strpos($alert, '): ') + 3);
            $this->assertDoesNotMatchRegularExpression('/&(?!(lt|gt|amp|quot|#039);)/', $body);
            $this->assertStringNotContainsString('<', $body);
        }
        $this->assertCount(11, $this->alerts());
    }

    public function test_the_alert_carries_no_key_bot_token_or_inn(): void
    {
        $this->employee();
        $this->refuse('Bad key secret-key, token 123456:abcdefTOKEN');
        $this->bot('10000 uzqr');

        $alert = $this->alerts()[0] ?? 'none';
        $this->assertStringNotContainsString('secret-key', $alert);
        $this->assertStringNotContainsString('abcdefTOKEN', $alert);
        $this->assertStringNotContainsString('301234567', $alert);
    }

    /** OPEN FINDING 2: the same words are kept unmasked in uzqr_invoices.error, the employee's chat and the admin pages. */
    public function test_a_key_echoed_by_uzqr_is_not_stored_or_shown(): void
    {
        $this->employee();
        $this->refuse('Bad key secret-key, token 123456:abcdefTOKEN');
        $this->bot('10000 uzqr');

        $stored = (string) UzqrInvoice::sole()->error;
        $toEmployee = Http::recorded(fn (Request $r) => str_contains($r->url(), '/sendMessage') && (string) ($r->data()['chat_id'] ?? '') === '7005')->first()[0]->data()['text'];
        $page = $this->actingAs(User::factory()->create(['is_admin' => true]))->get(route('admin.uzqr-settings.edit'))->assertOk()->getContent();

        $this->assertStringNotContainsString('secret-key', $stored, 'uzqr_invoices.error keeps the API key');
        $this->assertStringNotContainsString('abcdefTOKEN', $stored, 'uzqr_invoices.error keeps the bot token');
        $this->assertStringNotContainsString('secret-key', $toEmployee, 'the employee is sent the API key');
        $this->assertStringNotContainsString('secret-key', $page, 'the settings page shows the API key');
    }

    /** OPEN FINDING 4: UzqrClient cuts to 200 characters before the key is masked, so the start of a key survives. */
    public function test_a_key_cut_by_the_200_character_limit_is_still_masked(): void
    {
        $this->employee();
        $this->refuse(str_repeat('a', 193).'secret-key');
        $this->bot('10000 uzqr');

        $this->assertStringNotContainsString('secret-', $this->alerts()[0] ?? 'none');
    }

    public function test_people_who_are_not_staff_cannot_reach_the_admin_chat(): void
    {
        config(['services.uzqr.key' => null]); // every command would be a fault
        TelegramUser::create(['telegram_id' => '7002', 'name' => 'Client', 'locale' => 'ru', 'contact_type' => 'client']);
        TelegramUser::create(['telegram_id' => '7004', 'name' => 'Supplier', 'locale' => 'ru', 'contact_type' => 'supplier']);
        foreach ([7002, 7003, 7004] as $who) {
            $this->bot('10000 uzqr', $who);
            $this->group('10000 uzqr', $who);
        }
        // An employee's words forwarded by someone else, and an employee writing as the group.
        $this->employee(7001);
        $this->hook(['message' => ['message_id' => ++$this->mid, 'date' => now()->getTimestamp(), 'text' => '10000 uzqr', 'forward_origin' => ['type' => 'user'],
            'chat' => ['id' => -1009001, 'type' => 'supergroup'], 'from' => ['id' => 7001, 'first_name' => 'Aziz']]]);
        $this->hook(['message' => ['message_id' => ++$this->mid, 'date' => now()->getTimestamp(), 'text' => '10000 uzqr', 'sender_chat' => ['id' => -1009001, 'type' => 'supergroup'],
            'chat' => ['id' => -1009001, 'type' => 'supergroup'], 'from' => ['id' => 7001, 'first_name' => 'Aziz']]]);

        $this->assertSame([], $this->alerts());
        $this->assertSame(0, UzqrInvoice::count());
    }

    public function test_one_chat_sends_the_admins_a_limited_number_of_alerts(): void
    {
        $this->employee();
        $this->refuse('Refused');
        foreach (range(1, 15) as $i) {
            $this->bot('10000 uzqr');
        }
        $this->assertCount(UzqrDesk::PROBLEMS_PER_HOUR, $this->alerts());
    }

    /** OPEN FINDING 1: each waiting code that ends with an error is one alert — no limit on the check() path. */
    public function test_many_codes_failing_at_once_do_not_flood_the_admin_chat(): void
    {
        foreach (range(1, 40) as $i) {
            UzqrInvoice::create(['external_id' => 'EXT'.$i, 'invoice_id' => 'INV'.$i, 'amount' => 10000, 'status' => 'pending', 'source' => 'group', 'chat_id' => '-1009001']);
        }
        $this->artisan('uzqr:check', ['--once' => true])->assertSuccessful();
        $this->artisan('uzqr:check', ['--once' => true])->assertSuccessful();

        $this->assertSame(0, UzqrInvoice::where('status', 'pending')->count());
        $this->assertLessThanOrEqual(10, count($this->alerts()), count($this->alerts()).' alerts were sent to the admin chat within two runs');
    }

    /** OPEN FINDING 3: the person's own slips use up the chat's allowance, so the next real fault never reaches the admins. */
    public function test_slips_do_not_silence_a_later_fault_alert(): void
    {
        $this->employee();
        foreach (range(1, UzqrDesk::PROBLEMS_PER_HOUR) as $i) {
            $this->bot('5 uzqr'); // below the minimum: the person's own slip
        }
        $this->assertSame([], $this->alerts());

        $this->refuse('Auth failed');
        $this->bot('10000 uzqr');
        $this->assertCount(1, $this->alerts(), 'the fault was not told to the admins');
    }

    public function test_the_latest_codes_table_escapes_names_and_uzqr_words(): void
    {
        $x = '<script>alert(1)</script><img src=x onerror=alert(2)>"\'';
        UzqrInvoice::create(['external_id' => 'EXT1', 'amount' => 10000, 'status' => 'failed', 'source' => 'bot', 'chat_id' => '7005', 'requested_by_name' => 'N'.$x, 'error' => 'E'.$x]);
        UzqrInvoice::create(['external_id' => 'EXT2', 'amount' => 10000, 'status' => 'x" onmouseover="alert(3)', 'source' => 'bot', 'chat_id' => '7005', 'pay_id' => 'PAYSECRET1', 'card_no' => '8600********1234']);

        $html = $this->actingAs(User::factory()->create(['is_admin' => true]))->get(route('admin.uzqr-settings.edit'))->assertOk()->getContent();
        $table = substr($html, strpos($html, 'id="latest"'));
        $this->assertStringNotContainsString('<script>alert(1)', $table);
        $this->assertStringNotContainsString('<img src=x', $table);
        $this->assertStringNotContainsString('onmouseover="alert(3)', $table);
        $this->assertStringContainsString('N&lt;script&gt;', $table);
        $this->assertStringContainsString('E&lt;script&gt;', $table);
        // No payer or payment data in this table.
        $this->assertStringNotContainsString('PAYSECRET1', $table);
        $this->assertStringNotContainsString('8600', $table);
        $this->assertStringNotContainsString('secret-key', $html);
    }

    public function test_the_page_is_for_admins_only(): void
    {
        $this->get(route('admin.uzqr-settings.edit'))->assertRedirect();
        $refused = $this->actingAs(User::factory()->create(['is_admin' => false]))->get(route('admin.uzqr-settings.edit'));
        $this->assertContains($refused->status(), [302, 403]);
        $this->assertStringNotContainsString('Latest payment codes', (string) $refused->getContent());
    }
}
