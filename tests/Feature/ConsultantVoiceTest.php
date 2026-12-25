<?php

namespace Tests\Feature;

use App\Models\AiShadowDraft;
use App\Models\ChatConversation;
use App\Models\CompanyInfo;
use App\Models\SalesAssistantSetting;
use App\Models\TelegramBusinessConnection;
use App\Models\TelegramUser;
use App\Models\User;
use App\Services\Ai\SpeechSynthesizer;
use App\Services\SalesAssistant\ConsultantDesk;
use App\Services\SalesAssistant\SalesAssistant;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** "Send as voice" on the consultant's card: the same words read aloud by NeuronAI (faked), instead of the text. */
class ConsultantVoiceTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<array> calls to Telegram and NeuronAI, in order */
    private array $sent = [];

    private int $ttsStatus = 200;

    private bool $voiceAccepted = true;

    private int $id = 100;

    /** Runs while NeuronAI makes the voice. */
    private ?Closure $during = null;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.telegram.bot_token' => '123:abc', 'services.telegram.webhook_secret' => 's', 'services.telegram.chat_id' => '-100555',
            'services.telegram.consultant_id' => '5001', 'services.neuronai.key' => 'nk-secret', 'services.neuronai.url' => 'https://neuron.test/api/v1']);
        SalesAssistantSetting::current()->update(['bot_mode' => 'on', 'business_mode' => 'on']);
        TelegramUser::create(['telegram_id' => '5001', 'name' => 'Kamola', 'locale' => 'en', 'bot_chat_at' => now()]);
        TelegramUser::create(['telegram_id' => '7001', 'name' => 'Ali', 'contact_type' => 'client', 'locale' => 'ru']);
        Carbon::setTestNow(Carbon::parse('2026-12-23 10:00', 'Asia/Tashkent'));
        Http::fake(function ($request) {
            $data = $request->isMultipart() ? collect($request->data())->pluck('contents', 'name')->all() : $request->data();
            $method = basename($request->url());
            $this->sent[] = ['method' => $method, 'key' => $request->header('Idempotency-Key')[0] ?? null] + $data;
            if ($method === 'synthesize') {
                $this->during && ($this->during)();

                return $this->ttsStatus === 200 ? Http::response($this->ogg(), 200, ['Content-Type' => 'audio/ogg'])
                    : Http::response(['error' => ['code' => 'insufficient_balance', 'message' => 'No credits for nk-secret']], $this->ttsStatus);
            }
            if ($method === 'sendVoice' && ! $this->voiceAccepted) {
                return Http::response(['ok' => false, 'description' => 'Bad Request: VOICE_MESSAGES_FORBIDDEN'], 400);
            }

            return Http::response(['ok' => true, 'result' => ['message_id' => 9000 + count($this->sent)] + ($method === 'sendVoice' ? ['voice' => ['file_id' => 'VOICE1']] : [])]);
        });
    }

    private function ogg(): string
    {
        $page = fn (int $granule, string $body) => 'OggS'."\0\0".pack('P', $granule).pack('V', 1).pack('V', 0).pack('V', 0).chr(1).chr(strlen($body)).$body;

        return $page(0, 'OpusHead'.str_repeat("\0", 11)).$page(96000, str_repeat('a', 200));
    }

    private function draft(string $text = 'Цена 120 000 сум', array $message = [], array $context = []): AiShadowDraft
    {
        $c = ChatConversation::create(['uuid' => 'c1', 'channel' => 'telegram', 'external_id' => '7001', 'locale' => 'ru',
            'messages' => [$message + ['role' => 'user', 'content' => 'Сколько стоит?', 'message_id' => 5, 'at' => now()->toIso8601String()]]]);
        $draft = AiShadowDraft::create(['chat_conversation_id' => $c->id, 'draft' => $text, 'status' => 'pending', 'context' => $context + ['asked' => 'Сколько стоит?', 'language' => 'ru']]);
        app(ConsultantDesk::class)->present($draft);

        return $draft->refresh();
    }

    private function press(string $action, AiShadowDraft $draft): void
    {
        $this->postJson('/telegram/webhook', ['update_id' => ++$this->id, 'callback_query' => ['id' => 'q'.$this->id, 'data' => "cd:{$draft->id}:{$action}", 'from' => ['id' => 5001]]],
            ['X-Telegram-Bot-Api-Secret-Token' => 's'])->assertOk();
    }

    private function calls(string $method, ?string $chat = null): array
    {
        return array_values(array_filter($this->sent, fn ($m) => $m['method'] === $method && ($chat === null || (string) ($m['chat_id'] ?? '') === $chat)));
    }

    private function buttons(): string
    {
        return json_encode($this->calls('sendMessage', '5001')[0]['reply_markup']);
    }

    public function test_the_card_offers_voice_and_the_client_gets_only_the_rustam_voice(): void
    {
        $draft = $this->draft("Цена 120 000 сум 👍\nhttps://mylabel.uz/x");
        $this->assertStringContainsString("cd:{$draft->id}:voice", $this->buttons());
        $this->assertSame([], $this->calls('synthesize'), 'nothing is paid before the press');

        $this->press('voice', $draft);

        $tts = $this->calls('synthesize')[0];
        $this->assertSame(['Цена 120 000 сум', 'rustam', 'ru', 'opus'], [$tts['text'], $tts['voice_id'], $tts['language'], $tts['format']]);
        $this->assertNotEmpty($tts['key']);
        $this->assertSame([], $this->calls('sendMessage', '7001'), 'no text beside the voice');
        $this->assertCount(1, $voices = $this->calls('sendVoice', '7001'));
        $this->assertSame($this->ogg(), $voices[0]['voice']);
        $this->assertSame('https://mylabel.uz/x', $voices[0]['caption'], 'a link cannot be heard');

        $c = ChatConversation::firstWhere('uuid', 'c1');
        $this->assertCount(2, $c->messages);
        $this->assertSame(['VOICE1', $draft->draft], [$c->messages[1]['voice']['file_id'], $c->messages[1]['content']]);
        $this->assertFalse((bool) $c->awaiting_reply);
        $this->assertSame('sent', $draft->refresh()->status);
        $this->assertStringContainsString('voice message', last($this->calls('sendMessage', '5001'))['text']);

        $this->press('voice', $draft); // again: nothing more is paid or sent
        $this->assertCount(1, $this->calls('synthesize'));
        $this->actingAs(User::factory()->create(['is_admin' => true]))->get(route('admin.chat-conversations.show', $c))->assertOk()
            ->assertSee('Sent as a voice message')->assertSee(route('admin.telegram.media', 'VOICE1'));
    }

    public function test_a_voice_message_is_offered_a_voice_answer_first(): void
    {
        $draft = $this->draft(message: ['type' => 'voice', 'file_id' => 'IN1', 'transcribed' => true]);
        $card = $this->calls('sendMessage', '5001')[0];
        $this->assertStringContainsString('Answer with a voice message too?', $card['text']);
        $this->assertSame("cd:{$draft->id}:voice", $card['reply_markup']['inline_keyboard'][0][0]['callback_data']);

        $draft->conversation->update(['messages' => [['role' => 'user', 'content' => 'Сколько стоит?', 'at' => now()->toIso8601String()]]]);
        $next = AiShadowDraft::create(['chat_conversation_id' => $draft->chat_conversation_id, 'draft' => 'Да', 'status' => 'pending', 'context' => ['asked' => 'Сколько стоит?']]);
        app(ConsultantDesk::class)->present($next);
        $card = last($this->calls('sendMessage', '5001'));
        $this->assertStringNotContainsString('Answer with a voice message too?', $card['text']);
        $this->assertSame("cd:{$next->id}:send", $card['reply_markup']['inline_keyboard'][0][0]['callback_data']);
    }

    public function test_when_the_voice_cannot_be_made_nothing_is_sent_and_the_draft_waits(): void
    {
        $draft = $this->draft();
        $this->ttsStatus = 402;
        $this->press('voice', $draft);

        $this->assertSame([], $this->calls('sendMessage', '7001'));
        $this->assertSame('pending', $draft->refresh()->status);
        $this->assertStringContainsString('nothing was sent', last($this->calls('sendMessage', '5001'))['text']);
        $alert = json_encode($this->calls('sendMessage', '-100555'));
        $this->assertStringContainsString('insufficient_balance', $alert);
        $this->assertStringNotContainsString('nk-secret', $alert);

        $this->press('send', $draft);
        $this->assertCount(1, $this->calls('sendMessage', '7001'));
    }

    public function test_a_client_who_takes_no_voice_messages_gets_nothing_until_the_text_is_sent(): void
    {
        $draft = $this->draft();
        $this->voiceAccepted = false;
        $this->press('voice', $draft);

        $this->assertSame([], $this->calls('sendMessage', '7001'));
        $this->assertSame('pending', $draft->refresh()->status);
        $this->assertStringContainsString('did not deliver the voice', last($this->calls('sendMessage', '5001'))['text']);

        $this->press('send', $draft);
        $this->assertCount(1, $this->calls('sendMessage', '7001'));
    }

    public function test_a_newer_message_is_shown_before_a_voice_is_paid_for(): void
    {
        $draft = $this->draft();
        $c = $draft->conversation;
        $c->update(['messages' => [...$c->messages, ['role' => 'user', 'content' => 'Уже не нужен', 'at' => now()->toIso8601String()]]]);
        $this->press('voice', $draft);
        $this->assertSame([], $this->calls('synthesize'));
        $this->assertStringContainsString('Уже не нужен', last($this->calls('sendMessage', '5001'))['text']);

        $this->press('voice', $draft);
        $this->assertCount(1, $this->calls('sendVoice', '7001'));
    }

    public function test_a_premium_chat_gets_the_voice_from_the_account_and_its_echo_is_not_recorded(): void
    {
        TelegramBusinessConnection::create(['connection_id' => 'bc1', 'user_id' => '9000', 'user_chat_id' => '9000', 'name' => 'O', 'is_enabled' => true, 'can_reply' => true]);
        $draft = $this->draft(message: ['via' => 'assistant', 'connection' => 'bc1']);
        $this->press('voice', $draft);
        $this->assertSame('bc1', $this->calls('sendVoice', '7001')[0]['business_connection_id']);

        $c = ChatConversation::firstWhere('uuid', 'c1');
        $this->postJson('/telegram/webhook', ['update_id' => ++$this->id, 'business_message' => ['voice' => ['file_id' => 'VOICE1', 'duration' => 2], 'message_id' => $c->messages[1]['message_id'],
            'date' => now()->getTimestamp(), 'business_connection_id' => 'bc1', 'chat' => ['id' => 7001, 'type' => 'private'], 'from' => ['id' => 9000, 'first_name' => 'O'],
            'sender_business_bot' => ['id' => 1, 'is_bot' => true]]], ['X-Telegram-Bot-Api-Secret-Token' => 's'])->assertOk();
        $this->assertCount(2, $c->refresh()->messages);
    }

    public function test_a_draft_decided_while_the_voice_is_made_is_not_sent_again(): void
    {
        $draft = $this->draft();
        $this->during = fn () => $this->press('send', $draft);
        $this->press('voice', $draft);
        $this->assertCount(1, $this->calls('sendMessage', '7001'));
        $this->assertSame([], $this->calls('sendVoice'));
        $this->assertStringContainsString('out of date', last($this->calls('sendMessage', '5001'))['text']);
    }

    public function test_correct_pressed_while_the_voice_is_made_stops_it(): void
    {
        $draft = $this->draft();
        $this->during = fn () => $this->press('fix', $draft);
        $this->press('voice', $draft);
        $this->assertSame([], $this->calls('sendMessage', '7001'));
        $this->assertSame('pending', $draft->refresh()->status);

        $this->during = null; // pressed again on purpose
        $this->press('voice', $draft);
        $this->assertCount(1, $this->calls('sendVoice', '7001'));
    }

    public function test_sizes_and_links_are_said_the_way_people_say_them(): void
    {
        foreach ([
            ['Этикетки 58*40 мм, 100 x 150', 'ru', 'Этикетки 58 на 40 мм, 100 на 150'],
            ['Yorliq 58х40 mm, o‘lchami 2×3 m', 'uz', 'Yorliq 58 ga 40 mm, o‘lchami 2 ga 3 m'],
            ['**Labels:** 58x40 mm', 'en', 'Labels: 58 by 40 mm'],
            ['Сайт (https://mylabel.uz) открыт', 'ru', 'Сайт открыт'],
            ['Смотрите https://mylabel.uz. Цена 5', 'ru', 'Смотрите. Цена 5'],
            ['https://t.me/x,цена 10', 'ru', ',цена 10'],
            ['Цена 120.000/шт с НДС, 25.12/26.12', 'ru', 'Цена 120.000/шт с НДС, 25.12/26.12'],
            ['https://yandex.uz/maps/?ll=69.24,41.31&z=16 kiring', 'uz', 'kiring'],
            ['Сайт mylabel.uz, товар mylabel.uz/shop ⏰', 'ru', 'Сайт mylabel.uz, товар'],
        ] as [$text, $language, $said]) {
            $this->assertSame($said, SpeechSynthesizer::spoken($text, $language));
        }
        $this->assertSame([], SpeechSynthesizer::caption('Цена 120.000/шт'));
        $this->assertSame(['caption' => 'https://yandex.uz/maps/?ll=69.24,41.31&z=16'], SpeechSynthesizer::caption('Мы тут (https://yandex.uz/maps/?ll=69.24,41.31&z=16).'));
        $this->assertSame(['caption' => 'https://ru.wikipedia.org/wiki/A_(B)'], SpeechSynthesizer::caption('https://ru.wikipedia.org/wiki/A_(B)'));
    }

    public function test_uzbek_is_the_language_when_it_is_not_known(): void
    {
        $draft = $this->draft('58*40');
        $draft->update(['context' => ['asked' => 'Сколько стоит?']]);
        $this->press('voice', $draft);
        $this->assertSame(['uz', '58 ga 40'], [$this->calls('synthesize')[0]['language'], $this->calls('synthesize')[0]['text']]);
        $this->assertStringContainsString('write in Uzbek (Latin)', SalesAssistant::CONTRACT);
    }

    public function test_a_customer_who_asks_where_we_are_gets_a_map_pin_after_the_answer(): void
    {
        CompanyInfo::instance()->update(['map_embed' => '41.311081, 69.240562']);
        $draft = $this->draft('Мы на улице Навои', ['via' => 'assistant', 'connection' => 'bc1'], ['location' => true]);
        TelegramBusinessConnection::create(['connection_id' => 'bc1', 'user_id' => '9000', 'user_chat_id' => '9000', 'name' => 'O', 'is_enabled' => true, 'can_reply' => true]);
        $this->assertStringContainsString('map pin of our office', $this->calls('sendMessage', '5001')[0]['text']);

        $this->press('send', $draft);

        $pin = $this->calls('sendLocation', '7001')[0];
        $this->assertSame([41.311081, 69.240562, 'bc1'], [$pin['latitude'], $pin['longitude'], $pin['business_connection_id']]);
        $c = ChatConversation::firstWhere('uuid', 'c1');
        $this->assertCount(2, $c->messages);
        $this->assertSame($c->messages[1]['message_id'], $pin['reply_parameters']['message_id']);

        // Telegram's echo of the pin is not recorded as another message.
        $this->postJson('/telegram/webhook', ['update_id' => ++$this->id, 'business_message' => ['location' => ['latitude' => 41.3, 'longitude' => 69.2], 'message_id' => $c->messages[1]['location']['message_id'],
            'date' => now()->getTimestamp(), 'business_connection_id' => 'bc1', 'chat' => ['id' => 7001, 'type' => 'private'], 'from' => ['id' => 9000, 'first_name' => 'O'],
            'sender_business_bot' => ['id' => 1, 'is_bot' => true]]], ['X-Telegram-Bot-Api-Secret-Token' => 's'])->assertOk();
        $this->assertCount(2, $c->refresh()->messages);
        $this->actingAs(User::factory()->create(['is_admin' => true]))->get(route('admin.chat-conversations.show', $c))->assertOk()->assertSee('Map pin of our office sent');
    }

    public function test_no_pin_without_a_map_and_a_refused_pin_is_told_to_the_consultant(): void
    {
        $draft = $this->draft(context: ['location' => true]); // the map was removed after the draft was made
        $this->press('send', $draft);
        $this->assertCount(1, $this->calls('sendMessage', '7001'));
        $this->assertSame([], $this->calls('sendLocation'));
        $this->assertStringContainsString('did not deliver the map pin', last($this->calls('sendMessage', '5001'))['text']);
    }

    public function test_no_voice_button_without_a_key_or_for_a_long_answer(): void
    {
        $speech = app(SpeechSynthesizer::class);
        $this->assertFalse($speech->canSpeak(str_repeat('а', SpeechSynthesizer::MAX_CHARS + 1)));
        $this->assertFalse($speech->canSpeak('👍 https://mylabel.uz'));
        $this->assertSame('(laughter) Да', SpeechSynthesizer::spoken('- [laughter] Да'));

        config(['services.neuronai.key' => null]);
        $this->draft();
        $this->assertStringNotContainsString(':voice', $this->buttons());
    }
}
