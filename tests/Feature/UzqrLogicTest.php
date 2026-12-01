<?php

namespace Tests\Feature;

use App\Models\ChatConversation;
use App\Models\ExpertQuestion;
use App\Models\InvoiceParserSetting;
use App\Models\SalesAssistantSetting;
use App\Models\TelegramBusinessConnection;
use App\Models\TelegramChat;
use App\Models\TelegramUser;
use App\Models\UzqrInvoice;
use App\Services\SalesAssistant\SalesAssistant;
use App\Services\SalesAssistant\SalesAssistantAi;
use App\Services\Scheduling\ScheduledTasks;
use App\Services\Uzqr\UzqrDesk;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

/**
 * Logic review: where the UzQR command ("10000 sumga uzqr") meets the sales assistant, the expert desk, the
 * scheduler and the webhook. Tests named `conflict_…` describe the expected behaviour and FAIL while the conflict
 * is open; `as_built_…` tests only pin down what the code does today (a product decision is needed).
 */
class UzqrLogicTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'hook-secret';

    /** @var list<string> the data given to Claude, one per turn */
    public array $turns = [];

    /** @var list<array> what Claude answers next (the last one repeats) */
    public array $answers = [[]];

    private array $status = ['invoice_id' => 'INV123', 'status' => 1, 'pay_id' => null];

    private int $update = 5000;

    protected function setUp(): void
    {
        parent::setUp();
        // A Monday, 10:00 Tashkent: working time.
        $this->travelTo(Carbon::parse('2026-11-23 10:00', 'Asia/Tashkent'));
        config(['services.telegram.bot_token' => '123:abc', 'services.telegram.webhook_secret' => self::SECRET, 'services.telegram.chat_id' => '-100555',
            'services.telegram.replies' => false, 'services.anthropic.key' => 'sk-ant-test',
            'services.uzqr.base_url' => 'https://uzqr.test', 'services.uzqr.inn' => '301234567', 'services.uzqr.key' => 'secret-key', 'services.uzqr.fiscal_module' => 'AB123456789012']);
        InvoiceParserSetting::current()->update(['source_chat_id' => '-1003333333333']);
        SalesAssistantSetting::current()->update(['bot_mode' => 'on', 'business_mode' => 'on', 'wait_minutes' => 10]);
        Http::fake([
            'uzqr.test/api/v1/pos/invoice/create' => fn () => Http::response(['invoice_id' => 'INV123', 'qr_text' => 'https://pay.uzqr.test/q/INV123']),
            'uzqr.test/api/v1/pos/invoice/status*' => fn () => Http::response($this->status),
            'api.telegram.org/*/sendPhoto' => Http::response(['ok' => true, 'result' => ['message_id' => 900]]),
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 901]]),
        ]);
        Sleep::fake();

        $test = $this;
        $this->app->instance(SalesAssistantAi::class, new class($test) extends SalesAssistantAi
        {
            public function __construct(private UzqrLogicTest $test) {}

            public function turn(string $apiKey, string $model, string $system, string $data, array $images, array $schema): array
            {
                $this->test->turns[] = $data;
                $answer = count($this->test->answers) > 1 ? array_shift($this->test->answers) : $this->test->answers[0];

                return ['text' => json_encode($answer + ['reply' => 'OK', 'language' => 'ru', 'ask_phone_button' => false, 'stage' => 'questions',
                    'customer' => ['first_name' => '', 'last_name' => '', 'phone' => '', 'city' => '', 'company' => ''], 'business_type' => '', 'software' => '',
                    'items' => [], 'summary' => '', 'confirmed' => false, 'unknown_question' => '', 'unknown_topic' => '', 'unknown_kind' => '',
                    'expert_draft' => '', 'expert_department' => '', 'cancelled' => false, 'follow_up_agreed' => false, 'hand_to' => '', 'context_unknown' => false]),
                    'model' => $model, 'input_tokens' => 10, 'output_tokens' => 10];
            }
        });
    }

    private function hook(array $update, ?int $updateId = null): void
    {
        $this->postJson('/telegram/webhook', ['update_id' => $updateId ?? ++$this->update] + $update, ['X-Telegram-Bot-Api-Secret-Token' => self::SECRET])->assertOk();
    }

    /** A message in the Premium account's chat with customer 7002 (the account's owner is 9000). */
    private function business(int $messageId, int $from, array $content): void
    {
        $this->hook(['business_message' => $content + ['message_id' => $messageId, 'date' => now()->getTimestamp(), 'business_connection_id' => 'bc1',
            'chat' => ['id' => 7002, 'type' => 'private'], 'from' => ['id' => $from, 'first_name' => $from === 9000 ? 'Aziz' : 'Client']]]);
    }

    private function privately(int $from, string $text, int $messageId = 8): void
    {
        $this->hook(['message' => ['message_id' => $messageId, 'date' => now()->getTimestamp(), 'text' => $text, 'chat' => ['id' => $from, 'type' => 'private'], 'from' => ['id' => $from, 'first_name' => 'E']]]);
    }

    private function group(int $chat, string $text, int $from = 7001): void
    {
        $this->hook(['message' => ['message_id' => 11, 'date' => now()->getTimestamp(), 'text' => $text,
            'chat' => ['id' => $chat, 'type' => 'supergroup', 'title' => 'Team'], 'from' => ['id' => $from, 'first_name' => 'Aziz']]]);
    }

    private function sent(string $method, ?string $chat = null): int
    {
        return Http::recorded(fn (Request $r) => str_contains($r->url(), '/'.$method) && ($chat === null || (string) ($r->data()['chat_id'] ?? '') === $chat))->count();
    }

    private function premium(): void
    {
        TelegramBusinessConnection::create(['connection_id' => 'bc1', 'user_id' => '9000', 'user_chat_id' => '9000', 'name' => 'Aziz', 'is_enabled' => true, 'can_reply' => true]);
        TelegramUser::firstOrCreate(['telegram_id' => '9000'], ['name' => 'Aziz', 'locale' => 'ru', 'contact_type' => 'employee']);
    }

    /** Telegram's echo of the QR picture the bot sent on behalf of the account. */
    private function qrEcho(): void
    {
        $this->business(900, 9000, ['sender_business_bot' => ['id' => 123, 'is_bot' => true, 'first_name' => 'BDB bot'],
            'photo' => [['file_id' => 'qr1', 'file_unique_id' => 'u1', 'width' => 400, 'height' => 400]], 'caption' => "UzQR · 250 000 so'm"]);
    }

    // ---------------------------------------------------------------------------------------------------------
    // 1. Premium chat: the echo of the QR picture / paid notice (role `bot`) versus SalesAssistant::decision()
    // ---------------------------------------------------------------------------------------------------------

    /** Control: a manager (the owner) wrote last — the assistant gives him `wait_minutes`. Passes. */
    public function test_control_after_an_owner_message_the_assistant_waits(): void
    {
        $this->premium();
        $this->business(1, 7002, ['text' => 'Salom, qanday to\'layman?']);
        $this->travel(1)->minutes();
        $this->business(2, 9000, ['text' => 'Hozir kod yuboraman']);
        $this->travel(1)->minutes();
        $this->business(3, 7002, ['text' => 'Rahmat, kutaman']);

        $this->assertSame([], $this->turns, 'the manager is talking: no AI turn inside wait_minutes');
        $this->assertSame('wait', SalesAssistant::decision(ChatConversation::sole(), SalesAssistantSetting::current()));
    }

    /**
     * CONFLICT (fails): the same talk, but the owner's message is the UzQR command. The QR picture comes back from
     * Telegram as a business_message with `sender_business_bot`, is stored with role `bot`, and decision() reads a
     * `bot` message before the customer's as "the assistant is already talking" → it answers at once.
     */
    public function test_conflict_after_the_owners_uzqr_command_the_assistant_still_waits_for_the_manager(): void
    {
        $this->premium();
        $this->business(1, 7002, ['text' => 'Salom, qanday to\'layman?']);
        $this->travel(1)->minutes();
        $this->business(2, 9000, ['text' => 'uzqr 250 000']);
        $this->assertSame('premium', UzqrInvoice::sole()->source);
        $this->qrEcho();
        $this->assertSame(['user', 'owner', 'owner'], array_column(ChatConversation::sole()->messages, 'role'), 'the echo is stored as the manager\'s message');
        $this->assertFalse(ChatConversation::sole()->awaiting_reply, 'the owner answered: not waiting');

        $this->travel(1)->minutes();
        $this->business(3, 7002, ['text' => 'Rahmat, hozir to\'layman']);

        $this->assertSame([], $this->turns, 'a manager wrote 1 minute ago: the AI must give him wait_minutes, as after any owner message');
        $this->assertSame(0, $this->sent('sendMessage', '7002'), 'nothing is sent to the customer by the AI');
    }

    /** CONFLICT (fails): the same with the "paid" notice, which is sent as the account and echoed with role `bot`. */
    public function test_conflict_the_paid_notice_echo_does_not_make_the_assistant_answer_at_once(): void
    {
        $this->premium();
        $c = (new ChatConversation)->forceFill(['channel' => 'telegram', 'external_id' => '7002', 'messages' => [
            ['role' => 'user', 'content' => 'Qanday to\'layman?', 'message_id' => 1, 'at' => now()->subMinutes(5)->toIso8601String(), 'via' => 'assistant', 'connection' => 'bc1'],
            ['role' => 'owner', 'content' => 'uzqr 250 000', 'message_id' => 2, 'at' => now()->subMinutes(4)->toIso8601String(), 'via' => 'assistant', 'connection' => 'bc1'],
            // What TelegramRecorder stores for the echoes of UzqrDesk's sendPhoto and its "paid" sendMessage.
            ['role' => 'owner', 'type' => 'photo', 'file_id' => 'qr1', 'message_id' => 900, 'at' => now()->subMinutes(4)->toIso8601String(), 'via' => 'assistant', 'connection' => 'bc1'],
            ['role' => 'owner', 'content' => "✅ To'landi / Оплачено: 250 000 so'm (UzQR)", 'message_id' => 901, 'at' => now()->subMinutes(2)->toIso8601String(), 'via' => 'assistant', 'connection' => 'bc1'],
            ['role' => 'user', 'content' => 'To\'ladim, qachon yetkazasiz?', 'message_id' => 3, 'at' => now()->subMinute()->toIso8601String(), 'via' => 'assistant', 'connection' => 'bc1'],
        ], 'message_count' => 5]);

        $this->assertSame('wait', SalesAssistant::decision($c, SalesAssistantSetting::current()),
            'the manager made the payment code 4 minutes ago and is the one talking: the question about delivery is his for wait_minutes');
    }

    // ---------------------------------------------------------------------------------------------------------
    // 2. Bot chat: ExpertDesk takes an expert's text before the UzQR hook
    // ---------------------------------------------------------------------------------------------------------

    /** CONFLICT (fails): an expert who holds a customer's question types the command — it becomes the answer. */
    public function test_conflict_an_expert_holding_a_question_can_still_ask_for_a_code(): void
    {
        $expert = TelegramUser::create(['telegram_id' => '501', 'name' => 'Expert', 'contact_type' => 'employee', 'is_employee' => true,
            'employee_role' => 'Service', 'answers_questions' => true, 'locale' => 'ru', 'bot_chat_at' => now()]);
        $this->answers = [['reply' => 'Уточню у специалиста.', 'unknown_question' => 'Does ZD421 print on 25 mm core?', 'unknown_topic' => 'zd421 core',
            'unknown_kind' => 'device', 'expert_department' => 'Service'], []];
        $this->privately(7001, 'ZD421 25 mm vtulka bilan ishlaydimi?');
        $q = ExpertQuestion::sole();
        $this->assertSame(['asked', $expert->id], [$q->status, $q->expert_id]);

        $this->privately(501, '10000 sumga uzqr');

        $q->refresh();
        $this->assertNotSame('10000 sumga uzqr', $q->answer, 'the command was saved as the expert\'s answer to the customer\'s question');
        $this->assertSame('asked', $q->status, 'the question still waits for a real answer');
        $this->assertSame(1, UzqrInvoice::count(), 'the employee gets the payment code');
    }

    // ---------------------------------------------------------------------------------------------------------
    // 3. uzqr:check next to itself ("Run now", the admin "Check" button, a run past the 5-minute mutex)
    // ---------------------------------------------------------------------------------------------------------

    /** CONFLICT (fails): two checkers that read the invoice before either saw the payment both announce it. */
    public function test_conflict_two_checks_at_once_announce_the_payment_once(): void
    {
        UzqrInvoice::create(['external_id' => 'A1', 'invoice_id' => 'INV123', 'amount' => 10000, 'status' => 'pending', 'source' => 'group', 'chat_id' => '-1009001', 'qr_message_id' => 900]);
        // Both processes have loaded the row (uzqr:check loads up to 20 per round, then asks UzQR one by one).
        $scheduled = UzqrInvoice::sole();
        $manual = UzqrInvoice::sole();
        $this->status = ['invoice_id' => 'INV123', 'status' => 2, 'pay_id' => 'PAY12345678901234567'];

        app(UzqrDesk::class)->check($scheduled);
        app(UzqrDesk::class)->check($manual);

        $this->assertSame(1, $this->sent('sendMessage', '-1009001'), 'the chat is told once');
        $this->assertSame(1, $this->sent('sendMessage', '-100555'), 'the sales chat is told once');
    }

    /** CONFLICT (fails): "Run now" runs the command after the response in the web worker — with a new code it holds the worker ~50 s. */
    public function test_conflict_run_now_does_not_keep_a_web_worker_for_the_whole_minute(): void
    {
        Sleep::fake(syncWithCarbon: true);
        $this->withoutDefer();
        UzqrInvoice::create(['external_id' => 'A1', 'invoice_id' => 'INV123', 'amount' => 10000, 'status' => 'pending', 'source' => 'group', 'chat_id' => '-1009001']);

        $this->assertNull(ScheduledTasks::runNow('uzqr', null));

        Sleep::assertNeverSlept();
    }

    // ---------------------------------------------------------------------------------------------------------
    // 4. Webhook: the only guard against a second invoice for one message is the update_id cache entry
    // ---------------------------------------------------------------------------------------------------------

    /** CONFLICT (fails, minor): the same message delivered again after the cache was cleared (deploy) makes a second invoice. */
    public function test_conflict_one_message_makes_one_invoice_even_when_the_update_is_delivered_again(): void
    {
        TelegramUser::create(['telegram_id' => '7001', 'name' => 'Aziz', 'locale' => 'ru', 'contact_type' => 'employee']);
        $update = ['message' => ['message_id' => 11, 'date' => now()->getTimestamp(), 'text' => '10000 sumga uzqr',
            'chat' => ['id' => -1009001, 'type' => 'supergroup', 'title' => 'Team'], 'from' => ['id' => 7001, 'first_name' => 'Aziz']]];

        $this->hook($update, 777);
        $this->hook($update, 777); // deduped by update_id
        $this->assertSame(1, UzqrInvoice::count());

        Cache::flush(); // `cache:clear` / `optimize:clear` in a deploy while Telegram is retrying
        $this->hook($update, 777);
        $this->assertSame(1, UzqrInvoice::count(), 'chat_id + request_message_id already has an invoice');
    }

    // ---------------------------------------------------------------------------------------------------------
    // 5. As built: decisions for the owner (these pass)
    // ---------------------------------------------------------------------------------------------------------

    /** The invoice source group is taken by the invoice parser first: the command does nothing there, and nobody is told. */
    public function test_as_built_the_command_is_silently_ignored_in_the_invoice_source_group(): void
    {
        InvoiceParserSetting::current()->update(['enabled' => true, 'source_chat_id' => '-1003333333333', 'target_chat_id' => '-1004444444444']);
        TelegramUser::create(['telegram_id' => '7001', 'name' => 'Aziz', 'locale' => 'ru', 'contact_type' => 'employee']);

        $this->group(-1003333333333, '10000 sumga uzqr');

        $this->assertSame([0, 0, 0], [UzqrInvoice::count(), $this->sent('sendPhoto'), $this->sent('sendMessage')]);
    }

    /** A group with recording switched off, and the sales chat: the command works, the request itself is not recorded. */
    public function test_as_built_the_command_works_in_a_muted_group_and_the_sales_chat_tells_twice(): void
    {
        TelegramUser::create(['telegram_id' => '7001', 'name' => 'Aziz', 'locale' => 'ru', 'contact_type' => 'employee']);
        TelegramChat::create(['chat_id' => '-1009001', 'type' => 'supergroup', 'title' => 'Team', 'is_recorded' => false]);
        $this->group(-1009001, '10000 sumga uzqr');
        $this->assertSame([1, 0], [UzqrInvoice::count(), ChatConversation::count()]);

        // Asked in the sales chat itself: on payment that chat gets both the chat notice and the sales-chat notice.
        $this->group(-100555, '20000 uzqr');
        $this->status = ['invoice_id' => 'INV123', 'status' => 2, 'pay_id' => 'PAY12345678901234567'];
        app(UzqrDesk::class)->check(UzqrInvoice::where('chat_id', '-100555')->sole());
        $this->assertSame(2, $this->sent('sendMessage', '-100555'));
    }

    /** An employee's command in the bot chat is not recorded (early return) but `bot_chat_at` is set, also in record-only mode. */
    public function test_as_built_the_bot_chat_command_leaves_no_conversation_but_marks_the_chat_reachable(): void
    {
        $employee = TelegramUser::create(['telegram_id' => '7005', 'name' => 'Aziz', 'locale' => 'ru', 'contact_type' => 'employee', 'ask_registration' => true]);

        $this->privately(7005, '50 ming uzqr');

        $this->assertSame(['bot', '50000.00'], [UzqrInvoice::sole()->source, UzqrInvoice::sole()->amount]);
        $this->assertSame(0, ChatConversation::count());
        $this->assertNotNull($employee->refresh()->bot_chat_at);
        $this->assertTrue($employee->ask_registration, 'the registration request is left for the next ordinary message');
        $this->assertSame(1, $this->sent('sendPhoto'));
        $this->assertSame(0, $this->sent('sendMessage'), 'no registration question next to the code');
    }
}
