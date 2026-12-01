<?php

namespace Tests\Feature;

use App\Models\ChatConversation;
use App\Models\InvoiceParserSetting;
use App\Models\SalesAssistantSetting;
use App\Models\TelegramBusinessConnection;
use App\Models\TelegramUser;
use App\Services\SalesAssistant\SalesAssistant;
use App\Services\SalesAssistant\SalesAssistantAi;
use App\Services\SalesAssistant\VoiceReader;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Logic review: where the sales assistant's voice reading (VoiceReader, TELEGRAM_VOICE_MODE=transcribe) meets other
 * features — turns running at the same time, the assistant staying silent, edits, the old bot flow, shared counters.
 * Tests named test_conflict_* describe the behaviour the features need together and fail while the conflict is open.
 */
class SalesAssistantVoiceLogicTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'test-secret';

    public array $calls = [];

    public bool $claudeFails = false;

    /** Runs while the transcriber is "working" (another webhook / the tick at the same moment). */
    public ?\Closure $during = null;

    private string $audio;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.telegram.bot_token' => '123:abc', 'services.telegram.webhook_secret' => self::SECRET, 'services.telegram.chat_id' => '-100555',
            'services.telegram.replies' => false, 'services.anthropic.key' => 'sk-ant-test', 'services.telegram.voice' => 'transcribe',
            'services.neuronai.key' => 'nai_test_key_123', 'services.neuronai.url' => 'https://my.neuronai.uz/api/v1', 'services.groq.voice_daily_limit' => 300, 'services.groq.voice_daily_seconds' => 7200]);
        InvoiceParserSetting::current()->update(['source_chat_id' => '-1003333333333']);
        // Always working time, so decision() is the plain working-hours logic unless a test changes it.
        SalesAssistantSetting::current()->update(['bot_mode' => 'on', 'business_mode' => 'on', 'work_days' => [1, 2, 3, 4, 5, 6, 7], 'work_start' => '00:00', 'work_end' => '23:59']);
        $this->travelTo(now('Asia/Tashkent')->setTime(12, 0));

        $this->audio = self::ogg(7);
        Http::fake([
            'my.neuronai.uz/*' => function () {
                if ($hook = $this->during) {
                    $this->during = null;
                    $hook();
                }

                return Http::response(['data' => ['text' => 'Zebra printer narxi qancha', 'language' => 'uz', 'duration_seconds' => 7.0, 'cost' => 7, 'balance' => 100], 'request_id' => 'r1']);
            },
            'api.telegram.org/file/*' => fn () => Http::response($this->audio, 200, ['Content-Type' => 'audio/ogg']),
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['file_path' => 'voice/file_1.oga', 'message_id' => 900]]),
        ]);

        $test = $this;
        $this->app->instance(SalesAssistantAi::class, new class($test) extends SalesAssistantAi
        {
            public function __construct(private SalesAssistantVoiceLogicTest $test) {}

            public function turn(string $apiKey, string $model, string $system, string $data, array $images, array $schema): array
            {
                $this->test->calls[] = $data;
                if ($this->test->claudeFails) {
                    throw new \RuntimeException('overloaded');
                }

                return ['text' => json_encode(['reply' => 'Narxini aytaman', 'language' => 'uz', 'ask_phone_button' => false, 'stage' => 'need',
                    'customer' => ['first_name' => '', 'last_name' => '', 'phone' => '', 'city' => '', 'company' => ''], 'business_type' => '', 'software' => '',
                    'items' => [], 'summary' => '', 'confirmed' => false, 'unknown_question' => '', 'cancelled' => false, 'follow_up_agreed' => false]),
                    'model' => $model, 'input_tokens' => 1, 'output_tokens' => 1];
            }
        });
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
        $this->update(['update_id' => $id + ($key === 'message' ? 0 : 5000), $key => $message + ['message_id' => $id, 'date' => now()->getTimestamp(),
            'chat' => ['id' => $from, 'type' => 'private'], 'from' => ['id' => $from, 'first_name' => 'Ali']]]);
    }

    private function premium(int $id, array $message, int $from = 7001, string $key = 'business_message'): void
    {
        TelegramBusinessConnection::firstOrCreate(['connection_id' => 'bc1'], ['user_id' => '9000', 'user_chat_id' => '9000', 'name' => 'Aziz', 'is_enabled' => true, 'can_reply' => true]);
        $this->update(['update_id' => $id + ($key === 'business_message' ? 1000 : 6000), $key => $message + ['message_id' => $id, 'date' => now()->getTimestamp(),
            'business_connection_id' => 'bc1', 'chat' => ['id' => $from, 'type' => 'private'], 'from' => ['id' => $from, 'first_name' => 'Ali']]]);
    }

    private function voice(string $file = 'VOICE1'): array
    {
        return ['voice' => ['file_id' => $file, 'file_unique_id' => 'U'.$file, 'duration' => 7, 'mime_type' => 'audio/ogg']];
    }

    private function hits(string $part): int
    {
        return Http::recorded(fn (Request $r) => str_contains($r->url(), $part))->count();
    }

    private function sawTranscript(): bool
    {
        return collect($this->calls)->contains(fn (string $data) => str_contains($data, 'Zebra printer narxi qancha'));
    }

    // ------------------------------------------------------------------ open conflicts (these fail)

    /**
     * Voice reading × the turn of another update. While the voice is at the transcriber (seconds), a turn started by
     * another webhook (the customer typed right after the voice) or by the tick sees the entry without text, tells
     * Claude "[voice message — forwarded to the manager]" and sets sales_state.handled past it. The transcript then
     * lands on a message that is already "handled": never answered, and never forwarded either.
     */
    public function test_conflict_a_turn_running_during_the_transcription_swallows_the_voice(): void
    {
        $this->during = fn () => app(SalesAssistant::class)->handle(ChatConversation::sole());

        $this->bot(1, $this->voice());

        $this->assertSame('Zebra printer narxi qancha', ChatConversation::sole()->messages[0]['content'] ?? null, 'the transcript is stored');
        // The reader holds the assistant's lock: the turn started meanwhile does not run before the text is there.
        $this->assertTrue($this->sawTranscript());
        $this->assertTrue($this->sawTranscript() || $this->hits('/forwardMessage') > 0,
            'The voice was neither answered from its text nor forwarded to the sales chat, although Claude told the customer it was forwarded.');
    }

    /** The same from the tick, in a Premium-account chat whose wait is over (the assistant is already talking there). */
    public function test_conflict_the_tick_during_the_transcription_swallows_a_premium_voice(): void
    {
        $this->premium(1, ['text' => 'Salom']);   // waits for the manager
        $this->travel(SalesAssistantSetting::current()->wait_minutes + 1)->minutes();
        Artisan::call('sales:assistant-tick');    // the assistant answers: from now on it answers at once
        $this->assertCount(1, $this->calls);

        $this->during = fn () => Artisan::call('sales:assistant-tick');
        $this->premium(2, $this->voice());

        $this->assertSame('Zebra printer narxi qancha', collect(ChatConversation::sole()->messages)->firstWhere('message_id', 2)['content'] ?? null);
        $this->assertTrue($this->sawTranscript(), 'The Premium-chat voice was transcribed (paid) but no turn ever saw its text.');
    }

    /**
     * Voice reading × off-hours "silent" mode. Before the change every bot-chat voice reached the sales chat. Now a
     * read voice is not forwarded, and in silent mode nobody answers it: it only waits in the admin panel.
     */
    public function test_conflict_a_read_voice_is_not_forwarded_when_the_assistant_stays_silent_off_hours(): void
    {
        SalesAssistantSetting::current()->update(['work_start' => '00:00', 'work_end' => '00:00', 'off_hours_mode' => 'silent']);

        $this->bot(1, $this->voice());

        $this->assertSame([], $this->calls, 'silent mode: no Claude turn');
        $this->assertSame(1, $this->hits('/forwardMessage'), 'Nobody answers this voice: it must still reach the sales chat (it was transcribed and paid for instead).');
    }

    /** Voice reading × "unknown beginning": the session is left to the managers, the voice is read but not forwarded. */
    public function test_conflict_a_read_voice_is_not_forwarded_when_the_beginning_is_unknown(): void
    {
        $this->bot(10, ['text' => 'Salom']);
        $calls = count($this->calls);
        // A reply to message 3, from before our records (the first recorded ID in this chat is 10).
        $this->bot(11, $this->voice() + ['reply_to_message' => ['message_id' => 3]]);

        $this->assertCount($calls, $this->calls, 'unknown beginning: the assistant is silent');
        $this->assertNotEmpty(ChatConversation::sole()->sales_state['context_unknown'] ?? null);
        $this->assertSame(1, $this->hits('/forwardMessage'), 'The assistant left the chat to the managers, but the voice was not forwarded to them.');
    }

    /** Voice reading × a failed Claude turn: failed turns are never retried (handled), and the voice was not forwarded. */
    public function test_conflict_a_read_voice_is_lost_for_the_sales_chat_when_claude_fails(): void
    {
        $this->claudeFails = true;

        $this->bot(1, $this->voice());

        $this->assertCount(1, $this->calls);
        $this->assertSame(1, (int) (ChatConversation::sole()->sales_state['handled'] ?? 0), 'the failed turn is not retried');
        $this->assertSame(1, $this->hits('/forwardMessage'), 'No answer and no retry: the voice must reach the sales chat.');
    }

    /**
     * Voice reading × edits in a Premium-account chat. The bot chat keeps the transcript when the caption is edited
     * (ChatConversation::applyEdit); TelegramRecorder::store rebuilds the entry and drops `content` + `transcribed`.
     */
    public function test_conflict_editing_the_caption_of_a_premium_voice_drops_its_transcript(): void
    {
        SalesAssistantSetting::current()->update(['work_start' => '00:00', 'work_end' => '00:00', 'off_hours_mode' => 'ai']); // answered at once
        $this->premium(1, $this->voice());
        $this->assertTrue($this->sawTranscript());

        $this->premium(1, $this->voice() + ['caption' => 'narx kerak', 'edit_date' => now()->getTimestamp()], key: 'edited_business_message');

        $entry = collect(ChatConversation::sole()->messages)->firstWhere('message_id', 1);
        $this->assertSame('narx kerak', $entry['caption'] ?? null);
        $this->assertSame(['Zebra printer narxi qancha', true], [$entry['content'] ?? null, $entry['transcribed'] ?? null],
            'The transcript the assistant already answered is gone: the next turn shows Claude "[voice message — forwarded to the manager]".');
    }

    /**
     * Voice reading × the old bot flow. TELEGRAM_VOICE_MODE=transcribe is the switch of the new feature, but the old
     * branch (people the assistant does not talk to: employees, or bot_mode off) forwards voice only when the mode is
     * NOT transcribe. In record-only mode their voice is then neither read nor forwarded.
     */
    public function test_conflict_turning_voice_reading_on_stops_forwarding_voice_the_assistant_does_not_take(): void
    {
        TelegramUser::fromTelegram(['id' => 7005, 'first_name' => 'Xodim'], 'bot')->forceFill(['contact_type' => TelegramUser::TYPE_EMPLOYEE])->save();

        config(['services.telegram.voice' => 'forward']);
        $this->bot(1, $this->voice('E1'), 7005);
        $this->assertSame(1, $this->hits('/forwardMessage'), 'forward mode: an employee\'s voice goes to the sales chat');

        config(['services.telegram.voice' => 'transcribe']);
        $this->bot(2, $this->voice('E2'), 7005);
        $this->assertSame(0, $this->hits('neuronai'), 'not read: the assistant does not talk to employees');
        $this->assertSame(2, $this->hits('/forwardMessage'), 'Voice reading on: this voice is now neither read nor forwarded.');
    }

    // ------------------------------------------------------------------ checked and consistent (these pass)

    public function test_the_tick_answers_a_premium_voice_after_the_managers_wait_from_its_text(): void
    {
        $this->premium(1, $this->voice());

        $conversation = ChatConversation::sole();
        $this->assertSame([], $this->calls, 'working hours: the manager gets wait_minutes first');
        $this->assertSame('Zebra printer narxi qancha', $conversation->messages[0]['content']);
        $this->assertTrue($conversation->awaiting_reply, 'a read voice still waits for a reply');

        $this->travel(SalesAssistantSetting::current()->wait_minutes + 1)->minutes();
        Artisan::call('sales:assistant-tick');

        $this->assertTrue($this->sawTranscript());
        $this->assertFalse(ChatConversation::sole()->awaiting_reply);
    }

    public function test_a_voice_the_manager_answers_first_is_not_answered_again(): void
    {
        $this->premium(1, $this->voice());
        $this->update(['update_id' => 2001, 'business_message' => ['message_id' => 2, 'date' => now()->getTimestamp(), 'business_connection_id' => 'bc1',
            'chat' => ['id' => 7001, 'type' => 'private'], 'from' => ['id' => 9000, 'first_name' => 'Aziz'], 'text' => 'Hozir aytaman']]);
        $this->travel(SalesAssistantSetting::current()->wait_minutes + 1)->minutes();
        Artisan::call('sales:assistant-tick');

        $this->assertSame([], $this->calls);
        $this->assertFalse(ChatConversation::sole()->awaiting_reply);
    }

    public function test_bot_and_premium_chats_share_the_customers_hourly_counter_and_one_conversation(): void
    {
        SalesAssistantSetting::current()->update(['work_start' => '00:00', 'work_end' => '00:00', 'off_hours_mode' => 'ai']);
        foreach (range(1, VoiceReader::PER_HOUR - 1) as $i) {
            $this->bot($i, $this->voice('B'.$i));
        }
        $this->premium(1, $this->voice('P1'));   // the tenth
        $this->premium(2, $this->voice('P2'));   // over the limit: only recorded
        $this->bot(50, $this->voice('B50'));     // over the limit: forwarded as before

        $this->assertSame(VoiceReader::PER_HOUR, $this->hits('neuronai'));
        $this->assertSame(VoiceReader::PER_HOUR, $this->hits('/forwardMessage')); // every bot-chat voice, read or not
        $messages = collect(ChatConversation::sole()->messages);
        // Message 1 exists in both chats: each transcript sits on its own chat's entry.
        $this->assertSame(['bot', true], [ChatConversation::sole()->viaOf($messages->firstWhere('file_id', 'B1')), $messages->firstWhere('file_id', 'B1')['transcribed']]);
        $this->assertSame(['assistant', true], [$messages->firstWhere('file_id', 'P1')['via'], $messages->firstWhere('file_id', 'P1')['transcribed']]);
        $this->assertArrayNotHasKey('transcribed', $messages->firstWhere('file_id', 'P2'));
    }

    public function test_a_caption_edit_in_the_bot_chat_keeps_the_transcript_and_starts_no_turn(): void
    {
        $this->bot(1, $this->voice());
        $this->bot(1, $this->voice() + ['caption' => 'narx kerak', 'edit_date' => now()->getTimestamp()], key: 'edited_message');

        $entry = ChatConversation::sole()->messages[0];
        $this->assertSame(['Zebra printer narxi qancha', true, 'narx kerak', true], [$entry['content'], $entry['transcribed'], $entry['caption'], $entry['edited']]);
        $this->assertCount(1, $this->calls);
    }

    public function test_a_premium_voice_is_not_read_when_the_assistant_is_off_for_premium_chats(): void
    {
        SalesAssistantSetting::current()->update(['business_mode' => 'off']);
        $this->premium(1, $this->voice());

        $this->assertSame(0, $this->hits('neuronai'));
        $this->assertArrayNotHasKey('content', ChatConversation::sole()->messages[0]);
    }

    public function test_marked_answered_stays_answered_when_the_transcript_is_stored(): void
    {
        $this->during = fn () => ChatConversation::sole()->markHandled();
        $this->premium(1, $this->voice());

        $conversation = ChatConversation::sole();
        $this->assertSame('Zebra printer narxi qancha', $conversation->messages[0]['content']);
        $this->assertFalse($conversation->awaiting_reply);
        $this->travel(SalesAssistantSetting::current()->wait_minutes + 1)->minutes();
        Artisan::call('sales:assistant-tick');
        $this->assertSame([], $this->calls);
    }
}
