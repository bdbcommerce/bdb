<?php

namespace Tests\Feature;

use App\Models\AiEmployee;
use App\Models\AiShadowDraft;
use App\Models\ChatConversation;
use App\Models\ChatLead;
use App\Models\ClientRequest;
use App\Models\ExpertQuestion;
use App\Models\InvoiceParserSetting;
use App\Models\SalesAssistantSetting;
use App\Models\TelegramBusinessConnection;
use App\Models\TelegramUser;
use App\Models\User;
use App\Models\VoiceTranscription;
use App\Services\SalesAssistant\SalesAssistantAi;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * QA of the sales assistant reading voice notes (VoiceReader): the admin view, Waiting for reply, captions, edits,
 * deletions, limits of the text, the flows a typed message reaches, shadow mode, off hours, the settings wording.
 */
class SalesAssistantVoiceQaTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'test-secret';

    /** @var list<string> the data Claude got */
    public array $calls = [];

    /** What Claude answers (merged over the blank answer). */
    public array $answer = [];

    private string $audio;

    private array $neuron;

    protected function setUp(): void
    {
        parent::setUp();
        // A Monday, 10:00 Tashkent: working time.
        $this->travelTo(Carbon::parse('2026-11-23 10:00', 'Asia/Tashkent'));
        config(['services.telegram.bot_token' => '123:abc', 'services.telegram.webhook_secret' => self::SECRET, 'services.telegram.chat_id' => '-100555',
            'services.telegram.replies' => false, 'services.anthropic.key' => 'sk-ant-test', 'services.telegram.voice' => 'transcribe',
            'services.neuronai.key' => 'nai_test_key_123', 'services.neuronai.url' => 'https://my.neuronai.uz/api/v1', 'services.groq.voice_daily_limit' => 300, 'services.groq.voice_daily_seconds' => 7200]);
        InvoiceParserSetting::current()->update(['source_chat_id' => '-1003333333333']);
        SalesAssistantSetting::current()->update(['bot_mode' => 'on', 'business_mode' => 'on']);

        $this->audio = self::ogg(7);
        $this->neuron = $this->heard('Zebra printer narxi qancha');
        Http::fake([
            'my.neuronai.uz/*' => fn () => Http::response($this->neuron),
            'api.groq.com/*' => fn () => Http::response(['text' => 'Groq eshitgan matn', 'duration' => 7.0, 'language' => 'uz']),
            'api.telegram.org/file/*' => fn () => Http::response($this->audio, 200, ['Content-Type' => 'audio/ogg']),
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['file_path' => 'voice/file_1.oga', 'message_id' => 900]]),
        ]);

        $test = $this;
        $this->app->instance(SalesAssistantAi::class, new class($test) extends SalesAssistantAi
        {
            public function __construct(private SalesAssistantVoiceQaTest $test) {}

            public function turn(string $apiKey, string $model, string $system, string $data, array $images, array $schema): array
            {
                $this->test->calls[] = $data;

                return ['text' => json_encode($this->test->answer + ['reply' => 'Narxini aytaman', 'language' => 'uz', 'ask_phone_button' => false, 'stage' => 'need',
                    'customer' => ['first_name' => '', 'last_name' => '', 'phone' => '', 'city' => '', 'company' => ''], 'business_type' => '', 'software' => '',
                    'items' => [], 'summary' => '', 'confirmed' => false, 'unknown_question' => '', 'cancelled' => false, 'follow_up_agreed' => false]),
                    'model' => $model, 'input_tokens' => 1, 'output_tokens' => 1];
            }
        });
    }

    private function heard(string $text, float $seconds = 7.0): array
    {
        return ['data' => ['text' => $text, 'language' => 'uz', 'duration_seconds' => $seconds, 'cost' => 7, 'balance' => 100], 'request_id' => 'r1'];
    }

    private static function ogg(float $seconds): string
    {
        $page = fn (int $granule, string $body) => 'OggS'."\0\0".pack('P', $granule).pack('V', 1).pack('V', 0).pack('V', 0).chr(1).chr(strlen($body)).$body;

        return $page(0, 'OpusHead'.str_repeat("\0", 11)).$page((int) ($seconds * 48000), str_repeat('a', 200));
    }

    private function update(array $update): void
    {
        $this->postJson('/telegram/webhook', $update, ['X-Telegram-Bot-Api-Secret-Token' => self::SECRET])->assertOk();
    }

    private function bot(int $id, array $message, int $from = 7001, string $key = 'message'): void
    {
        $this->update(['update_id' => 1000 + $id + ($key === 'message' ? 0 : 5000), $key => $message + ['message_id' => $id, 'date' => now()->getTimestamp(),
            'chat' => ['id' => $from, 'type' => 'private'], 'from' => ['id' => $from, 'first_name' => 'Ali']]]);
    }

    private function premium(int $id, array $message, string $key = 'business_message', int $from = 7002): void
    {
        $this->update(['update_id' => 2000 + $id + ($key === 'business_message' ? 0 : 5000), $key => $message + ['message_id' => $id, 'date' => now()->getTimestamp(), 'business_connection_id' => 'bc1',
            'chat' => ['id' => $from, 'type' => 'private'], 'from' => ['id' => $from, 'first_name' => 'Vali']]]);
    }

    private function connect(): void
    {
        TelegramBusinessConnection::create(['connection_id' => 'bc1', 'user_id' => '9000', 'user_chat_id' => '9000', 'name' => 'Aziz', 'is_enabled' => true, 'can_reply' => true]);
        // Monday here, only Sunday is a working day: outside working hours the assistant answers at once (no manager wait).
        SalesAssistantSetting::current()->update(['off_hours_mode' => 'ai', 'work_days' => [7]]);
    }

    private function hits(string $part): int
    {
        return Http::recorded(fn (Request $r) => str_contains($r->url(), $part))->count();
    }

    /** Texts sent to a chat with sendMessage. */
    private function sentTo(string $chat): array
    {
        return Http::recorded(fn (Request $r) => str_contains($r->url(), '/sendMessage') && (string) ($r->data()['chat_id'] ?? '') === $chat)
            ->map(fn ($pair) => (string) ($pair[0]->data()['text'] ?? ''))->values()->all();
    }

    private function voice(string $fileId = 'VOICE1', int $duration = 7): array
    {
        return ['voice' => ['file_id' => $fileId, 'file_unique_id' => 'U'.$fileId, 'duration' => $duration, 'mime_type' => 'audio/ogg']];
    }

    // --- Admin conversation page ---------------------------------------------------------------------------------

    public function test_the_admin_page_shows_the_player_and_the_escaped_text_in_the_bot_chat(): void
    {
        $this->neuron = $this->heard('<script>alert(1)</script> Этикетка нархи қанча? oʻzbekcha');
        $this->bot(1, $this->voice());
        $conversation = ChatConversation::sole();

        $this->get(route('admin.chat-conversations.show', $conversation))->assertRedirect();
        $this->actingAs(User::factory()->create(['is_admin' => false]))->get(route('admin.chat-conversations.show', $conversation))->assertRedirect(); // a non-admin is sent away (AdminMiddleware)

        $page = $this->actingAs(User::factory()->create(['is_admin' => true]))->get(route('admin.chat-conversations.show', $conversation))->assertOk();
        $page->assertSee('Transcript:')->assertSee('<script>alert(1)</script> Этикетка нархи қанча? oʻzbekcha')
            ->assertDontSee('<script>alert(1)</script>', false)
            ->assertSee(route('admin.telegram.media', 'VOICE1'), false)->assertSee('<audio', false)
            ->assertDontSee('Not answered yet')->assertDontSee('Bot step')
            ->assertDontSee('123:abc');
    }

    public function test_the_admin_page_shows_the_player_and_the_text_in_a_premium_account_chat(): void
    {
        $this->connect();
        $this->neuron = $this->heard('<b>Datalogic</b> skaner bormi');
        $this->premium(5, $this->voice('VOICE2'));
        $conversation = ChatConversation::sole();

        $this->actingAs(User::factory()->create(['is_admin' => true]))->get(route('admin.chat-conversations.show', $conversation))->assertOk()
            ->assertSee('Transcript:')->assertSee('<b>Datalogic</b> skaner bormi')->assertDontSee('<b>Datalogic</b>', false)
            ->assertSee(route('admin.telegram.media', 'VOICE2'), false)->assertSee('<audio', false)->assertSee('via Premium account');
        // The user page draws the same partial.
        $this->get(route('admin.telegram-users.show', TelegramUser::where('telegram_id', '7002')->sole()))->assertOk()
            ->assertSee('Transcript:')->assertDontSee('<b>Datalogic</b>', false);
    }

    // --- Waiting for reply ---------------------------------------------------------------------------------------

    public function test_waiting_for_reply_after_a_read_voice(): void
    {
        $this->bot(1, $this->voice());
        $this->assertFalse(ChatConversation::sole()->awaiting_reply, 'the assistant answered the voice');

        // The assistant read it but stayed silent: a person has to answer.
        $this->answer = ['reply' => ''];
        $this->bot(2, $this->voice('VOICE2'), 7005);
        $silent = ChatConversation::where('external_id', '7005')->sole();
        $this->assertTrue($silent->messages[0]['transcribed']);
        $this->assertTrue($silent->awaiting_reply);
    }

    public function test_waiting_for_reply_after_a_voice_that_could_not_be_read(): void
    {
        // The assistant stays silent: the forwarded voice waits for a person.
        $this->answer = ['reply' => ''];
        $this->bot(1, $this->voice('LONG', 300));
        $conversation = ChatConversation::sole();
        $this->assertSame([0, 1], [$this->hits('neuronai'), $this->hits('/forwardMessage')]);
        $this->assertArrayNotHasKey('content', $conversation->messages[0]);
        $this->assertTrue($conversation->awaiting_reply);
        $this->assertStringContainsString('[voice message — forwarded to the manager]', $this->calls[0]);
        $this->assertStringNotContainsString('transcribed automatically', $this->calls[0]);
    }

    // --- Captions, edits, deletions ------------------------------------------------------------------------------

    public function test_a_voice_with_a_caption_keeps_both_and_a_caption_edit_keeps_the_text_in_the_bot_chat(): void
    {
        $this->bot(1, $this->voice() + ['caption' => 'Shoshilinch iltimos']);
        $m = ChatConversation::sole()->messages[0];
        $this->assertSame(['Zebra printer narxi qancha', 'Shoshilinch iltimos', true], [$m['content'], $m['caption'], $m['transcribed']]);
        $this->assertStringContainsString('[voice message, transcribed automatically — words may be misheard; the manager also got the recording] Zebra printer narxi qancha Shoshilinch iltimos', $this->calls[0]);

        $this->bot(1, $this->voice() + ['caption' => 'Yangi izoh'], 7001, 'edited_message');
        $m = ChatConversation::sole()->messages[0];
        $this->assertSame(['Zebra printer narxi qancha', 'Yangi izoh', true, true], [$m['content'] ?? null, $m['caption'] ?? null, $m['transcribed'] ?? null, $m['edited'] ?? null]);
        $this->assertSame(1, $this->hits('neuronai'), 'an edit is not transcribed again');

        $this->actingAs(User::factory()->create(['is_admin' => true]))->get(route('admin.chat-conversations.show', ChatConversation::sole()))->assertOk()
            ->assertSee('Transcript:')->assertSee('Yangi izoh');
    }

    public function test_a_caption_edit_keeps_the_text_in_a_premium_account_chat(): void
    {
        $this->connect();
        $this->premium(5, $this->voice('VOICE2') + ['caption' => 'Birinchi']);
        $this->assertTrue(ChatConversation::sole()->messages[0]['transcribed']);

        $this->premium(5, $this->voice('VOICE2') + ['caption' => 'Ikkinchi'], 'edited_business_message');
        $m = ChatConversation::sole()->messages[0];
        $this->assertSame('Ikkinchi', $m['caption'] ?? null);
        $this->assertSame(['Zebra printer narxi qancha', true], [$m['content'] ?? null, $m['transcribed'] ?? null], 'the transcript is lost when the caption of a Premium-chat voice is edited');
    }

    public function test_an_edit_of_a_voice_never_seen_is_a_late_edit_and_is_not_transcribed(): void
    {
        $this->bot(1, ['text' => 'Salom']);
        $this->bot(77, $this->voice('OLD'), 7001, 'edited_message');
        $this->assertSame(0, $this->hits('neuronai'));
        $late = collect(ChatConversation::sole()->messages)->firstWhere('message_id', 77);
        $this->assertTrue($late['late_edit']);
        $this->assertArrayNotHasKey('transcribed', $late);
    }

    public function test_a_deleted_voice_keeps_its_text_but_leaves_the_assistants_view(): void
    {
        $this->connect();
        $this->answer = ['reply' => ''];
        $this->premium(5, $this->voice('VOICE2'));
        $this->update(['update_id' => 9001, 'deleted_business_messages' => ['business_connection_id' => 'bc1', 'chat' => ['id' => 7002, 'type' => 'private'], 'message_ids' => [5]]]);

        $conversation = ChatConversation::sole();
        $m = $conversation->messages[0];
        $this->assertSame([true, 'Zebra printer narxi qancha', true], [$m['deleted'], $m['content'], $m['transcribed']]);
        $this->assertFalse($conversation->awaiting_reply);

        // A message deleted before the text came back is not written to.
        $this->assertFalse($conversation->setVoiceText(5, 'late text', 'assistant', 'bc1'));
        // Another account's message with the same ID, or the bot chat's, is not touched either.
        $this->assertFalse($conversation->setVoiceText(5, 'x', 'assistant', 'other'));
        $this->assertFalse($conversation->setVoiceText(5, 'x'));

        $this->answer = [];
        $this->premium(6, ['text' => 'Salom']);
        $this->assertStringNotContainsString('Zebra printer narxi qancha', end($this->calls));
    }

    // --- Several voices, long and empty texts --------------------------------------------------------------------

    public function test_two_voices_in_a_row_are_both_read_and_reach_claude(): void
    {
        $this->bot(1, $this->voice('V1'));
        $this->neuron = $this->heard('Yetkazib berish bormi');
        $this->bot(2, $this->voice('V2'));

        $messages = ChatConversation::sole()->messages;
        $voices = collect($messages)->where('role', 'user')->values();
        $this->assertSame(['Zebra printer narxi qancha', 'Yetkazib berish bormi'], $voices->pluck('content')->all());
        $this->assertSame(2, $this->hits('neuronai'));
        $this->assertSame(2, VoiceTranscription::where('status', 'ok')->count());
        $this->assertSame(2, substr_count(end($this->calls), '[voice message, transcribed automatically'));
        $this->assertStringContainsString('Yetkazib berish bormi', end($this->calls));
        $this->assertFalse(ChatConversation::sole()->awaiting_reply);
    }

    public function test_a_very_long_transcript_is_cut_to_1500_characters(): void
    {
        $this->neuron = $this->heard(str_repeat('Этикетка ', 600));
        $this->bot(1, $this->voice());
        $m = ChatConversation::sole()->messages[0];
        $this->assertTrue($m['transcribed']);
        $this->assertSame(1500, mb_strlen($m['content']));
        $this->assertCount(1, $this->calls);
        $this->assertNotNull(json_decode(explode("\n", trim(substr($this->calls[0], strpos($this->calls[0], '{"at"'))))[0], true), 'the line Claude gets is still valid JSON');
    }

    public function test_whitespace_or_an_invented_text_is_forwarded_not_stored(): void
    {
        foreach ([1 => "  \n\t ", 2 => 'Спасибо за просмотр!', 3 => 'Thanks for watching.', 4 => 'Субтитры сделал DimaTorzok'] as $id => $text) {
            $this->neuron = $this->heard($text);
            $this->bot($id, $this->voice('V'.$id));
        }
        $this->assertSame([4, 4], [$this->hits('neuronai'), $this->hits('/forwardMessage')]);
        foreach (ChatConversation::sole()->messages as $m) {
            if (($m['role'] ?? null) === 'user') {
                $this->assertArrayNotHasKey('transcribed', $m);
                $this->assertArrayNotHasKey('content', $m);
            }
        }
        $this->assertSame(['empty', 'ok', 'ok', 'ok'], VoiceTranscription::orderBy('id')->pluck('status')->all());
        $this->assertStringNotContainsString('Спасибо за просмотр', implode("\n", $this->calls));
    }

    // --- The flows a typed message reaches -----------------------------------------------------------------------

    public function test_an_unknown_question_from_a_voice_becomes_a_client_request_and_an_expert_question(): void
    {
        TelegramUser::create(['telegram_id' => '8001', 'name' => 'Usta', 'contact_type' => 'employee', 'is_employee' => true, 'employee_role' => 'Service',
            'answers_questions' => true, 'bot_chat_at' => now(), 'step' => TelegramUser::STEP_DONE]);
        $this->neuron = $this->heard('ZT411 printerga qaysi ribbon mos keladi');
        $this->answer = ['reply' => 'Mutaxassisdan aniqlab beraman', 'unknown_question' => 'Which ribbon fits the ZT411?', 'unknown_topic' => 'zt411 ribbon'];
        $this->bot(1, $this->voice());

        $request = ClientRequest::sole();
        $this->assertSame(['open', 'Which ribbon fits the ZT411?'], [$request->status, $request->question]);
        $q = ExpertQuestion::sole();
        $this->assertSame('ZT411 printerga qaysi ribbon mos keladi', $q->customer_text, 'the expert sees what the customer said');
    }

    public function test_a_confirmed_request_from_a_voice_becomes_a_lead(): void
    {
        $this->neuron = $this->heard('Ha, tasdiqlayman, raqamim 90 123 45 67');
        $this->answer = ['reply' => 'Qabul qilindi', 'confirmed' => true, 'summary' => 'Zebra ZD421 x2', 'stage' => 'handed_over',
            'customer' => ['first_name' => 'Ali', 'last_name' => '', 'phone' => '+998901234567', 'city' => '', 'company' => ''],
            'items' => [['product' => 'Zebra ZD421', 'details' => '2 dona']]];
        $this->bot(1, $this->voice());

        $lead = ChatLead::sole();
        $this->assertSame(['telegram', '+998901234567'], [$lead->channel, $lead->phone]);
        $this->assertStringContainsString('Zebra ZD421 x2', $lead->topic);
        $this->assertNull(TelegramUser::where('telegram_id', '7001')->sole()->phone_verified_at, 'a spoken phone is not verified');
    }

    public function test_a_phone_said_in_a_voice_is_read_when_phones_are_not_sent_to_claude(): void
    {
        SalesAssistantSetting::current()->update(['claude_data' => ['phone' => false, 'username' => true, 'photos' => true, 'portrait' => true]]);
        $this->neuron = $this->heard('Mening raqamim +998 90 123 45 67');
        $this->bot(1, $this->voice());
        $this->assertStringNotContainsString('123 45 67', $this->calls[0]);
        $this->assertStringContainsString('[phone]', $this->calls[0]);
        $this->assertSame('+998901234567', TelegramUser::where('telegram_id', '7001')->sole()->phone);
    }

    // --- Shadow mode and off hours -------------------------------------------------------------------------------

    public function test_in_shadow_mode_the_answer_to_a_voice_is_a_draft_and_nothing_is_sent(): void
    {
        AiEmployee::where('name', 'Malika')->update(['status' => 'shadow']);
        $this->bot(1, $this->voice());

        $conversation = ChatConversation::sole();
        $this->assertTrue($conversation->messages[0]['transcribed']);
        $this->assertSame(['pending', 'Narxini aytaman'], [AiShadowDraft::sole()->status, AiShadowDraft::sole()->draft]);
        $this->assertSame([], $this->sentTo('7001'));
        $this->assertCount(1, $conversation->messages);
        $this->assertTrue($conversation->awaiting_reply);
        $this->assertSame(1, $this->hits('/forwardMessage')); // every bot-chat voice also goes to the sales chat
    }

    public function test_off_hours_note_mode_reads_the_voice_and_sends_only_the_note(): void
    {
        SalesAssistantSetting::current()->update(['off_hours_mode' => 'note', 'work_days' => [7]]);
        $this->bot(1, $this->voice());

        $conversation = ChatConversation::sole();
        $this->assertSame(['Zebra printer narxi qancha', true], [$conversation->messages[0]['content'], $conversation->messages[0]['transcribed']]);
        $this->assertTrue($conversation->messages[1]['off_hours']);
        $this->assertCount(0, $this->calls, 'no Claude turn outside working hours');
        $this->assertCount(1, $this->sentTo('7001'));
        $this->assertTrue($conversation->awaiting_reply, 'the note is not an answer');
        $this->assertSame(1, $this->hits('/forwardMessage')); // every bot-chat voice also goes to the sales chat
    }

    // --- Who is read ---------------------------------------------------------------------------------------------

    public function test_an_employee_and_the_account_owner_are_never_transcribed(): void
    {
        $this->connect();
        TelegramUser::create(['telegram_id' => '7300', 'name' => 'Xodim', 'contact_type' => 'employee', 'is_employee' => true, 'step' => TelegramUser::STEP_DONE]);
        $this->bot(1, $this->voice('E1'), 7300);
        // The owner's own voice in a Premium chat.
        $this->update(['update_id' => 9100, 'business_message' => ['message_id' => 9, 'date' => now()->getTimestamp(), 'business_connection_id' => 'bc1',
            'chat' => ['id' => 7002, 'type' => 'private'], 'from' => ['id' => 9000, 'first_name' => 'Aziz']] + $this->voice('O1')]);
        $this->assertSame(0, $this->hits('neuronai'));
        $this->assertSame(0, VoiceTranscription::count());
    }

    public function test_the_assistant_switched_off_for_a_chat_does_not_read_voice_there(): void
    {
        $this->connect();
        SalesAssistantSetting::current()->update(['business_mode' => 'off']);
        $this->premium(5, $this->voice('VOICE2'));
        $this->assertSame(0, $this->hits('neuronai'));
        $this->assertArrayNotHasKey('transcribed', ChatConversation::sole()->messages[0]);
    }

    public function test_a_premium_voice_that_cannot_be_read_is_not_forwarded_to_the_sales_chat(): void
    {
        $this->connect();
        $this->premium(5, $this->voice('LONG', 300));
        $this->assertSame(0, $this->hits('neuronai'));
        // Documents the behaviour the settings page describes differently ("is forwarded to the sales chat").
        $this->assertSame(0, $this->hits('/forwardMessage') + $this->hits('/copyMessage'));
        $this->assertStringContainsString('[voice message — forwarded to the manager]', $this->calls[0]);
    }

    public function test_groq_reads_for_the_sales_assistant_when_there_is_no_neuronai_key(): void
    {
        config(['services.neuronai.key' => null, 'services.groq.key' => 'gsk_test_key_123']);
        $this->bot(1, $this->voice());
        $m = ChatConversation::sole()->messages[0];
        $this->assertSame(['Groq eshitgan matn', true], [$m['content'], $m['transcribed']]);
        // The text is not sent back to the customer: only the assistant's answer.
        $this->assertSame(['Narxini aytaman'], $this->sentTo('7001'));
    }

    public function test_without_a_key_a_voice_is_forwarded_when_the_sales_assistant_is_on(): void
    {
        config(['services.neuronai.key' => null, 'services.groq.key' => null]);
        $this->bot(1, $this->voice());
        $this->assertSame(1, $this->hits('/forwardMessage'));
    }

    // --- AI settings page ----------------------------------------------------------------------------------------

    public function test_the_ai_settings_page_describes_each_state(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $page = fn () => $this->actingAs($admin)->get(route('admin.ai-models.index'))->assertOk()->assertDontSee('nai_test_key_123')->assertDontSee('gsk_test_key_123');

        // transcribe + NeuronAI
        $page()->assertSee('transcribed by NeuronAI')->assertSee('While the sales assistant is on')->assertSee('At most 10 voice notes per sender per hour');

        // forward
        config(['services.telegram.voice' => 'forward']);
        $page()->assertSee('forwarded to the sales chat with the customer', false)->assertDontSee('While the sales assistant is on');

        // transcribe + Groq only
        config(['services.telegram.voice' => 'transcribe', 'services.neuronai.key' => null, 'services.groq.key' => 'gsk_test_key_123']);
        $page()->assertSee('Groq Whisper')->assertSee('GROQ_API_KEY in .env');

        // transcribe, no key
        config(['services.groq.key' => null]);
        $page()->assertSee('off — set NEURONAI_API_KEY');
    }
}
