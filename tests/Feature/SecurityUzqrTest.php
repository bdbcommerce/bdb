<?php

namespace Tests\Feature;

use App\Http\Middleware\AdminMiddleware;
use App\Models\SalesAssistantSetting;
use App\Models\TelegramBusinessConnection;
use App\Models\TelegramUser;
use App\Models\User;
use App\Models\UzqrInvoice;
use App\Services\Uzqr\UzqrDesk;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

/**
 * Security review of the UzQR payment codes (2026-12-01). Tests named test_finding_* state the SAFE behaviour and
 * fail while the finding is open; the others are guards that pass today.
 */
class SecurityUzqrTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'hook-secret';

    private int $mid = 10;

    private array $status = [['invoice_id' => 'INV123', 'status' => 1, 'pay_id' => null], 200];

    private array $create = [['invoice_id' => 'INV123', 'qr_text' => 'https://pay.uzqr.test/q/INV123'], 200];

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.telegram.bot_token' => '123:abc', 'services.telegram.webhook_secret' => self::SECRET, 'services.telegram.chat_id' => '-100555',
            'services.uzqr.base_url' => 'https://uzqr.test', 'services.uzqr.inn' => '301234567', 'services.uzqr.key' => 'secret-key', 'services.uzqr.fiscal_module' => 'AB123456789012']);
        Http::fake([
            'uzqr.test/api/v1/pos/invoice/create' => fn () => Http::response(...$this->create),
            'uzqr.test/api/v1/pos/invoice/status*' => fn () => Http::response(...$this->status),
            'uzqr.test/api/v1/pos/invoice/cancel' => Http::response('', 200),
            'uzqr.test/api/v1/pos/receipt/send' => Http::response('', 200),
            'api.telegram.org/*/sendPhoto' => Http::response(['ok' => true, 'result' => ['message_id' => 900]]),
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 901]]),
            '*' => Http::response('unexpected outgoing request', 500),
        ]);
        Sleep::fake();
    }

    private function hook(array $update): void
    {
        static $id = 5000;
        $this->postJson('/telegram/webhook', ['update_id' => ++$id] + $update, ['X-Telegram-Bot-Api-Secret-Token' => self::SECRET])->assertOk();
    }

    private function group(string $text, array $from, array $extra = [], int $chat = -1009001): void
    {
        $this->hook(['message' => $extra + ['message_id' => ++$this->mid, 'date' => now()->getTimestamp(), 'text' => $text,
            'chat' => ['id' => $chat, 'type' => 'supergroup', 'title' => 'Some group'], 'from' => $from + ['first_name' => 'X']]]);
    }

    private function business(string $text, int $from, string $connection = 'bc1', array $extra = [], string $key = 'business_message'): void
    {
        $this->hook([$key => $extra + ['message_id' => 6, 'date' => now()->getTimestamp(), 'business_connection_id' => $connection, 'text' => $text,
            'chat' => ['id' => 7002, 'type' => 'private'], 'from' => ['id' => $from, 'first_name' => 'X']]]);
    }

    private function hits(string $part): int
    {
        return Http::recorded(fn (Request $r) => str_contains($r->url(), $part))->count();
    }

    private function messages(): array
    {
        return Http::recorded(fn (Request $r) => str_contains($r->url(), '/sendMessage'))->values()->map(fn ($pair) => $pair[0]->data())->all();
    }

    private function employee(int $id = 7001): TelegramUser
    {
        return TelegramUser::create(['telegram_id' => (string) $id, 'name' => 'Aziz', 'locale' => 'ru', 'contact_type' => 'employee']);
    }

    private function pending(array $extra = []): UzqrInvoice
    {
        return UzqrInvoice::create($extra + ['external_id' => 'A'.random_int(1000, 999999), 'invoice_id' => 'INV123', 'amount' => 10000, 'status' => 'pending', 'source' => 'group', 'chat_id' => '-1009001']);
    }

    // ---- Open findings (these fail until fixed) ------------------------------------------------------------

    /**
     * Anyone with Telegram Premium can connect a Business-mode bot to their OWN account. Telegram then sends a
     * business_connection update, it is stored without any allow-list, and that stranger is "the owner".
     */
    public function test_finding_a_stranger_who_connects_the_bot_to_their_own_premium_account_gets_no_invoice(): void
    {
        $this->hook(['business_connection' => ['id' => 'evil1', 'user' => ['id' => 666001, 'first_name' => 'Stranger'], 'user_chat_id' => 666001,
            'date' => now()->getTimestamp(), 'is_enabled' => true, 'rights' => ['can_reply' => true]]]);
        $this->assertNull(TelegramUser::firstWhere('telegram_id', '666001')?->contact_type); // nobody on our side knows this person
        $this->business('uzqr 99 000 000', 666001, 'evil1');

        $this->assertSame([0, 0, 0], [UzqrInvoice::count(), $this->hits('uzqr.test'), $this->hits('/sendPhoto')],
            'A Premium account nobody approved created a real UzQR invoice on the company merchant account.');
    }

    /** Telegram @usernames are not identities: a released or mistyped one can be taken by anybody. */
    public function test_finding_a_stranger_holding_a_listed_username_gets_no_invoice(): void
    {
        SalesAssistantSetting::current()->forceFill(['employee_ids' => '@aziz_bdb'])->save();

        // In a group of their own, to which they added the bot…
        $this->group('uzqr 50 000', ['id' => 666002, 'username' => 'Aziz_BDB'], chat: -1006660001);
        // …and in the bot's private chat.
        $this->hook(['message' => ['message_id' => 5, 'date' => now()->getTimestamp(), 'text' => 'uzqr 50 000', 'chat' => ['id' => 666003, 'type' => 'private'],
            'from' => ['id' => 666003, 'first_name' => 'Stranger', 'username' => 'aziz_bdb']]]);

        $this->assertSame([0, 0], [UzqrInvoice::count(), $this->hits('uzqr.test')], 'Staff rights were given by @username alone.');
    }

    /** "A customer must never be shown internal errors": a group is often a client group. */
    public function test_finding_internal_errors_are_not_posted_in_a_group(): void
    {
        $this->employee();
        config(['services.uzqr.key' => null]);
        $this->group('10000 uzqr', ['id' => 7001]);
        config(['services.uzqr.key' => 'secret-key']);
        $this->create = [['error' => ['error_code' => 2004, 'message' => 'x', 'user_message' => 'Fiscal module AB123456789012 is blocked for INN 301234567']], 400];
        $this->group('10000 uzqr', ['id' => 7001]);

        $inGroup = json_encode(array_values(array_filter($this->messages(), fn ($m) => (string) $m['chat_id'] === '-1009001')), JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('.env', $inGroup);
        $this->assertStringNotContainsString('UZQR_API_KEY', $inGroup);
        $this->assertStringNotContainsString('Fiscal module', $inGroup, 'The provider\'s raw error text was posted in the group.');
    }

    /** `uzqr:check` and the admin "Check now" (or two overlapping runs) each hold their own copy of the row. */
    public function test_finding_two_checks_at_once_announce_the_payment_once(): void
    {
        $invoice = $this->pending();
        $this->status = [['invoice_id' => 'INV123', 'status' => 2, 'pay_id' => 'PAY1'], 200];
        $first = UzqrInvoice::find($invoice->id);
        $second = UzqrInvoice::find($invoice->id); // loaded before the first one saved

        app(UzqrDesk::class)->check($first);
        app(UzqrDesk::class)->check($second);

        $this->assertSame(2, $this->hits('/sendMessage'), 'The "paid" notice (chat + sales chat) was sent twice — it reads as two payments.');
    }

    /** A code is written off after 24 h even when UzQR never gave a usable answer about it. */
    public function test_finding_an_invoice_is_not_written_off_while_uzqr_cannot_be_asked(): void
    {
        $invoice = $this->pending();
        $invoice->forceFill(['created_at' => now()->subHours(25)])->save();
        $this->status = [['error' => ['error_code' => 1001, 'message' => 'Unauthorized']], 401];

        $this->artisan('uzqr:check', ['--once' => true]);

        $this->assertSame('pending', $invoice->refresh()->status, 'Marked "expired" (and never asked again) without UzQR saying so; a payment made meanwhile is never noticed.');
    }

    /** The answer is believed whatever invoice it is about. */
    public function test_finding_a_status_answer_about_another_invoice_does_not_mark_this_one_paid(): void
    {
        $invoice = $this->pending();
        $this->status = [['invoice_id' => 'SOMEONE-ELSES', 'status' => 2, 'pay_id' => 'PAY1'], 200];

        app(UzqrDesk::class)->check($invoice);

        $this->assertSame('pending', $invoice->refresh()->status);
    }

    // ---- Guards that hold today ------------------------------------------------------------------------------

    public function test_spoofed_senders_do_not_get_a_code(): void
    {
        $this->employee();
        TelegramBusinessConnection::create(['connection_id' => 'bc1', 'user_id' => '9000', 'user_chat_id' => '9000', 'name' => 'Aziz', 'is_enabled' => true, 'can_reply' => true]);

        // The bot's own message sent on behalf of the account comes back with the owner as "from".
        $this->business('uzqr 10000', 9000, 'bc1', ['sender_business_bot' => ['id' => 123, 'is_bot' => true, 'first_name' => 'Bot']]);
        // The owner edits an old message into the command.
        $this->business('uzqr 10000', 9000, 'bc1', [], 'edited_business_message');
        // The customer names a connection that is not theirs, an unknown one, and a malformed one.
        $this->business('uzqr 10000', 7002, 'bc1');
        $this->business('uzqr 10000', 9000, 'nope');
        $this->hook(['business_message' => ['message_id' => 7, 'business_connection_id' => ['bc1'], 'text' => 'uzqr 10000', 'chat' => ['id' => 7002, 'type' => 'private'], 'from' => ['id' => 9000]]]);
        $this->hook(['business_message' => ['message_id' => 8, 'business_connection_id' => 'bc1', 'text' => 'uzqr 10000', 'chat' => ['id' => 7002, 'type' => 'private'], 'from' => ['id' => ['9000']]]]);
        // Groups: a bot wearing an employee's ID, a channel / anonymous admin, an array as the ID, a channel post.
        $this->group('uzqr 10000', ['id' => 7001, 'is_bot' => true]);
        $this->group('uzqr 10000', ['id' => 7001], ['sender_chat' => ['id' => -100777, 'type' => 'channel']]);
        $this->group('uzqr 10000', ['id' => [7001]]);
        $this->hook(['channel_post' => ['message_id' => 3, 'date' => now()->getTimestamp(), 'text' => 'uzqr 10000', 'chat' => ['id' => -100888, 'type' => 'channel']]]);
        $this->hook(['edited_message' => ['message_id' => 4, 'date' => now()->getTimestamp(), 'text' => 'uzqr 10000', 'chat' => ['id' => 7001, 'type' => 'private'], 'from' => ['id' => 7001, 'first_name' => 'Aziz']]]);
        // A wrong webhook secret.
        $this->postJson('/telegram/webhook', ['update_id' => 1, 'message' => ['message_id' => 1, 'text' => 'uzqr 10000', 'chat' => ['id' => 7001, 'type' => 'private'], 'from' => ['id' => 7001]]],
            ['X-Telegram-Bot-Api-Secret-Token' => 'wrong']);

        $this->assertSame([0, 0, 0], [UzqrInvoice::count(), $this->hits('uzqr.test'), $this->hits('/sendPhoto')]);
    }

    public function test_a_disconnected_premium_account_and_a_type_chosen_by_an_admin(): void
    {
        // The account switched the bot off (a former employee): no invoice.
        TelegramBusinessConnection::create(['connection_id' => 'bc1', 'user_id' => '9000', 'user_chat_id' => '9000', 'name' => 'Aziz', 'is_enabled' => false, 'can_reply' => true]);
        $this->business('uzqr 10000', 9000);
        // "client" chosen by an admin wins over the extra employee list.
        SalesAssistantSetting::current()->forceFill(['employee_ids' => '7002'])->save();
        TelegramUser::create(['telegram_id' => '7002', 'name' => 'Client', 'locale' => 'ru', 'contact_type' => 'client']);
        $this->group('uzqr 10000', ['id' => 7002]);

        $this->assertSame([0, 0], [UzqrInvoice::count(), $this->hits('uzqr.test')]);
        // The customer is told nothing.
        $this->assertSame([], array_values(array_filter($this->messages(), fn ($m) => (string) $m['chat_id'] === '7002')));
    }

    public function test_the_hourly_limit_and_the_amount_limits(): void
    {
        $this->employee();
        for ($i = 0; $i < UzqrDesk::PER_HOUR + 3; $i++) {
            $this->group('uzqr 10000', ['id' => 7001]);
        }
        $this->assertSame(UzqrDesk::PER_HOUR, UzqrInvoice::count());

        $this->employee(7009);
        foreach (['uzqr 999', 'uzqr 100000001', 'uzqr 999999 mln', 'uzqr 0.01'] as $text) {
            $this->group($text, ['id' => 7009]);
        }
        $this->assertSame(UzqrDesk::PER_HOUR, UzqrInvoice::count());
    }

    public function test_hostile_answers_from_uzqr(): void
    {
        $this->employee();
        // An invoice ID that is not an ID, a missing QR text, an oversized one: nothing is posted.
        foreach ([['invoice_id' => '<b>1</b>', 'qr_text' => 'x'], ['invoice_id' => "INV\r\nX: y", 'qr_text' => 'x'], ['invoice_id' => 'INV1', 'qr_text' => ['x']],
            ['invoice_id' => 'INV1', 'qr_text' => str_repeat('A', 2001)], ['invoice_id' => ['INV1'], 'qr_text' => 'x'], 'not json'] as $body) {
            $this->create = [$body, 200];
            $this->group('uzqr 10000', ['id' => 7001]);
        }
        $this->assertSame([0, 0], [UzqrInvoice::where('status', '!=', 'failed')->count(), $this->hits('/sendPhoto')]);

        // "Paid" needs status 2 AND a well-formed payment ID; nothing else in the answer marks it paid.
        $invoice = $this->pending();
        foreach ([['status' => 2], ['status' => 2, 'pay_id' => '<script>'], ['status' => 2, 'pay_id' => ['PAY1']], ['status' => '1', 'pay_id' => 'PAY1'], ['status' => [2], 'pay_id' => 'PAY1'],
            ['status' => 'paid', 'pay_id' => 'PAY1'], ['paid' => true, 'pay_id' => 'PAY1']] as $body) {
            $this->status = [$body, 200];
            app(UzqrDesk::class)->check($invoice->refresh());
            $this->assertSame('pending', $invoice->refresh()->status, json_encode($body));
        }
        $this->status = [['status' => 2, 'pay_id' => 'PAY1', 'error' => ['error_code' => 9, 'message' => 'x']], 200];
        app(UzqrDesk::class)->check($invoice->refresh());
        $this->assertSame('pending', $invoice->refresh()->status);

        // The payer's phone and an unmasked card number are not kept or posted.
        $this->status = [['invoice_id' => 'INV123', 'status' => 2, 'pay_id' => 'PAY1', 'payer_phone' => '+998901112233', 'phone' => '998901112233', 'card_no' => '8600123412341234', 'card_type' => '<i>'], 200];
        app(UzqrDesk::class)->check($invoice->refresh());
        $invoice->refresh();
        $this->assertSame(['paid', null, null], [$invoice->status, $invoice->card_no, $invoice->card_type]);
        $everything = json_encode($invoice->getAttributes()).json_encode($this->messages());
        $this->assertStringNotContainsString('901112233', $everything);
        $this->assertStringNotContainsString('8600123412341234', $everything);
    }

    public function test_error_text_is_escaped_in_the_sales_chat_and_the_key_is_never_sent_or_shown(): void
    {
        TelegramBusinessConnection::create(['connection_id' => 'bc1', 'user_id' => '9000', 'user_chat_id' => '9000', 'name' => 'Aziz', 'is_enabled' => true, 'can_reply' => true]);
        $this->create = [['error' => ['error_code' => 1, 'user_message' => '<a href="tg://user?id=1">x</a> secret-key']], 400];
        $this->employee(9000); // the account's owner is one of ours
        $this->business('uzqr 10000', 9000);

        $messages = $this->messages();
        $this->assertSame(['-100555'], array_values(array_unique(array_map(fn ($m) => (string) $m['chat_id'], $messages)))); // the customer hears nothing
        $this->assertStringContainsString('&lt;a href=', $messages[0]['text']);
        $this->assertStringNotContainsString('<a href', $messages[0]['text']);

        foreach (Http::recorded(fn (Request $r) => str_contains($r->url(), 'uzqr.test')) as [$request]) {
            $this->assertStringNotContainsString('secret-key', json_encode($request->headers()).$request->body().$request->url());
            $this->assertMatchesRegularExpression('/^301234567:[0-9a-f]{40}:\d{10}$/', $request->header('Auth')[0]);
        }

        // The admin page escapes the stored error.
        $this->actingAs(User::factory()->create(['is_admin' => true]))->get(route('admin.uzqr.index'))->assertOk()
            ->assertSee('&lt;a href=', false)->assertDontSee('<a href="tg://', false);
    }

    public function test_the_base_url_must_be_plain_https(): void
    {
        $this->employee();
        foreach (['http://uzqr.test', 'https://user:pass@uzqr.test', 'https://uzqr.test/?x=', 'https://uzqr.test/#', 'ftp://uzqr.test', 'file:///etc/passwd', "https://uzqr.test\r\nX: y",
            'https://uzqr.test@evil.test', 'https://[::1]', '//uzqr.test', ''] as $url) {
            config(['services.uzqr.base_url' => $url]);
            $this->group('uzqr 10000', ['id' => 7001]);
        }
        $this->assertSame([0, 0, 0], [UzqrInvoice::count(), $this->hits('uzqr.test'), $this->hits('evil.test')]);
    }

    public function test_the_admin_page_is_for_admins_and_the_receipt_link_is_https_only(): void
    {
        $pending = $this->pending();
        $paid = $this->pending(['invoice_id' => 'INV124', 'status' => 'paid', 'pay_id' => 'PAY1', 'paid_at' => now()]);
        $routes = [['get', 'admin.uzqr.index', []], ['post', 'admin.uzqr.test', []], ['post', 'admin.uzqr.check', [$pending]], ['post', 'admin.uzqr.cancel', [$pending]], ['put', 'admin.uzqr.receipt', [$paid]]];

        foreach ($routes as [$verb, $name, $args]) {
            $this->{$verb}(route($name, $args), ['receipt_url' => 'https://ofd.uz/x'])->assertRedirect(); // a guest
        }
        $user = User::factory()->create();
        foreach ($routes as [$verb, $name, $args]) {
            $response = $this->actingAs($user)->{$verb}(route($name, $args), ['receipt_url' => 'https://ofd.uz/x']);
            $this->assertContains($response->status(), [302, 403]);
        }
        $this->assertSame(['pending', null, 0], [$pending->refresh()->status, $paid->refresh()->receipt_url, $this->hits('uzqr.test')]);

        $admin = User::factory()->create(['is_admin' => true]);
        foreach (['javascript:alert(1)', 'http://ofd.uz/x', 'data:text/html,x', '//ofd.uz/x', 'ofd.uz/x', ['https://ofd.uz/x'], 'https://'.str_repeat('a', 500).'.uz'] as $url) {
            $this->actingAs($admin)->put(route('admin.uzqr.receipt', $paid), ['receipt_url' => $url])->assertSessionHasErrors('receipt_url');
        }
        $this->assertSame([null, 0], [$paid->refresh()->receipt_url, $this->hits('receipt/send')]);

        // A stored link comes back inside the attribute, escaped.
        $paid->forceFill(['receipt_url' => 'https://ofd.uz/x"><script>alert(1)</script>'])->save();
        $this->actingAs($admin)->get(route('admin.uzqr.index'))->assertOk()->assertDontSee('"><script>alert(1)', false);

        // Nothing but UzQR's answer makes an invoice paid: the admin routes take no status from the request.
        $this->actingAs($admin)->post(route('admin.uzqr.check', $pending), ['status' => 'paid', 'pay_id' => 'X', 'paid_at' => now()]);
        $this->assertSame('pending', $pending->refresh()->status);
        // A cancelled or paid invoice cannot be cancelled or re-opened.
        $this->actingAs($admin)->post(route('admin.uzqr.cancel', $paid))->assertSessionHasErrors('uzqr');
        $this->assertSame('paid', $paid->refresh()->status);
    }

    public function test_the_admin_routes_are_throttled_and_csrf_protected(): void
    {
        foreach (['admin.uzqr.test', 'admin.uzqr.check', 'admin.uzqr.cancel', 'admin.uzqr.receipt', 'admin.uzqr.index'] as $name) {
            $route = app('router')->getRoutes()->getByName($name);
            $middleware = $route->gatherMiddleware();
            $this->assertContains('web', $middleware, $name);
            $this->assertNotEmpty(array_intersect(['admin', AdminMiddleware::class], $middleware), $name);
            if ($name !== 'admin.uzqr.index') {
                $this->assertNotEmpty(array_filter($middleware, fn ($m) => is_string($m) && str_starts_with($m, 'throttle:')), $name);
                $this->assertNotContains('GET', $route->methods(), $name);
            }
        }
        // Not in the CSRF exception list.
        $this->assertStringNotContainsString('uzqr', (string) file_get_contents(base_path('bootstrap/app.php')));
    }
}
