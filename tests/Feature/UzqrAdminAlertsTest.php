<?php

namespace Tests\Feature;

use App\Models\TelegramBusinessConnection;
use App\Models\TelegramUser;
use App\Models\User;
use App\Models\UzqrInvoice;
use App\Models\UzqrSetting;
use App\Services\Uzqr\UzqrDesk;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

/** UzQR errors in the admins' chat (throttling, no double messages) and the "Latest payment codes" table. */
class UzqrAdminAlertsTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'hook-secret';

    private int $mid = 10;

    private array $status = ['invoice_id' => 'INV123', 'status' => 1, 'pay_id' => null];

    private int $statusCode = 200;

    private array $create = [['error' => ['error_code' => 1001, 'message' => 'Auth failed', 'user_message' => '']], 401];

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.telegram.bot_token' => '123:abc', 'services.telegram.webhook_secret' => self::SECRET, 'services.telegram.chat_id' => '-100555',
            'services.telegram.alert_chat_id' => null,
            'services.uzqr.base_url' => 'https://uzqr.test', 'services.uzqr.inn' => '301234567', 'services.uzqr.key' => 'secret-key', 'services.uzqr.fiscal_module' => 'AB123456789012']);
        Http::fake([
            'uzqr.test/api/v1/pos/invoice/create' => fn () => Http::response(...$this->create),
            'uzqr.test/api/v1/pos/invoice/status*' => fn () => Http::response($this->status, $this->statusCode),
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 901]]),
        ]);
        Sleep::fake();
    }

    private function hook(array $update): void
    {
        static $id = 5000;
        $this->postJson('/telegram/webhook', ['update_id' => ++$id] + $update, ['X-Telegram-Bot-Api-Secret-Token' => self::SECRET])->assertOk();
    }

    private function bot(string $text, int $from = 7005): void
    {
        $this->hook(['message' => ['message_id' => ++$this->mid, 'date' => now()->getTimestamp(), 'text' => $text,
            'chat' => ['id' => $from, 'type' => 'private'], 'from' => ['id' => $from, 'first_name' => 'Aziz']]]);
    }

    private function group(string $text, int $chat = -1009001, int $from = 7001): void
    {
        $this->hook(['message' => ['message_id' => ++$this->mid, 'date' => now()->getTimestamp(), 'text' => $text,
            'chat' => ['id' => $chat, 'type' => 'supergroup', 'title' => 'BDB team'], 'from' => ['id' => $from, 'first_name' => 'Aziz']]]);
    }

    private function employee(int $id): TelegramUser
    {
        return TelegramUser::create(['telegram_id' => (string) $id, 'name' => 'Aziz', 'locale' => 'ru', 'contact_type' => 'employee']);
    }

    /** @return list<string> chat IDs of every sendMessage so far */
    private function to(): array
    {
        return Http::recorded(fn (Request $r) => str_contains($r->url(), '/sendMessage'))->map(fn ($pair) => (string) $pair[0]->data()['chat_id'])->values()->all();
    }

    private function texts(string $chat): array
    {
        return Http::recorded(fn (Request $r) => str_contains($r->url(), '/sendMessage') && (string) $r->data()['chat_id'] === $chat)->map(fn ($pair) => $pair[0]->data()['text'])->values()->all();
    }

    public function test_admin_alerts_are_limited_per_chat_per_hour(): void
    {
        config(['services.telegram.alert_chat_id' => '-100777']);
        $this->employee(7005);
        for ($i = 0; $i < UzqrDesk::PROBLEMS_PER_HOUR + 4; $i++) {
            $this->bot('10000 uzqr');
        }
        $counts = array_count_values($this->to());
        $this->assertSame(UzqrDesk::PROBLEMS_PER_HOUR, $counts['7005']);
        $this->assertSame(UzqrDesk::PROBLEMS_PER_HOUR, $counts['-100777']);
        $this->assertArrayNotHasKey('-100555', $counts, 'With an alerts chat the sales chat gets nothing.');

        // The same limit for a group.
        $this->employee(7001);
        for ($i = 0; $i < UzqrDesk::PROBLEMS_PER_HOUR + 4; $i++) {
            $this->group('10000 uzqr');
        }
        $counts = array_count_values($this->to());
        $this->assertSame(UzqrDesk::PROBLEMS_PER_HOUR, $counts['-1009001']);
        $this->assertSame(2 * UzqrDesk::PROBLEMS_PER_HOUR, $counts['-100777']);
    }

    public function test_without_an_alerts_chat_the_sales_chat_is_told_once(): void
    {
        $this->employee(7005);
        $this->bot('10000 uzqr');
        $this->assertSame(['7005', '-100555'], $this->to());

        $this->employee(7001);
        $this->group('10000 uzqr');
        $this->assertSame(['7005', '-100555', '-1009001', '-100555'], $this->to());

        // Premium: the customer's chat gets nothing, the admins one message.
        TelegramBusinessConnection::create(['connection_id' => 'bc1', 'user_id' => '9000', 'user_chat_id' => '9000', 'name' => 'Aziz', 'is_enabled' => true, 'can_reply' => true]);
        $this->employee(9000);
        $this->hook(['business_message' => ['message_id' => 6, 'date' => now()->getTimestamp(), 'business_connection_id' => 'bc1', 'text' => 'uzqr 10000',
            'chat' => ['id' => 7002, 'type' => 'private'], 'from' => ['id' => 9000, 'first_name' => 'Aziz']]]);
        $this->assertSame(['-100555'], array_slice($this->to(), 4));
        $this->assertStringContainsString('Premium-account chat', last($this->texts('-100555')));
    }

    public function test_no_admin_chat_at_all_and_the_bot_chat_being_the_admin_chat(): void
    {
        // Nothing configured: the person is still told, nothing else is sent, nothing breaks.
        config(['services.telegram.chat_id' => null]);
        $this->employee(7005);
        $this->bot('10000 uzqr');
        $this->assertSame(['7005'], $this->to());

        // The admin chat is this person's own chat with the bot: one message, not two.
        config(['services.telegram.alert_chat_id' => 7005]);
        $this->bot('10000 uzqr');
        $this->assertSame(['7005', '7005'], $this->to());
    }

    public function test_own_slips_stay_out_of_the_admin_chat_but_the_daily_limit_does_not(): void
    {
        config(['services.telegram.alert_chat_id' => '-100777']);
        $this->employee(7005);
        $this->bot('500 uzqr');
        $this->assertSame(['7005'], $this->to());

        UzqrSetting::current()->update(['daily_limit' => 1]);
        $this->create = [['invoice_id' => 'INV123', 'qr_text' => 'https://pay.uzqr.test/q/INV123'], 200];
        $this->bot('10000 uzqr'); // the one code of the day
        $this->bot('10000 uzqr');
        $this->assertSame(['7005', '7005', '-100777'], $this->to());
        $this->assertStringContainsString('limit of UzQR codes', last($this->texts('-100777')));
    }

    public function test_the_admin_alert_is_safe_html_without_the_key(): void
    {
        config(['services.telegram.alert_chat_id' => '-100777']);
        UzqrSetting::current()->forceFill(['api_key' => 'stored-settings-key'])->save();
        $this->create = [['error' => ['error_code' => 1001, 'message' => 'x', 'user_message' => 'Bad <b>key</b> stored-settings-key & secret-key '.str_repeat('Ж', 400)]], 401];
        $this->employee(7005);
        $this->bot('10000 uzqr');

        $alert = last($this->texts('-100777'));
        $this->assertStringNotContainsString('stored-settings-key', $alert);
        $this->assertStringContainsString('Bad &lt;b&gt;key&lt;/b&gt;', $alert);
        $this->assertStringContainsString('<code>7005</code>', $alert);
        $this->assertStringContainsString(route('admin.uzqr.index'), $alert);
        $this->assertLessThan(4096, mb_strlen($alert));
        $sent = Http::recorded(fn (Request $r) => str_contains($r->url(), '/sendMessage') && (string) $r->data()['chat_id'] === '-100777')->last()[0]->data();
        $this->assertSame('HTML', $sent['parse_mode']);
        // The person's own message is plain text (no parse_mode), key removed there too?
        $own = Http::recorded(fn (Request $r) => str_contains($r->url(), '/sendMessage') && (string) $r->data()['chat_id'] === '7005')->last()[0]->data();
        $this->assertArrayNotHasKey('parse_mode', $own);
    }

    public function test_a_code_given_up_after_days_is_told_to_the_admins_once(): void
    {
        config(['services.telegram.alert_chat_id' => '-100777']);
        $invoice = UzqrInvoice::create(['external_id' => 'EXT1', 'invoice_id' => 'INV9', 'amount' => 10000.5, 'status' => 'pending', 'source' => 'group', 'chat_id' => '-1009001']);
        $this->statusCode = 500;
        $this->status = [];

        // Cannot be asked, still young: keeps waiting, silent.
        app(UzqrDesk::class)->check($invoice);
        $this->assertSame(['pending', []], [$invoice->refresh()->status, $this->to()]);

        $invoice->forceFill(['created_at' => now()->subHours(UzqrDesk::GIVE_UP_HOURS + 1)])->save();
        app(UzqrDesk::class)->check($invoice->refresh());
        app(UzqrDesk::class)->check($invoice->refresh());
        $this->assertSame(['expired', ['-100777']], [$invoice->refresh()->status, $this->to()]);
        $this->assertStringContainsString('10 000.50', $this->texts('-100777')[0]);
        $this->assertStringContainsString('<code>-1009001</code>', $this->texts('-100777')[0]);

        // Plain endings (rejected by UzQR, expired unpaid) say nothing.
        $plain = UzqrInvoice::create(['external_id' => 'EXT2', 'invoice_id' => 'INV123', 'amount' => 10000, 'status' => 'pending', 'source' => 'bot', 'chat_id' => '7005']);
        [$this->statusCode, $this->status] = [200, ['invoice_id' => 'INV123', 'status' => 3]];
        app(UzqrDesk::class)->check($plain);
        $this->assertSame(['rejected', 1], [$plain->refresh()->status, count($this->to())]);
    }

    public function test_the_latest_codes_table_with_many_long_and_odd_rows(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $this->get(route('admin.uzqr-settings.edit'))->assertRedirect();
        $this->actingAs(User::factory()->create(['is_admin' => false]))->get(route('admin.uzqr-settings.edit'))->assertRedirect(route('admin.login'));

        $long = 'Ошибка <script>alert(1)</script> '.str_repeat('oʻzbekcha-xato-matni', 24);
        for ($i = 1; $i <= 20; $i++) {
            UzqrInvoice::create(['external_id' => 'EXT'.$i, 'amount' => 1000 + $i, 'status' => ['pending', 'paid', 'failed', 'rejected', 'cancelled', 'expired'][$i % 6], 'source' => 'bot',
                'chat_id' => '7005', 'requested_by_name' => $i === 20 ? str_repeat('Абдуллаев ', 10) : null, 'error' => $i === 19 ? $long : null,
                'paid_at' => $i % 6 === 1 ? now() : null, 'receipt_sent_at' => $i === 13 ? now() : null]);
        }
        UzqrInvoice::whereKey(18)->update(['status' => 'something-new']);

        $html = $this->actingAs($admin)->get(route('admin.uzqr-settings.edit'))->assertOk()->assertSee('All 20')->assertDontSee('No UzQR payment codes yet')->getContent();
        $table = substr($html, strpos($html, 'id="latest"'));
        $this->assertSame(15, substr_count($table, '<tr class="border-t'));
        $this->assertStringContainsString('1 020', $table);
        $this->assertStringContainsString('1 006', $table);
        $this->assertStringNotContainsString('1 005', $table);
        $this->assertLessThan(strpos($table, '1 019'), strpos($table, '1 020'), 'Newest first.');
        $this->assertStringNotContainsString('<script>alert(1)', $table);
        $this->assertStringContainsString('&lt;script&gt;', $table);
        $this->assertStringContainsString('something-new', $table);
        $this->assertStringContainsString('Sent ', $table);
        $this->assertStringContainsString('Not sent yet', $table);
        $this->assertStringContainsString('overflow-x-auto', $table);
        $this->assertStringNotContainsString('secret-key', $html);
    }
}
