<?php

namespace Tests\Feature;

use App\Models\TelegramBusinessConnection;
use App\Models\TelegramUser;
use App\Models\User;
use App\Models\UzqrInvoice;
use App\Services\Scheduling\ScheduledTasks;
use App\Services\Uzqr\UzqrDesk;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

/** "10000 sumga uzqr" from our staff → a UzQR invoice, its QR picture in the chat, a paid notice later. */
class UzqrTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'hook-secret';

    private int $mid = 10;

    private array $status = ['invoice_id' => 'INV123', 'status' => 1, 'pay_id' => null];

    private int $statusCode = 200;

    /** [body, HTTP status] of the create and cancel answers. */
    private array $create = [['invoice_id' => 'INV123', 'qr_text' => 'https://pay.uzqr.test/q/INV123'], 200];

    private array $cancel = ['', 200];

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.telegram.bot_token' => '123:abc', 'services.telegram.webhook_secret' => self::SECRET, 'services.telegram.chat_id' => '-100555',
            'services.uzqr.base_url' => 'https://uzqr.test', 'services.uzqr.inn' => '301234567', 'services.uzqr.key' => 'secret-key', 'services.uzqr.fiscal_module' => 'AB123456789012']);
        Http::fake([
            'uzqr.test/api/v1/pos/invoice/create' => fn () => Http::response(...$this->create),
            'uzqr.test/api/v1/pos/invoice/status*' => fn () => Http::response($this->status, $this->statusCode),
            'uzqr.test/api/v1/pos/invoice/cancel' => fn () => Http::response(...$this->cancel),
            'uzqr.test/api/v1/pos/receipt/send' => Http::response('', 200),
            'api.telegram.org/*/sendPhoto' => Http::response(['ok' => true, 'result' => ['message_id' => 900]]),
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 901]]),
        ]);
        Sleep::fake();
    }

    private function hook(array $update): void
    {
        static $id = 1000;
        $this->postJson('/telegram/webhook', ['update_id' => ++$id] + $update, ['X-Telegram-Bot-Api-Secret-Token' => self::SECRET])->assertOk();
    }

    private function group(string $text, int $from = 7001, array $extra = []): void
    {
        $this->hook(['message' => $extra + ['message_id' => ++$this->mid, 'date' => now()->getTimestamp(), 'text' => $text,
            'chat' => ['id' => -1009001, 'type' => 'supergroup', 'title' => 'BDB team'], 'from' => ['id' => $from, 'first_name' => 'Aziz']]]);
    }

    private function hits(string $part): int
    {
        return Http::recorded(fn (Request $r) => str_contains($r->url(), $part))->count();
    }

    private function employee(int $id = 7001): TelegramUser
    {
        return TelegramUser::create(['telegram_id' => (string) $id, 'name' => 'Aziz', 'locale' => 'ru', 'contact_type' => 'employee']);
    }

    public function test_the_command_is_the_whole_message(): void
    {
        foreach (['10000 sumga uzqr' => 10000.0, 'uzqr 10 000' => 10000.0, '1,5 mln uzqr' => 1500000.0, '25000.50 сум uzqr' => 25000.5, "UZQR 250000 so'mga" => 250000.0,
            '50 ming uzqr' => 50000.0, '10 000 so‘m uzqr.' => 10000.0] as $text => $amount) {
            $this->assertSame($amount, UzqrDesk::parse($text), $text);
        }
        foreach (['uzqr', '10000', 'send 10000 uzqr please', '0 uzqr', 'uzqr -500', '10000 sumga uzqr va yana', str_repeat('1', 13).' uzqr', ['10000 uzqr'], null, "10000 uzqr\n20000 uzqr"] as $text) {
            $this->assertNull(UzqrDesk::parse($text));
        }
    }

    public function test_an_employee_gets_a_code_in_the_group_and_the_paid_notice(): void
    {
        $this->employee();
        $this->group('10000 sumga uzqr');

        $invoice = UzqrInvoice::sole();
        $this->assertSame(['10000.00', 'pending', 'INV123', 'group', '-1009001', '7001', 11, 900], [$invoice->amount, $invoice->status, $invoice->invoice_id,
            $invoice->source, $invoice->chat_id, $invoice->requested_by, $invoice->request_message_id, $invoice->qr_message_id]);
        $create = Http::recorded(fn (Request $r) => str_contains($r->url(), 'invoice/create'))->sole()[0];
        $this->assertSame(['external_id' => $invoice->external_id, 'amount' => '10000.00', 'fiscal_module' => 'AB123456789012'], $create->data());
        [$inn, $digest, $time] = explode(':', $create->header('Auth')[0]);
        $this->assertSame(['301234567', sha1($time.'secret-key')], [$inn, $digest]);
        $this->assertStringNotContainsString('secret-key', $create->header('Auth')[0]);
        $this->assertMatchesRegularExpression('/^[A-Z0-9]{20}$/', $invoice->external_id);
        $photo = Http::recorded(fn (Request $r) => str_contains($r->url(), '/sendPhoto'))->sole()[0];
        $this->assertStringContainsString("10 000 so'm", $photo->body());
        $this->assertStringContainsString("\x89PNG", $photo->body());

        // Not paid yet: nothing is said.
        $this->artisan('uzqr:check', ['--once' => true])->assertSuccessful();
        $this->assertSame(['pending', 0], [$invoice->refresh()->status, $this->hits('/sendMessage')]);

        $this->status = ['invoice_id' => 'INV123', 'status' => 2, 'pay_id' => 'PAY12345678901234567', 'payer_phone' => '+998901234567', 'card_type' => '2', 'card_no' => '8600********1234'];
        $this->artisan('uzqr:check', ['--once' => true])->assertSuccessful();
        $invoice->refresh();
        $this->assertSame(['paid', 'PAY12345678901234567', '2', '8600********1234'], [$invoice->status, $invoice->pay_id, $invoice->card_type, $invoice->card_no]);
        $notices = Http::recorded(fn (Request $r) => str_contains($r->url(), '/sendMessage'))->values()->map(fn ($pair) => $pair[0]->data());
        $this->assertSame(['-1009001', '-100555'], $notices->pluck('chat_id')->map(fn ($id) => (string) $id)->all());
        $this->assertStringContainsString("10 000 so'm", $notices[0]['text']);
        $this->assertStringNotContainsString('998901234567', json_encode($notices->all()).json_encode($invoice->getAttributes()));

        // Told once only.
        $this->artisan('uzqr:check', ['--once' => true]);
        $this->assertSame(2, $this->hits('/sendMessage'));
    }

    public function test_only_our_staff_may_ask(): void
    {
        TelegramUser::create(['telegram_id' => '7002', 'name' => 'Client', 'locale' => 'ru', 'contact_type' => 'client']);
        $this->group('10000 sumga uzqr', 7002); // a client
        $this->group('10000 sumga uzqr', 7003); // unknown
        $this->employee();
        $this->group('10000 sumga uzqr', 7001, ['sender_chat' => ['id' => -1009001, 'type' => 'supergroup']]); // anonymous admin
        $this->hook(['edited_message' => ['message_id' => 12, 'date' => now()->getTimestamp(), 'text' => '10000 sumga uzqr',
            'chat' => ['id' => -1009001, 'type' => 'supergroup'], 'from' => ['id' => 7001, 'first_name' => 'Aziz']]]);
        $this->group('narxi 10000 uzqr orqali to\'lasa bo\'ladimi', 7001); // a sentence, not the command

        // A customer in the bot chat, and the customer's side of a Premium chat.
        $this->hook(['message' => ['message_id' => 5, 'date' => now()->getTimestamp(), 'text' => '10000 sumga uzqr', 'chat' => ['id' => 7002, 'type' => 'private'], 'from' => ['id' => 7002, 'first_name' => 'Client']]]);
        TelegramBusinessConnection::create(['connection_id' => 'bc1', 'user_id' => '9000', 'user_chat_id' => '9000', 'name' => 'Aziz', 'is_enabled' => true, 'can_reply' => true]);
        TelegramUser::firstOrCreate(['telegram_id' => '9000'], ['name' => 'Aziz', 'locale' => 'ru', 'contact_type' => 'employee']);
        $this->hook(['business_message' => ['message_id' => 6, 'date' => now()->getTimestamp(), 'business_connection_id' => 'bc1', 'text' => '10000 sumga uzqr',
            'chat' => ['id' => 7002, 'type' => 'private'], 'from' => ['id' => 7002, 'first_name' => 'Client']]]);

        $this->assertSame([0, 0, 0], [UzqrInvoice::count(), $this->hits('uzqr.test'), $this->hits('/sendPhoto')]);
    }

    public function test_the_premium_account_owner_and_an_employee_in_the_bot_chat(): void
    {
        TelegramBusinessConnection::create(['connection_id' => 'bc1', 'user_id' => '9000', 'user_chat_id' => '9000', 'name' => 'Aziz', 'is_enabled' => true, 'can_reply' => true]);
        TelegramUser::firstOrCreate(['telegram_id' => '9000'], ['name' => 'Aziz', 'locale' => 'ru', 'contact_type' => 'employee']);
        $this->hook(['business_message' => ['message_id' => 6, 'date' => now()->getTimestamp(), 'business_connection_id' => 'bc1', 'text' => 'uzqr 250 000',
            'chat' => ['id' => 7002, 'type' => 'private'], 'from' => ['id' => 9000, 'first_name' => 'Aziz']]]);
        $invoice = UzqrInvoice::sole();
        $this->assertSame(['premium', '7002', 'bc1', '250000.00'], [$invoice->source, $invoice->chat_id, $invoice->connection_id, $invoice->amount]);
        $this->assertStringContainsString('bc1', Http::recorded(fn (Request $r) => str_contains($r->url(), '/sendPhoto'))->sole()[0]->body());

        $this->employee(7005);
        $this->hook(['message' => ['message_id' => 8, 'date' => now()->getTimestamp(), 'text' => '50 ming uzqr', 'chat' => ['id' => 7005, 'type' => 'private'], 'from' => ['id' => 7005, 'first_name' => 'Aziz']]]);
        $this->assertSame(['bot', '7005', '50000.00'], UzqrInvoice::latest('id')->first()->only(['source', 'chat_id', 'amount']) ? array_values(UzqrInvoice::latest('id')->first()->only(['source', 'chat_id', 'amount'])) : []);
    }

    public function test_problems_are_told_to_staff_and_never_to_a_customer(): void
    {
        $this->employee();
        // Out of range.
        $this->group('500 uzqr');
        $this->assertSame([0, 2], [UzqrInvoice::count(), $this->hits('/sendMessage')]); // one plain line in the group, the details to the sales chat

        // Not set up: nothing is called.
        config(['services.uzqr.key' => null]);
        $this->group('10000 uzqr');
        $this->assertSame([0, 0, 4], [UzqrInvoice::count(), $this->hits('uzqr.test'), $this->hits('/sendMessage')]);

        // In a customer's Premium chat the reason goes to the sales chat, not to the customer.
        TelegramBusinessConnection::create(['connection_id' => 'bc1', 'user_id' => '9000', 'user_chat_id' => '9000', 'name' => 'Aziz', 'is_enabled' => true, 'can_reply' => true]);
        TelegramUser::firstOrCreate(['telegram_id' => '9000'], ['name' => 'Aziz', 'locale' => 'ru', 'contact_type' => 'employee']);
        $this->hook(['business_message' => ['message_id' => 6, 'date' => now()->getTimestamp(), 'business_connection_id' => 'bc1', 'text' => 'uzqr 10000',
            'chat' => ['id' => 7002, 'type' => 'private'], 'from' => ['id' => 9000, 'first_name' => 'Aziz']]]);
        $last = Http::recorded(fn (Request $r) => str_contains($r->url(), '/sendMessage'))->last()[0]->data();
        $this->assertSame('-100555', (string) $last['chat_id']);
        $this->assertStringNotContainsString('secret-key', json_encode($last));
    }

    public function test_errors_go_to_the_admin_chat(): void
    {
        config(['services.telegram.alert_chat_id' => '-100777']);
        $to = fn () => Http::recorded(fn (Request $r) => str_contains($r->url(), '/sendMessage'))->map(fn ($pair) => (string) $pair[0]->data()['chat_id'])->values()->all();
        $bot = fn (string $text) => $this->hook(['message' => ['message_id' => ++$this->mid, 'date' => now()->getTimestamp(), 'text' => $text,
            'chat' => ['id' => 7005, 'type' => 'private'], 'from' => ['id' => 7005, 'first_name' => 'Aziz']]]);
        $this->employee(7005);

        // The person's own slip stays with them.
        $bot('500 uzqr');
        $this->assertSame(['7005'], $to());

        // A fault (UzQR refused) is told to them and to the admins — the alerts chat, not the sales chat.
        $this->create = [['error' => ['error_code' => 1001, 'message' => 'Auth failed for secret-key', 'user_message' => '']], 401];
        $bot('10000 uzqr');
        $this->assertSame(['7005', '7005', '-100777'], $to());
        $alert = Http::recorded(fn (Request $r) => str_contains($r->url(), '/sendMessage'))->last()[0]->data();
        $this->assertStringContainsString('UzQR did not create the code', $alert['text']);
        $this->assertStringNotContainsString('secret-key', $alert['text']);

        // From a group the details go to the admins as well.
        $this->employee();
        $this->group('10000 uzqr');
        $this->assertSame(['-1009001', '-100777'], array_slice($to(), -2));

        // A waiting code UzQR no longer knows ends with an error: told once.
        $invoice = UzqrInvoice::create(['external_id' => 'EXT1', 'invoice_id' => 'INV9', 'amount' => 10000, 'status' => 'pending', 'source' => 'bot', 'chat_id' => '7005']);
        [$this->status, $this->statusCode] = [['error' => ['error_code' => 3001, 'message' => 'Invoice was not found']], 404];
        $before = count($to());
        app(UzqrDesk::class)->check($invoice);
        app(UzqrDesk::class)->check($invoice->refresh());
        $this->assertSame(['rejected', $before + 1, '-100777'], [$invoice->refresh()->status, count($to()), last($to())]);
    }

    public function test_the_settings_page_lists_the_latest_codes(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $this->actingAs($admin)->get(route('admin.uzqr-settings.edit'))->assertOk()->assertSee('Latest payment codes')->assertSee('No UzQR payment codes yet');

        UzqrInvoice::create(['external_id' => 'EXT1', 'amount' => 10000, 'status' => 'paid', 'source' => 'bot', 'chat_id' => '7005', 'requested_by_name' => 'Aziz <b>', 'paid_at' => now()]);
        UzqrInvoice::create(['external_id' => 'EXT2', 'amount' => 250000, 'status' => 'failed', 'source' => 'group', 'chat_id' => '-1', 'error' => 'UzQR returned no QR code.']);
        $this->actingAs($admin)->get(route('admin.uzqr-settings.edit'))->assertOk()
            ->assertSeeInOrder(['250 000', 'Not created', 'UzQR returned no QR code.', '10 000', 'Paid', 'Aziz &lt;b&gt;', 'Not sent yet'], false)
            ->assertSee('All 2');
    }

    public function test_a_refused_invoice_is_kept_as_failed(): void
    {
        $this->create = [['error' => ['error_code' => 2004, 'message' => 'Fiscal module is missing or invalid', 'user_message' => "Некорректный\nномер <b>модуля</b>."]], 400];
        $this->employee();
        $this->group('10000 uzqr');

        $invoice = UzqrInvoice::sole();
        $this->assertSame(['failed', 'Некорректный номер <b>модуля</b>.', null], [$invoice->status, $invoice->error, $invoice->invoice_id]);
        $this->assertSame([0, 2], [$this->hits('/sendPhoto'), $this->hits('/sendMessage')]);
    }

    public function test_the_admin_page_lists_cancels_and_sends_the_receipt(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $pending = UzqrInvoice::create(['external_id' => 'A1', 'invoice_id' => 'INV123', 'amount' => 10000, 'status' => 'pending', 'source' => 'group', 'chat_id' => '-1009001', 'qr_message_id' => 900, 'requested_by_name' => '<b>Aziz</b>']);
        $paid = UzqrInvoice::create(['external_id' => 'A2', 'invoice_id' => 'INV124', 'amount' => 25000.5, 'status' => 'paid', 'pay_id' => 'PAY1', 'source' => 'bot', 'chat_id' => '7005', 'paid_at' => now()]);

        $this->actingAs($admin)->get(route('admin.uzqr.index'))->assertOk()->assertSee('UzQR payments')->assertSee("10 000 so'm", false)->assertSee('25 000.50')
            ->assertSee('&lt;b&gt;Aziz&lt;/b&gt;', false)->assertSee('Test the connection')->assertDontSee('secret-key');
        $this->actingAs($admin)->get(route('admin.uzqr.index', ['status' => 'paid']))->assertOk()->assertDontSee('INV123')->assertSee('INV124');
        $this->actingAs($admin)->get(route('admin.uzqr.index', ['status' => ['x']]))->assertOk();

        $this->actingAs($admin)->put(route('admin.uzqr.receipt', $paid), ['receipt_url' => 'http://ofd.uz/check?x=1'])->assertSessionHasErrors('receipt_url');
        $this->actingAs($admin)->put(route('admin.uzqr.receipt', $pending), ['receipt_url' => 'https://ofd.uz/check?x=1'])->assertSessionHasErrors('uzqr');
        $this->actingAs($admin)->put(route('admin.uzqr.receipt', $paid), ['receipt_url' => 'https://ofd.uz/check?x=1'])->assertSessionHas('success');
        $this->assertSame('https://ofd.uz/check?x=1', $paid->refresh()->receipt_url);
        $this->assertNotNull($paid->receipt_sent_at);

        $this->actingAs($admin)->post(route('admin.uzqr.cancel', $pending))->assertSessionHas('success');
        $this->assertSame(['cancelled', 1], [$pending->refresh()->status, $this->hits('/deleteMessage')]);
        $this->actingAs($admin)->post(route('admin.uzqr.cancel', $pending))->assertSessionHasErrors('uzqr');

        // Without the settings the page says what is missing.
        config(['services.uzqr.base_url' => 'http://uzqr.test']);
        $this->actingAs($admin)->get(route('admin.uzqr.index'))->assertSee('the UzQR API address')->assertDontSee('Test the connection');
        $this->actingAs($admin)->post(route('admin.uzqr.test'))->assertSessionHasErrors('uzqr');

        foreach ([['get', 'admin.uzqr.index', []], ['post', 'admin.uzqr.cancel', [$paid]], ['put', 'admin.uzqr.receipt', [$paid]], ['post', 'admin.uzqr.test', []]] as [$verb, $name, $args]) {
            $this->actingAs(User::factory()->create())->{$verb}(route($name, $args))->assertRedirect();
        }
    }

    public function test_cancel_of_a_paid_invoice_marks_it_paid_and_old_ones_expire(): void
    {
        $this->cancel = [['error' => ['error_code' => 3002, 'message' => 'Invoice is already paid', 'user_message' => 'Оплата уже прошла.']], 409];
        $this->status = ['invoice_id' => 'INV123', 'status' => 2, 'pay_id' => 'PAY12345678901234567'];
        $invoice = UzqrInvoice::create(['external_id' => 'A1', 'invoice_id' => 'INV123', 'amount' => 10000, 'status' => 'pending', 'source' => 'group', 'chat_id' => '-1009001']);
        $this->assertStringContainsString('already paid', app(UzqrDesk::class)->cancel($invoice));
        $this->assertSame('paid', $invoice->refresh()->status);

        $this->status = ['invoice_id' => 'INV9', 'status' => 1, 'pay_id' => null];
        $old = UzqrInvoice::create(['external_id' => 'A2', 'invoice_id' => 'INV9', 'amount' => 10000, 'status' => 'pending', 'source' => 'group', 'chat_id' => '-1009001']);
        $old->forceFill(['created_at' => now()->subHours(25)])->save();
        $this->artisan('uzqr:check', ['--once' => true]);
        $this->assertSame('expired', $old->refresh()->status);

        $this->assertSame('uzqr:check', ScheduledTasks::all()['uzqr']['command']);
    }
}
