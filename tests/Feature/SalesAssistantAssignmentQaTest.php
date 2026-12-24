<?php

namespace Tests\Feature;

use App\Models\AiEmployee;
use App\Models\ChatConversation;
use App\Models\ChatLead;
use App\Models\InvoiceParserSetting;
use App\Models\SalesAssistantSetting;
use App\Models\TelegramBusinessConnection;
use App\Models\TelegramUser;
use App\Models\User;
use App\Services\SalesAssistant\SalesAssistantAi;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\ApprovesInstantly;
use Tests\TestCase;

/** QA edge cases for contact types, the greeting and the reply_to check. */
class SalesAssistantAssignmentQaTest extends TestCase
{
    use ApprovesInstantly, RefreshDatabase;

    private const SECRET = 'test-secret';

    public array $calls = [];

    public array $greeting = [];

    public array $turn = [];

    public bool $fail = false;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.telegram.bot_token' => '123:abc', 'services.telegram.webhook_secret' => self::SECRET, 'services.telegram.chat_id' => '-100555',
            'services.telegram.replies' => false, 'services.anthropic.key' => 'sk-ant-test', 'app.url' => 'https://bdb.test']);
        InvoiceParserSetting::current()->update(['source_chat_id' => '-1003333333333']);
        SalesAssistantSetting::current()->update(['bot_mode' => 'on', 'business_mode' => 'on', 'require_assignment' => true, 'wait_minutes' => 5]);
        $id = 899;
        Http::fake(['api.telegram.org/*' => function () use (&$id) {
            return Http::response(['ok' => true, 'result' => ['message_id' => ++$id]]);
        }]);
        Carbon::setTestNow(Carbon::parse('2026-11-24 10:00', 'Asia/Tashkent')); // Tuesday, working hours

        $test = $this;
        $this->app->instance(SalesAssistantAi::class, new class($test) extends SalesAssistantAi
        {
            public function __construct(private SalesAssistantAssignmentQaTest $test) {}

            public function turn(string $apiKey, string $model, string $system, string $data, array $images, array $schema): array
            {
                $greeting = count($schema['required']) === 3;
                $this->test->calls[] = ['kind' => $greeting ? 'greeting' : 'turn', 'system' => $system, 'data' => $data];
                if ($this->test->fail) {
                    throw new RuntimeException('overloaded');
                }
                $answer = $greeting
                    ? $this->test->greeting + ['reply' => 'Assalomu alaykum! BDB. Menejer tez orada bogʻlanadi.', 'language' => 'uz', 'context_unknown' => false]
                    : $this->test->turn + ['reply' => 'Qanday biznesingiz bor?', 'language' => 'uz', 'ask_phone_button' => false, 'stage' => 'need',
                        'customer' => ['first_name' => '', 'last_name' => '', 'phone' => '', 'city' => '', 'company' => ''], 'business_type' => '', 'software' => '',
                        'items' => [], 'summary' => '', 'confirmed' => false, 'unknown_question' => '', 'cancelled' => false, 'follow_up_agreed' => false, 'hand_to' => '', 'context_unknown' => false];

                return ['text' => json_encode($answer), 'model' => $model, 'input_tokens' => 10, 'output_tokens' => 10];
            }
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function botUpdate(int $id, array $message): void
    {
        $this->postJson('/telegram/webhook', ['update_id' => $id, 'message' => $message + ['message_id' => $id, 'date' => now()->getTimestamp(),
            'chat' => ['id' => 7001, 'type' => 'private'], 'from' => ['id' => 7001, 'first_name' => 'Ali', 'username' => 'ali_uz']]],
            ['X-Telegram-Bot-Api-Secret-Token' => self::SECRET])->assertOk();
    }

    private function businessUpdate(int $id, string $text, array $extra = [], int $from = 7002): void
    {
        $this->postJson('/telegram/webhook', ['update_id' => $id, 'business_message' => $extra + ['text' => $text, 'message_id' => $id, 'date' => now()->getTimestamp(), 'business_connection_id' => 'bc1',
            'chat' => ['id' => 7002, 'type' => 'private'], 'from' => ['id' => $from, 'first_name' => $from === 7002 ? 'Vali' : 'Aziz']]],
            ['X-Telegram-Bot-Api-Secret-Token' => self::SECRET])->assertOk();
    }

    private function sentTo(string $chatId): array
    {
        return Http::recorded(fn (Request $r) => str_contains($r->url(), '/sendMessage'))->map(fn ($p) => $p[0]->data())
            ->filter(fn ($m) => (string) ($m['chat_id'] ?? '') === $chatId)->values()->all();
    }

    private function connection(bool $canReply = true): void
    {
        TelegramBusinessConnection::create(['connection_id' => 'bc1', 'user_id' => '9000', 'user_chat_id' => '9000', 'name' => 'Aziz', 'is_enabled' => true, 'can_reply' => $canReply]);
    }

    public function test_client_replying_to_a_manager_message_sent_from_the_admin_panel_is_answered(): void
    {
        TelegramUser::create(['telegram_id' => '7001', 'contact_type' => 'client', 'source' => 'bot']);
        SalesAssistantSetting::current()->update(['wait_minutes' => 0]);
        $this->botUpdate(1, ['text' => 'Salom']);
        $c = ChatConversation::where('channel', 'telegram')->sole();
        $admin = User::factory()->create(['is_admin' => true]);
        $this->actingAs($admin)->post(route('admin.chat-conversations.reply', $c), ['message' => 'Qaysi model kerak?'])->assertRedirect();
        $this->assertSame(['turn'], array_column($this->calls, 'kind'));

        // Telegram gave the AI reply 900 and the manager's message 901; the customer swipes-replies to it.
        $this->botUpdate(2, ['text' => 'Zebra ZD421', 'reply_to_message' => ['message_id' => 901, 'text' => 'Qaysi model kerak?']]);
        $c->refresh();
        $this->assertEmpty($c->sales_state['context_unknown'] ?? null, 'a reply to our own manager is not an unknown beginning');
    }

    public function test_admin_pages_access_and_user_page_states(): void
    {
        $user = TelegramUser::create(['telegram_id' => '7001', 'source' => 'bot', 'phone' => '+998901234567', 'name' => 'Ali']);
        ChatLead::create(['name' => 'Ali', 'phone' => '+998901234567', 'channel' => 'telegram', 'locale' => 'uz']);

        $this->get(route('admin.telegram-users.show', $user))->assertRedirect();
        $this->get(route('admin.sales-assistant.edit'))->assertRedirect();
        $plain = User::factory()->create(['is_admin' => false]);
        $this->assertContains($this->actingAs($plain)->get(route('admin.telegram-users.show', $user))->status(), [302, 403]);
        $this->assertContains($this->actingAs($plain)->put(route('admin.telegram-users.update', $user), ['contact_type' => 'client'])->status(), [302, 403]);
        $this->assertNull($user->fresh()->contact_type);

        $admin = User::factory()->create(['is_admin' => true]);
        $this->actingAs($admin)->get(route('admin.telegram-users.show', $user))->assertOk()
            ->assertSee('Not assigned yet')->assertSee('a request with the same phone exists')->assertSee('Use it');
        foreach (['unassigned', 'clients', 'suppliers', 'employees', 'all'] as $f) {
            $this->actingAs($admin)->get(route('admin.telegram-users.index', ['filter' => $f]))->assertOk();
        }
        $this->actingAs($admin)->get(route('admin.telegram-users.index', ['filter' => 'unassigned']))->assertSee('Ali');
        $this->actingAs($admin)->get(route('admin.telegram-users.index', ['filter' => 'clients']))->assertDontSee('+998901234567');

        // Invalid type / non-runnable agent.
        $this->actingAs($admin)->put(route('admin.telegram-users.update', $user), ['contact_type' => 'boss'])->assertSessionHasErrors('contact_type');
        $mock = AiEmployee::create(['name' => 'Analyst', 'role' => 'x', 'kind' => 'analyst', 'status' => 'draft']);
        $this->actingAs($admin)->put(route('admin.telegram-users.update', $user), ['contact_type' => 'client', 'ai_employee_id' => $mock->id])->assertSessionHasErrors('ai_employee_id');

        // Supplier → type kept when the type select is sent empty? (Not assigned.)
        $this->actingAs($admin)->put(route('admin.telegram-users.update', $user), ['contact_type' => 'supplier'])->assertSessionHasNoErrors();
        $this->assertSame('supplier', $user->fresh()->contact_type);
        $this->actingAs($admin)->put(route('admin.telegram-users.update', $user), ['contact_type' => ''])->assertSessionHasNoErrors();
        $this->assertNull($user->fresh()->contact_type);
        $this->assertNull($user->fresh()->assigned_at);
        // Legacy tick alone.
        $this->actingAs($admin)->put(route('admin.telegram-users.update', $user), ['is_employee' => '1'])->assertSessionHasNoErrors();
        $this->assertSame('employee', $user->fresh()->contact_type);
        $this->actingAs($admin)->put(route('admin.telegram-users.update', $user), ['is_employee' => '0'])->assertSessionHasNoErrors();
        $this->assertSame('client', $user->fresh()->contact_type);
    }
}
