<?php

namespace Tests\Feature;

use App\Models\AiShadowDraft;
use App\Models\ChatConversation;
use App\Models\ClientReminder;
use App\Models\SalesAssistantSetting;
use App\Models\TelegramBusinessConnection;
use App\Models\TelegramUser;
use App\Services\AiErrorAlerts;
use App\Services\SalesAssistant\IntentReader;
use App\Services\SalesAssistant\SalesAssistant;
use App\Services\SalesAssistant\SalesAssistantAi;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

/** A mere greeting is greeted back at once; the end of a conversation gets no answer, the consultant is told. Claude and Telegram are faked. */
class MessageIntentTest extends TestCase
{
    use RefreshDatabase;

    private const CONSULTANT = 5001;

    /** @var list<string> what the intent step was given */
    public array $reads = [];

    /** @var list<string> */
    public array $turns = [];

    /** @var list<array|string> */
    public array $meanings = [];

    public string $reply = 'Prepared';

    public ?Closure $during = null;

    private array $sent = [];

    private bool $reachable = true;

    private int $id = 100;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->bind(IntentReader::class, fn ($app) => new IntentReader($app->make(SalesAssistantAi::class), $app->make(AiErrorAlerts::class)));
        config(['services.telegram.bot_token' => '123:abc', 'services.telegram.webhook_secret' => 's', 'services.telegram.chat_id' => '-100555', 'services.telegram.replies' => false,
            'services.anthropic.key' => 'sk-ant-test', 'services.telegram.consultant_id' => (string) self::CONSULTANT]);
        SalesAssistantSetting::current()->update(['bot_mode' => 'on', 'business_mode' => 'on', 'off_hours_mode' => 'note']);
        TelegramUser::create(['telegram_id' => (string) self::CONSULTANT, 'name' => 'Kamola', 'locale' => 'en', 'bot_chat_at' => now()]);
        Http::fake(function ($request) {
            if (! $this->reachable && (string) ($request->data()['chat_id'] ?? '') === (string) self::CONSULTANT) {
                return Http::response(['ok' => false, 'description' => 'Forbidden'], 403);
            }
            $this->sent[] = ['method' => basename($request->url())] + $request->data();

            return Http::response(['ok' => true, 'result' => ['message_id' => 9000 + count($this->sent)]]);
        });
        $this->app->instance(SalesAssistantAi::class, new class($this) extends SalesAssistantAi
        {
            public function __construct(private MessageIntentTest $test) {}

            public function turn(string $apiKey, string $model, string $system, string $data, array $images, array $schema): array
            {
                $usage = ['model' => $model, 'input_tokens' => 1, 'output_tokens' => 1];
                if (isset($schema['properties']['intent'])) {
                    $this->test->reads[] = $data;
                    $during = $this->test->during;
                    $this->test->during = null;
                    $during && $during();
                    $meaning = array_shift($this->test->meanings) ?? [];
                    if ($meaning === 'fail') {
                        throw new RuntimeException('overloaded');
                    }

                    return ['text' => json_encode($meaning + ['intent' => 'other', 'language' => 'uz', 'asks_how_are_you' => false, 'refused' => false])] + $usage;
                }
                $this->test->turns[] = $data;

                return ['text' => json_encode(['reply' => $this->test->reply, 'language' => 'uz', 'stage' => 'need', 'summary' => ''])] + $usage;
            }
        });
        Carbon::setTestNow(Carbon::parse('2026-12-23 10:00', 'Asia/Tashkent')); // Wednesday
    }

    private function write(string $text, array $extra = []): void
    {
        $this->id++;
        $this->postJson('/telegram/webhook', ['update_id' => $this->id, 'message' => $extra + ['text' => $text, 'message_id' => $this->id, 'date' => now()->getTimestamp(),
            'chat' => ['id' => 7001, 'type' => 'private'], 'from' => ['id' => 7001, 'first_name' => 'Ali']]], ['X-Telegram-Bot-Api-Secret-Token' => 's'])->assertOk();
    }

    /** @return list<string> */
    private function to(int $chat): array
    {
        return array_values(array_map(fn ($m) => $m['text'], array_filter($this->sent, fn ($m) => $m['method'] === 'sendMessage' && (string) $m['chat_id'] === (string) $chat)));
    }

    private function known(): TelegramUser
    {
        return TelegramUser::create(['telegram_id' => '7001', 'name' => 'Ali', 'contact_type' => 'client', 'consultant_notes' => [['at' => '2026-12-01', 'text' => 'Regular client']]]);
    }

    public function test_a_new_customers_greeting_is_answered_at_once_in_uzbek_cyrillic(): void
    {
        $this->meanings = [['intent' => 'greeting']];
        $this->write('Ассалому алайкум');

        $this->assertSame(['Ва алайкум ассалом! Мен Рустам, BDB компаниясининг AI ёрдамчисиман. Сизга қандай ёрдам бера оламан?'], $this->to(7001));
        $this->assertSame([[], 0], [$this->turns, AiShadowDraft::count()]);
        $note = $this->to(self::CONSULTANT);
        $this->assertCount(1, $note);
        $this->assertStringContainsString('Ассалому алайкум', $note[0]);
        $this->assertStringContainsString('I greeted them back', $note[0]);
        $c = ChatConversation::sole();
        $this->assertFalse($c->awaiting_reply);
        $this->assertSame('uz', $c->sales_state['language']);
        $this->assertSame('uz', TelegramUser::where('telegram_id', '7001')->value('locale'));

        // The first real question of a new customer: the consultant still says how to handle them.
        $this->write('Принтер борми?');
        $this->assertStringContainsString('"from":"we"', $this->reads[1]);
        $this->assertCount(1, $this->to(7001));
        $this->assertSame('instruction', AiShadowDraft::sole()->kind);
        $this->assertTrue($c->fresh()->awaiting_reply);
    }

    public function test_greetings_in_every_language(): void
    {
        foreach ([['Salom', 'uz', false, null, 'Assalomu alaykum! Sizga qanday yordam bera olaman?'],
            ['Assalomu alaykum, yaxshimisiz', 'uz', true, 'Rustam', 'Va alaykum assalom! Rahmat, hammasi yaxshi. Men Rustam, BDB kompaniyasining AI yordamchisiman. Sizga qanday yordam bera olaman?'],
            ['Салом', 'uz', false, null, 'Ассалому алайкум! Сизга қандай ёрдам бера оламан?'],
            ['Здравствуйте', 'ru', false, 'Rustam', 'Здравствуйте! Я Rustam, AI-помощник компании BDB. Чем могу помочь?'],
            ['Hi, how are you', 'en', true, null, 'Hello! I am fine, thank you. How can I help you?']] as [$wrote, $language, $how, $name, $text]) {
            $this->assertSame($text, IntentReader::greeting($wrote, $language, $how, $name));
        }
    }

    public function test_the_end_of_a_conversation_gets_no_answer_and_the_consultant_is_told(): void
    {
        $this->known();
        $this->meanings = [[], ['intent' => 'closing', 'refused' => true]];
        $this->write('Принтер борми?');
        $draft = AiShadowDraft::sole();
        $this->assertSame('pending', $draft->status);
        $this->write('Раҳмат, керак эмас');

        $this->assertCount(1, $this->turns);
        $this->assertSame([], $this->to(7001));
        $this->assertSame('stale', $draft->fresh()->status);
        $this->assertSame(1, AiShadowDraft::count());
        $notes = $this->to(self::CONSULTANT);
        $this->assertStringContainsString('no answer is needed', end($notes));
        $this->assertFalse(ChatConversation::sole()->awaiting_reply);
        $this->artisan('sales:assistant-tick');
        $this->assertCount(count($notes), $this->to(self::CONSULTANT), 'told once');
    }

    public function test_a_refusal_cancels_the_reminder(): void
    {
        $user = $this->known();
        $this->meanings = [['intent' => 'closing', 'refused' => true]];
        $reminder = ClientReminder::create(['telegram_user_id' => $user->id, 'due_at' => now()->addDay(), 'status' => 'planned', 'reason' => 'x']);
        $this->write('Kerak emas');
        $this->assertSame('cancelled', $reminder->fresh()->status);
        $this->assertSame('cancelled', ChatConversation::sole()->sales_state['stage']);
    }

    public function test_outside_working_hours_a_goodbye_gets_no_note(): void
    {
        $this->known();
        Carbon::setTestNow(Carbon::parse('2026-12-23 23:00', 'Asia/Tashkent'));
        $this->meanings = [['intent' => 'closing'], ['intent' => 'greeting'], []];
        $this->write('Rahmat');
        $this->assertSame([], $this->to(7001));
        $this->write('Salom');
        $this->assertCount(1, $this->to(7001), 'the greeting only');
        $this->write('Skaner bormi');
        $this->assertCount(2, $this->to(7001), 'now the note with our hours');
    }

    public function test_a_question_written_right_after_the_greeting_is_read_together_with_it(): void
    {
        $this->known();
        $this->meanings = [['intent' => 'greeting'], []];
        $this->during = function () {
            $c = ChatConversation::sole();
            $c->update(['messages' => [...$c->messages, ['role' => 'user', 'content' => 'Skaner bormi', 'message_id' => 500, 'at' => now()->toIso8601String()]]]);
        };
        $this->write('Salom');
        $this->assertCount(2, $this->reads);
        $this->assertSame([], $this->to(7001));
        $this->assertSame('Prepared', AiShadowDraft::sole()->draft);
    }

    public function test_numbers_long_texts_files_and_failures_go_to_the_normal_turn(): void
    {
        $this->known();
        $this->write('5 ta skaner, rahmat');
        $this->write(str_repeat('salom ', 50));
        $this->assertSame([], $this->reads);
        $this->assertCount(2, $this->turns);

        ChatConversation::sole()->markHandled();
        $this->meanings = ['fail'];
        $this->write('Salom');
        $this->assertCount(1, $this->reads);
        $this->assertCount(3, $this->turns);
        $this->assertSame([], $this->to(7001));
    }

    public function test_no_automatic_greeting_while_a_person_talks_and_only_a_few_a_day(): void
    {
        $this->known();
        $this->meanings = array_fill(0, 9, ['intent' => 'greeting']);
        foreach (range(1, 3) as $i) {
            $this->write('Salom');
        }
        $this->assertCount(1, $this->to(7001), 'once a day');
        $this->assertSame(0, AiShadowDraft::count());
        $this->assertFalse(ChatConversation::sole()->awaiting_reply);
        $notes = $this->to(self::CONSULTANT);
        $this->assertStringContainsString('already greeted them today', end($notes));

        Carbon::setTestNow(now()->addDay());
        $c = ChatConversation::latest('id')->first();
        $c->update(['messages' => [...$c->messages, ['role' => 'admin', 'content' => 'Hello', 'at' => now()->toIso8601String()]]]);
        $this->write('Salom');
        $this->assertCount(1, $this->to(7001));
    }

    public function test_a_goodbye_the_consultant_could_not_be_told_about_stays_on_the_waiting_list(): void
    {
        $this->known();
        $this->reachable = false;
        $this->meanings = [['intent' => 'closing']];
        $this->write('Rahmat');
        $this->assertSame([[], 0], [$this->turns, AiShadowDraft::count()]);
        $this->assertTrue(ChatConversation::sole()->awaiting_reply);
    }

    public function test_a_turn_with_nothing_to_answer_tells_the_consultant(): void
    {
        $this->known();
        $this->reply = '';
        $this->write('Mayli');
        $this->assertSame(0, AiShadowDraft::count());
        $this->assertStringContainsString('nothing to answer', $this->to(self::CONSULTANT)[0]);
        $this->assertTrue(ChatConversation::sole()->awaiting_reply, 'a person decides');
    }

    public function test_a_greeting_or_thanks_does_not_drop_what_we_owe(): void
    {
        $this->known();
        $this->meanings = [[], ['intent' => 'closing'], ['intent' => 'greeting']];
        $this->write('Skaner bormi?');
        $this->write('Rahmat, kutaman');
        $this->assertSame(1, AiShadowDraft::waiting()->count());
        $this->assertTrue(ChatConversation::sole()->awaiting_reply);

        // The next day, in a new session.
        Carbon::setTestNow(now()->addHours(26));
        $this->write('Assalomu alaykum');
        $this->assertSame(2, ChatConversation::count());
        $this->assertStringContainsString('Skaner bormi?', $this->reads[2]);
        $this->assertSame([], $this->to(7001));
        $this->assertSame(1, AiShadowDraft::waiting()->count());
    }

    public function test_a_greeting_edited_into_a_question_is_answered(): void
    {
        $this->known();
        $this->meanings = [['intent' => 'greeting'], []];
        $this->write('Salom');
        $this->assertFalse(ChatConversation::sole()->awaiting_reply);
        $edited = $this->id++;
        $this->postJson('/telegram/webhook', ['update_id' => $this->id, 'edited_message' => ['text' => 'Salom, skaner bormi?', 'message_id' => $edited, 'date' => now()->getTimestamp(),
            'chat' => ['id' => 7001, 'type' => 'private'], 'from' => ['id' => 7001, 'first_name' => 'Ali']]], ['X-Telegram-Bot-Api-Secret-Token' => 's'])->assertOk();
        $this->assertTrue(ChatConversation::sole()->awaiting_reply);
        $this->artisan('sales:assistant-tick');
        $this->assertSame('Prepared', AiShadowDraft::sole()->draft);
    }

    public function test_an_unfinished_request_still_reaches_the_sales_chat_after_thanks(): void
    {
        $this->known();
        $this->meanings = [[], ['intent' => 'closing'], ['intent' => 'closing']];
        $this->write('Skaner kerak');
        $c = ChatConversation::sole();
        $c->update(['messages' => [...$c->messages, ['role' => 'assistant', 'content' => 'Qaysi shahar?', 'at' => now()->toIso8601String()]]]);
        AiShadowDraft::query()->delete();
        $this->write('Rahmat');
        $c->refresh();
        $c->sales_state = ['stage' => 'contacts', 'summary' => '10 x DS2208'] + $c->sales_state;
        $c->save();
        $this->assertFalse($c->awaiting_reply);
        $settings = SalesAssistantSetting::current();
        $this->assertNull(SalesAssistant::nudgeDue($c, $settings));
        $later = now()->addHours($settings->close_after_hours + 1);
        $this->assertSame('close', SalesAssistant::nudgeDue($c, $settings, $later));

        // A person took over: their "thanks" is no unfinished request.
        $c->update(['messages' => [...$c->messages, ['role' => 'owner', 'content' => 'Ok', 'at' => now()->toIso8601String()]]]);
        $this->write('Rahmat');
        $this->assertFalse($c->fresh()->awaiting_reply);
        $this->assertNull(SalesAssistant::nudgeDue($c->fresh(), $settings, $later));
    }

    public function test_a_premium_chat_and_a_chat_the_assistant_is_off_for(): void
    {
        $this->known();
        TelegramBusinessConnection::create(['connection_id' => 'bc1', 'user_id' => '5555', 'name' => 'Boss', 'is_enabled' => true, 'can_reply' => true]);
        $premium = fn (string $text) => $this->postJson('/telegram/webhook', ['update_id' => ++$this->id, 'business_message' => ['business_connection_id' => 'bc1', 'text' => $text, 'message_id' => $this->id,
            'date' => now()->getTimestamp(), 'chat' => ['id' => 7001, 'type' => 'private'], 'from' => ['id' => 7001, 'first_name' => 'Ali']]], ['X-Telegram-Bot-Api-Secret-Token' => 's'])->assertOk();
        $this->meanings = [['intent' => 'greeting']];
        $premium('Salom');
        $this->assertCount(1, $this->to(7001));
        $this->assertFalse(ChatConversation::sole()->awaiting_reply);

        SalesAssistantSetting::current()->update(['bot_mode' => 'off']);
        $this->write('SECRET question');
        $premium('Salom');
        $this->assertCount(1, $this->reads, 'nothing of the bot chat goes to Claude');
        $this->assertTrue(ChatConversation::sole()->awaiting_reply);
    }

    public function test_a_later_question_counts_from_itself_and_the_script_follows_the_last_words(): void
    {
        $this->known();
        $this->meanings = [['intent' => 'greeting', 'language' => 'ru'], ['intent' => 'greeting', 'asks_how_are_you' => true], []];
        $this->write('Здравствуйте');
        $this->write('Salom, yaxshimisiz');
        $this->assertSame('Assalomu alaykum! Rahmat, hammasi yaxshi. Sizga qanday yordam bera olaman?', $this->to(7001)[1]);

        Carbon::setTestNow(now()->addHours(3));
        $this->write('Skaner bormi');
        $c = ChatConversation::sole();
        $this->assertTrue($c->awaiting_reply);
        $this->assertTrue($c->last_message_at->equalTo(now()));
        $this->assertSame('Skaner bormi', AiShadowDraft::sole()->context['asked']);

        // A typing mistake corrected in the old greeting does not touch the waiting card.
        $this->postJson('/telegram/webhook', ['update_id' => ++$this->id, 'edited_message' => ['text' => 'Здравствуйте!', 'message_id' => 101, 'date' => now()->getTimestamp(),
            'chat' => ['id' => 7001, 'type' => 'private'], 'from' => ['id' => 7001, 'first_name' => 'Ali']]], ['X-Telegram-Bot-Api-Secret-Token' => 's'])->assertOk();
        $this->artisan('sales:assistant-tick');
        $this->assertSame('pending', AiShadowDraft::sole()->status);
    }

    public function test_an_answered_question_of_yesterday_does_not_keep_the_chat_open(): void
    {
        $this->known();
        $this->meanings = [[], [], ['intent' => 'closing']];
        $this->write('Skaner bormi?');
        Carbon::setTestNow(now()->addHours(26));
        $this->write('Bormi?');
        app(SalesAssistant::class)->sendDraft(AiShadowDraft::waiting()->sole(), 'Ha, bor', 'Kamola');
        $this->write('Rahmat');
        $this->assertCount(2, $this->turns);
        $this->assertFalse(ChatConversation::latest('id')->first()->awaiting_reply);
    }

    public function test_an_edit_while_the_greeting_is_on_its_way_is_not_lost(): void
    {
        $this->known();
        $this->meanings = [['intent' => 'greeting'], []];
        $this->write('Salom');
        $c = ChatConversation::sole();
        $messages = $c->messages;
        $messages[0]['content'] = 'Salom, skaner bormi?';
        $c->sales_state = ['handled' => 1, 'settled' => 0];
        $c->messages = $messages;
        $c->save();
        $c->settle('Salom');
        $this->assertTrue($c->fresh()->awaiting_reply);
        $this->artisan('sales:assistant-tick');
        $this->assertSame('Prepared', AiShadowDraft::sole()->draft);
    }
}
