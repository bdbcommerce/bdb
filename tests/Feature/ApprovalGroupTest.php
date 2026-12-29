<?php

namespace Tests\Feature;

use App\Models\AiShadowDraft;
use App\Models\ChatConversation;
use App\Models\InvoiceParserSetting;
use App\Models\SalesAssistantSetting;
use App\Models\TelegramChat;
use App\Models\TelegramUser;
use App\Models\User;
use App\Services\SalesAssistant\SalesAssistantAi;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** TELEGRAM_GROUP_ID: the cards go to a group, where any member may decide. Claude and Telegram are faked. */
class ApprovalGroupTest extends TestCase
{
    use RefreshDatabase;

    private const GROUP = '-5126218288';

    private const EMPLOYEE = 6001;

    /** @var list<string> */
    public array $calls = [];

    /** @var list<array> */
    private array $sent = [];

    private int $id = 100;

    private ?string $groupError = null;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.telegram.bot_token' => '123:abc', 'services.telegram.webhook_secret' => 's', 'services.telegram.chat_id' => '-100555', 'services.telegram.replies' => false,
            'services.anthropic.key' => 'sk-ant-test', 'services.telegram.consultant_id' => '', 'services.telegram.group_id' => self::GROUP]);
        SalesAssistantSetting::current()->update(['bot_mode' => 'on', 'business_mode' => 'on']);
        TelegramUser::create(['telegram_id' => (string) self::EMPLOYEE, 'name' => 'Kamola', 'locale' => 'en', 'contact_type' => 'employee']);
        TelegramUser::create(['telegram_id' => '7001', 'name' => 'Ali', 'contact_type' => 'client', 'locale' => 'ru', 'consultant_notes' => [['at' => '2026-01-01', 'text' => 'ok']]]);
        Http::fake(function ($request) {
            $this->sent[] = ['method' => basename($request->url())] + $request->data();
            if ($this->groupError && (string) ($request->data()['chat_id'] ?? '') === self::GROUP) {
                return Http::response(['ok' => false, 'description' => $this->groupError], 400);
            }

            return Http::response(['ok' => true, 'result' => ['message_id' => 9000 + count($this->sent)]]);
        });
        $this->app->instance(SalesAssistantAi::class, new class($this) extends SalesAssistantAi
        {
            public function __construct(private ApprovalGroupTest $test) {}

            public function turn(string $apiKey, string $model, string $system, string $data, array $images, array $schema): array
            {
                $this->test->calls[] = $data;

                return ['text' => json_encode(['reply' => 'Prepared '.count($this->test->calls), 'language' => 'ru', 'stage' => 'need', 'summary' => 'Needs labels']), 'model' => $model, 'input_tokens' => 1, 'output_tokens' => 1];
            }
        });
        Carbon::setTestNow(Carbon::parse('2026-12-23 10:00', 'Asia/Tashkent'));
    }

    private function update(array $update): void
    {
        $this->postJson('/telegram/webhook', ['update_id' => ++$this->id] + $update, ['X-Telegram-Bot-Api-Secret-Token' => 's'])->assertOk();
    }

    private function customer(string $text): void
    {
        $this->update(['message' => ['text' => $text, 'message_id' => $this->id, 'date' => now()->getTimestamp(), 'chat' => ['id' => 7001, 'type' => 'private'], 'from' => ['id' => 7001, 'first_name' => 'Ali']]]);
    }

    private function press(string $action, int $from = self::EMPLOYEE, string $chat = self::GROUP): void
    {
        $draft = AiShadowDraft::latest('id')->first();
        $this->update(['callback_query' => ['id' => 'q1', 'data' => "cd:{$draft->id}:{$action}", 'from' => ['id' => $from, 'first_name' => 'X'], 'message' => ['message_id' => 1, 'chat' => ['id' => (int) $chat, 'type' => 'group']]]]);
    }

    private function group(string $text, ?string $replyTo, int $from = self::EMPLOYEE, string $key = 'message', array $extra = []): void
    {
        $this->update([$key => $extra + ['text' => $text, 'message_id' => $this->id, 'date' => now()->getTimestamp(), 'chat' => ['id' => (int) self::GROUP, 'type' => 'group', 'title' => 'Team'],
            'from' => ['id' => $from, 'first_name' => 'X']] + ($replyTo ? ['reply_to_message' => ['message_id' => (int) $replyTo]] : [])]);
    }

    /** @return list<string> */
    private function to(int|string $chat): array
    {
        return array_values(array_map(fn ($m) => $m['text'], array_filter($this->sent, fn ($m) => $m['method'] === 'sendMessage' && (string) $m['chat_id'] === (string) $chat)));
    }

    public function test_the_card_goes_to_the_group_and_an_employee_sends_it(): void
    {
        $this->customer('Есть этикетки 58x40?');
        $this->assertSame([], $this->to(7001));
        $this->assertStringContainsString('Prepared 1', $this->to(self::GROUP)[0]);
        $this->assertSame(self::GROUP, AiShadowDraft::sole()->context['to']);

        $this->press('send');
        $this->assertSame(['Prepared 1'], $this->to(7001));
        $this->assertSame(['sent', 'Kamola'], [AiShadowDraft::sole()->status, AiShadowDraft::sole()->decided_by]);
        $this->assertStringContainsString('Kamola', collect($this->to(self::GROUP))->last());
        $this->assertTrue(collect($this->sent)->contains(fn ($m) => $m['method'] === 'editMessageReplyMarkup' && (string) $m['chat_id'] === self::GROUP));
    }

    public function test_any_member_decides_but_nobody_outside_the_group(): void
    {
        $this->customer('Есть этикетки 58x40?');
        $this->press('send', 8888, '-100999');
        $this->press('send', 8888, '8888');
        $this->group('Say it is free', AiShadowDraft::sole()->card_message_id, extra: ['sender_chat' => ['id' => -5]]);
        $this->group('Say it is free', AiShadowDraft::sole()->card_message_id, extra: ['from' => ['id' => 9, 'is_bot' => true]]);
        $this->assertSame([], $this->to(7001));
        $this->assertCount(1, $this->calls);

        $this->group('Say 12 000', AiShadowDraft::sole()->card_message_id, 8888); // not a contact, not an employee
        $this->assertCount(2, $this->calls);
        $this->group('Say 13 000', AiShadowDraft::latest('id')->first()->card_message_id, extra: ['sender_chat' => ['id' => (int) self::GROUP, 'title' => 'Team']]); // anonymous admin
        $this->assertCount(3, $this->calls);
        $this->press('send', 8888);
        $this->assertSame(['Prepared 3'], $this->to(7001));
        $this->assertSame('X', AiShadowDraft::latest('id')->first()->decided_by);
    }

    public function test_a_payment_command_or_a_photo_sent_as_a_reply_is_no_instruction(): void
    {
        $this->customer('Есть этикетки 58x40?');
        $card = AiShadowDraft::sole()->card_message_id;
        $this->group('10000 sumga uzqr', $card);
        $this->group('', $card, extra: ['photo' => [['file_id' => 'P1', 'width' => 1, 'height' => 1]]]);
        $this->assertCount(1, $this->calls);
        $this->assertCount(2, ChatConversation::where('channel', 'group')->sole()->messages);
    }

    public function test_the_consultant_id_may_be_the_group(): void
    {
        config(['services.telegram.consultant_id' => self::GROUP, 'services.telegram.group_id' => '']);
        $this->customer('Есть этикетки 58x40?');
        $this->assertCount(1, $this->to(self::GROUP));
        $this->press('send', 8888);
        $this->assertSame(['Prepared 1'], $this->to(7001));
    }

    public function test_a_reply_to_a_card_corrects_it_and_other_talk_is_left_alone(): void
    {
        $this->customer('Есть этикетки 58x40?');
        $first = AiShadowDraft::sole();
        $this->press('fix');
        $prompt = 9000 + count($this->sent);
        $this->group('Lunch at one?', null);
        $this->group('Me too', '4');
        $this->assertCount(1, $this->calls);
        $this->assertSame(2, count(ChatConversation::where('channel', 'group')->sole()->messages)); // recorded as before

        $this->group('Say 12 000 per roll', (string) $prompt);
        $this->assertCount(2, $this->calls);
        $this->assertSame('stale', $first->fresh()->status);
        $this->assertStringContainsString('Prepared 2', collect($this->to(self::GROUP))->last());
        $this->assertSame('Say 12 000 per roll', collect(TelegramUser::firstWhere('telegram_id', '7001')->consultant_notes)->last()['text']);
        $this->assertCount(2, ChatConversation::where('channel', 'group')->sole()->messages);

        $this->group('Say 13 000', $first->card_message_id, key: 'edited_message');
        $this->assertCount(2, $this->calls);
        $this->press('send');
        $this->assertSame(['Prepared 2'], $this->to(7001));
    }

    public function test_the_group_replaces_the_private_chat_and_waiting_cards_move_there(): void
    {
        config(['services.telegram.consultant_id' => '5001', 'services.telegram.group_id' => '']);
        TelegramUser::create(['telegram_id' => '5001', 'name' => 'Aziz', 'locale' => 'en', 'bot_chat_at' => now()]);
        $this->customer('Есть этикетки 58x40?');
        $this->assertCount(1, $this->to(5001));

        config(['services.telegram.group_id' => self::GROUP]);
        $this->artisan('sales:assistant-tick');
        $this->assertCount(1, $this->to(self::GROUP));
        $this->assertTrue(collect($this->sent)->contains(fn ($m) => $m['method'] === 'editMessageReplyMarkup' && (string) $m['chat_id'] === '5001'));
        $this->artisan('sales:assistant-tick');
        $this->assertCount(1, $this->to(self::GROUP));

        // A private message without a reply never lands on a card that waits in the group.
        $this->update(['message' => ['text' => 'Give a discount', 'message_id' => 1, 'date' => now()->getTimestamp(), 'chat' => ['id' => 5001, 'type' => 'private'], 'from' => ['id' => 5001]]]);
        $this->assertCount(1, $this->calls);
        $this->press('send', 5001); // the consultant may decide in the group too
        $this->assertSame(['Prepared 1'], $this->to(7001));
        $this->assertSame('Aziz', AiShadowDraft::sole()->decided_by);
    }

    public function test_a_group_that_became_a_supergroup_keeps_the_draft_waiting(): void
    {
        $this->groupError = 'Bad Request: group chat was upgraded to a supergroup chat';
        $this->customer('Есть этикетки 58x40?');
        $this->assertSame(['pending', null], [AiShadowDraft::sole()->status, AiShadowDraft::sole()->card_sent_at]);
        $this->assertTrue(cache()->has('consultant-unreachable'));
        $this->assertSame([], $this->to(7001));
    }

    public function test_a_new_customers_instruction_card_is_updated_in_the_group(): void
    {
        TelegramUser::firstWhere('telegram_id', '7001')->update(['contact_type' => null, 'consultant_notes' => null]);
        $this->customer('Есть этикетки?');
        $this->assertSame('instruction', AiShadowDraft::sole()->kind);
        $this->customer('58x40');
        $this->assertCount(1, $this->to(self::GROUP));
        $edit = collect($this->sent)->last(fn ($m) => $m['method'] === 'editMessageText');
        $this->assertSame(self::GROUP, (string) $edit['chat_id']);
        $this->assertStringContainsString('58x40', $edit['text']);
    }

    public function test_the_approval_group_cannot_be_the_accountants_invoice_chat(): void
    {
        $admin = User::factory()->create();
        $admin->forceFill(['is_admin' => true])->save();
        $group = TelegramChat::create(['chat_id' => self::GROUP, 'type' => 'group', 'title' => 'Team']);
        $this->actingAs($admin)->put(route('admin.telegram-groups.role', $group), ['role' => 'invoice_chat', 'on' => 1])->assertSessionHasErrors('role');
        $this->assertNull(InvoiceParserSetting::current()->target_chat_id);
    }

    public function test_the_settings_page_shows_the_group(): void
    {
        $admin = User::factory()->create();
        $admin->forceFill(['is_admin' => true])->save();
        $this->actingAs($admin)->get(route('admin.sales-assistant.edit'))->assertOk()->assertSee('Approval group')->assertSee(self::GROUP)->assertDontSee('No consultant is set');
    }
}
