<?php

namespace Tests\Feature;

use App\Models\ChatConversation;
use App\Models\InvoiceParserSetting;
use App\Models\SalesAssistantSetting;
use App\Models\TelegramBusinessConnection;
use App\Models\TelegramChat;
use App\Models\TelegramUser;
use App\Models\VoiceTranscription;
use App\Services\SalesAssistant\SalesAssistantAi;
use App\Services\SalesAssistant\VoiceReader;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\ApprovesInstantly;
use Tests\TestCase;

/**
 * The sales assistant reads customers' voice notes (TELEGRAM_VOICE_MODE=transcribe, NeuronAI) and answers the text —
 * every customer, bot chat and Premium-account chats; what cannot be read is forwarded to the sales chat as before.
 */
class SalesAssistantVoiceTest extends TestCase
{
    use ApprovesInstantly, RefreshDatabase;

    private const SECRET = 'test-secret';

    public array $calls = [];

    private string $audio;

    private array $neuron;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.telegram.bot_token' => '123:abc', 'services.telegram.webhook_secret' => self::SECRET, 'services.telegram.chat_id' => '-100555',
            'services.telegram.replies' => false, 'services.anthropic.key' => 'sk-ant-test', 'services.telegram.voice' => 'transcribe',
            'services.neuronai.key' => 'nai_test_key_123', 'services.neuronai.url' => 'https://my.neuronai.uz/api/v1', 'services.groq.voice_daily_limit' => 300, 'services.groq.voice_daily_seconds' => 7200]);
        InvoiceParserSetting::current()->update(['source_chat_id' => '-1003333333333']);
        SalesAssistantSetting::current()->update(['bot_mode' => 'on', 'business_mode' => 'on']);

        $this->audio = self::ogg(7);
        $this->neuron = ['data' => ['text' => 'Zebra printer narxi qancha', 'language' => 'uz', 'duration_seconds' => 7.0, 'cost' => 7, 'balance' => 100], 'request_id' => 'r1'];
        Http::fake([
            'my.neuronai.uz/*' => fn () => Http::response($this->neuron),
            'api.telegram.org/file/*' => fn () => Http::response($this->audio, 200, ['Content-Type' => 'audio/ogg']),
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['file_path' => 'voice/file_1.oga', 'message_id' => 900]]),
        ]);

        $test = $this;
        $this->app->instance(SalesAssistantAi::class, new class($test) extends SalesAssistantAi
        {
            public function __construct(private SalesAssistantVoiceTest $test) {}

            public function turn(string $apiKey, string $model, string $system, string $data, array $images, array $schema): array
            {
                $this->test->calls[] = $data;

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

    private function bot(int $id, array $message, int $from = 7001): void
    {
        $this->postJson('/telegram/webhook', ['update_id' => $id, 'message' => $message + ['message_id' => $id, 'date' => now()->getTimestamp(),
            'chat' => ['id' => $from, 'type' => 'private'], 'from' => ['id' => $from, 'first_name' => 'Ali']]],
            ['X-Telegram-Bot-Api-Secret-Token' => self::SECRET])->assertOk();
    }

    private function hits(string $part): int
    {
        return Http::recorded(fn (Request $r) => str_contains($r->url(), $part))->count();
    }

    public function test_a_voice_note_in_the_bot_chat_is_read_and_answered(): void
    {
        $this->bot(1, ['voice' => ['file_id' => 'VOICE1', 'file_unique_id' => 'U1', 'duration' => 7, 'mime_type' => 'audio/ogg']]);

        $this->assertSame(1, $this->hits('neuronai'));
        $this->assertSame(1, $this->hits('/forwardMessage'), 'every bot-chat voice also goes to the sales chat');

        $messages = ChatConversation::sole()->messages;
        $this->assertSame(['voice', 'VOICE1', 'Zebra printer narxi qancha', true], [$messages[0]['type'], $messages[0]['file_id'], $messages[0]['content'], $messages[0]['transcribed']]);
        $this->assertArrayNotHasKey('aside', $messages[0]);
        $this->assertSame(['assistant', 'Narxini aytaman'], [$messages[1]['role'], $messages[1]['content']]);

        // Claude gets the text, marked as heard by a machine.
        $this->assertCount(1, $this->calls);
        $this->assertStringContainsString('[voice message, transcribed automatically', $this->calls[0]);
        $this->assertStringContainsString('Zebra printer narxi qancha', $this->calls[0]);
        $this->assertStringNotContainsString('forwarded to the manager', $this->calls[0]);

        $saved = VoiceTranscription::sole();
        $this->assertSame(['VOICE1', 'U1', '7001', 1, 'bot', 'neuronai', 'ok'], [$saved->file_id, $saved->file_unique_id, $saved->telegram_id, $saved->message_id, $saved->source, $saved->provider, $saved->status]);
    }

    public function test_a_voice_note_in_a_premium_account_chat_is_read(): void
    {
        TelegramBusinessConnection::create(['connection_id' => 'bc1', 'user_id' => '9000', 'user_chat_id' => '9000', 'name' => 'Aziz', 'is_enabled' => true, 'can_reply' => true]);

        $this->postJson('/telegram/webhook', ['update_id' => 5, 'business_message' => ['message_id' => 5, 'date' => now()->getTimestamp(), 'business_connection_id' => 'bc1',
            'chat' => ['id' => 7002, 'type' => 'private'], 'from' => ['id' => 7002, 'first_name' => 'Vali'], 'voice' => ['file_id' => 'VOICE2', 'duration' => 7]]],
            ['X-Telegram-Bot-Api-Secret-Token' => self::SECRET])->assertOk();

        $first = ChatConversation::sole()->messages[0];
        $this->assertSame(['Zebra printer narxi qancha', true, 'assistant'], [$first['content'], $first['transcribed'], $first['via']]);
        $this->assertSame('premium', VoiceTranscription::sole()->source);
    }

    /** A voice note in a recorded group: nobody is answered; the text is kept with the group and the sender. */
    public function test_a_voice_note_in_a_group_is_read_and_kept_with_the_chat_and_the_sender(): void
    {
        $group = fn (int $id, array $message, int $chat = -1009001) => $this->postJson('/telegram/webhook', ['update_id' => $id, 'message' => $message + ['message_id' => $id, 'date' => now()->getTimestamp(),
            'chat' => ['id' => $chat, 'type' => 'supergroup', 'title' => 'Dealers'], 'from' => ['id' => 5555, 'first_name' => 'Dealer']]],
            ['X-Telegram-Bot-Api-Secret-Token' => self::SECRET])->assertOk();

        // A group nobody gave a type (anyone can add the bot to their own group) is recorded but not transcribed.
        $group(99, ['voice' => ['file_id' => 'GV0', 'duration' => 7]]);
        $this->assertSame(0, $this->hits('neuronai'));
        ChatConversation::query()->delete();
        TelegramChat::where('chat_id', '-1009001')->update(['group_type' => 'partner']);

        $group(1, ['voice' => ['file_id' => 'GV1', 'file_unique_id' => 'GU1', 'duration' => 7]]);

        $entry = ChatConversation::where('channel', 'group')->sole()->messages[0];
        $this->assertSame(['member', '5555', 'Zebra printer narxi qancha', true], [$entry['role'], $entry['sender_id'], $entry['content'], $entry['transcribed']]);
        $saved = VoiceTranscription::sole();
        $this->assertSame(['GV1', '-1009001', '5555', 'group', 'ok'], [$saved->file_id, $saved->chat_id, $saved->telegram_id, $saved->source, $saved->status]);
        $this->assertSame([], $this->calls, 'nobody is answered in a group');
        $this->assertSame(0, $this->hits('/sendMessage') + $this->hits('/forwardMessage'));

        // A group whose recording is off, the sales chat itself and forward mode: nothing is transcribed.
        TelegramChat::create(['chat_id' => '-1009002', 'type' => 'supergroup', 'title' => 'Muted', 'is_recorded' => false]);
        $group(2, ['voice' => ['file_id' => 'GV2', 'duration' => 7]], -1009002);
        $group(3, ['voice' => ['file_id' => 'GV3', 'duration' => 7]], -100555);
        config(['services.telegram.voice' => 'forward']);
        $group(4, ['voice' => ['file_id' => 'GV4', 'duration' => 7]]);
        $this->assertSame(1, $this->hits('neuronai'));
    }

    public function test_what_cannot_be_read_is_forwarded_as_before(): void
    {
        // Forward mode: nothing is transcribed.
        config(['services.telegram.voice' => 'forward']);
        $this->bot(1, ['voice' => ['file_id' => 'V1', 'duration' => 7]]);
        $this->assertSame([0, 1], [$this->hits('neuronai'), $this->hits('/forwardMessage')]);
        $this->assertStringContainsString('forwarded to the manager', $this->calls[0]);
        config(['services.telegram.voice' => 'transcribe']);

        // Longer than a minute (stated), an audio file, a file that is not Ogg Opus, a real length over the limit: no paid call.
        $this->bot(2, ['voice' => ['file_id' => 'V2', 'duration' => 300]]);
        $this->bot(3, ['audio' => ['file_id' => 'A3', 'duration' => 5, 'file_name' => 'song.mp3', 'mime_type' => 'audio/mpeg']]);
        $this->audio = 'ID3-not-ogg';
        $this->bot(4, ['voice' => ['file_id' => 'V4', 'duration' => 5]]);
        $this->audio = self::ogg(400);
        $this->bot(5, ['voice' => ['file_id' => 'V5', 'duration' => 5]]);
        $this->assertSame([0, 5], [$this->hits('neuronai'), $this->hits('/forwardMessage')]);
        $this->assertSame(0, VoiceTranscription::count());

        // NeuronAI fails, or hears nothing: forwarded, the attempt is kept.
        $this->audio = self::ogg(7);
        $this->neuron = ['data' => ['text' => '', 'duration_seconds' => 7.0]];
        $this->bot(6, ['voice' => ['file_id' => 'V6', 'duration' => 7]]);
        $this->assertSame([1, 6], [$this->hits('neuronai'), $this->hits('/forwardMessage')]);
        $this->assertSame('empty', VoiceTranscription::sole()->status);
        $this->assertArrayNotHasKey('transcribed', collect(ChatConversation::sole()->messages)->firstWhere('file_id', 'V6'));
    }

    public function test_limits_and_contacts_the_assistant_does_not_answer(): void
    {
        // Ten per customer per hour; the eleventh goes to the sales chat.
        foreach (range(1, VoiceReader::PER_HOUR + 1) as $i) {
            $this->bot($i, ['voice' => ['file_id' => 'V'.$i, 'duration' => 7]]);
        }
        $this->assertSame([VoiceReader::PER_HOUR, VoiceReader::PER_HOUR + 1], [$this->hits('neuronai'), $this->hits('/forwardMessage')]);

        // The daily budget of seconds is shared by everyone.
        config(['services.groq.voice_daily_seconds' => 70]);
        $this->bot(50, ['voice' => ['file_id' => 'W1', 'duration' => 7]], 7050);
        $this->assertSame(VoiceReader::PER_HOUR, $this->hits('neuronai'));

        // A supplier (the assistant does not talk with them) is not transcribed.
        config(['services.groq.voice_daily_seconds' => 7200]);
        TelegramUser::create(['telegram_id' => '7060', 'contact_type' => 'supplier']);
        $this->bot(60, ['voice' => ['file_id' => 'W2', 'duration' => 7]], 7060);
        $this->assertSame(VoiceReader::PER_HOUR, $this->hits('neuronai'));
    }
}
