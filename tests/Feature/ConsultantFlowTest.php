<?php

namespace Tests\Feature;

use App\Models\AiEmployee;
use App\Models\AiShadowDraft;
use App\Models\CatalogClient;
use App\Models\ChatConversation;
use App\Models\Client;
use App\Models\ClientReminder;
use App\Models\ClientRequest;
use App\Models\CompanyInfo;
use App\Models\CompanyLink;
use App\Models\ExpertQuestion;
use App\Models\SalesAssistantSetting;
use App\Models\SalesKnowledge;
use App\Models\TelegramBusinessConnection;
use App\Models\TelegramUser;
use App\Models\User;
use App\Services\Ai\VoiceTranscriber;
use App\Services\AiErrorAlerts;
use App\Services\SalesAssistant\SalesAssistantAi;
use App\Services\Telegram\TelegramApi;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/** Every AI reply goes through the consultant (TELEGRAM_CONSULTANT_ID) in Telegram; Claude and Telegram are faked. */
class ConsultantFlowTest extends TestCase
{
    use RefreshDatabase;

    private const CONSULTANT = 5001;

    /** @var list<string> */
    public array $calls = [];

    public array $answers = [];

    public ?Closure $during = null;

    /** @var list<array> */
    private array $sent = [];

    private bool $reachable = true;

    /** Telegram refuses messages with this text (400). */
    private ?string $refuse = null;

    private int $id = 100;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.telegram.bot_token' => '123:abc', 'services.telegram.webhook_secret' => 's', 'services.telegram.chat_id' => '-100555', 'services.telegram.replies' => false,
            'services.anthropic.key' => 'sk-ant-test', 'services.telegram.consultant_id' => (string) self::CONSULTANT]);
        SalesAssistantSetting::current()->update(['bot_mode' => 'on', 'business_mode' => 'on', 'off_hours_mode' => 'note']);
        TelegramUser::create(['telegram_id' => (string) self::CONSULTANT, 'name' => 'Kamola', 'locale' => 'en', 'bot_chat_at' => now()]);
        Http::fake(function ($request) {
            $this->sent[] = ['method' => basename($request->url())] + $request->data();
            if (! $this->reachable && (string) ($request->data()['chat_id'] ?? '') === (string) self::CONSULTANT) {
                return Http::response(['ok' => false, 'description' => 'Forbidden'], 403);
            }

            if ($this->refuse && str_contains((string) ($request->data()['text'] ?? ''), $this->refuse)) {
                return Http::response(['ok' => false, 'description' => 'Bad Request: message is too long'], 400);
            }

            return Http::response(['ok' => true, 'result' => ['message_id' => 9000 + count($this->sent)]]);
        });
        $this->app->instance(SalesAssistantAi::class, new class($this) extends SalesAssistantAi
        {
            public function __construct(private ConsultantFlowTest $test) {}

            public function turn(string $apiKey, string $model, string $system, string $data, array $images, array $schema): array
            {
                $this->test->calls[] = $data;
                $this->test->during && ($this->test->during)();
                $answer = array_shift($this->test->answers) ?? [];
                if ($answer === 'fail') {
                    throw new RuntimeException('overloaded');
                }

                return ['text' => json_encode($answer + ['reply' => 'Prepared', 'language' => 'ru', 'stage' => 'need', 'summary' => 'Needs labels']), 'model' => $model, 'input_tokens' => 1, 'output_tokens' => 1];
            }
        });
        Carbon::setTestNow(Carbon::parse('2026-12-23 10:00', 'Asia/Tashkent')); // Wednesday
    }

    private function write(string $text, int $from = 7001, array $extra = []): void
    {
        $this->id++;
        $this->postJson('/telegram/webhook', ['update_id' => $this->id, 'message' => $extra + ['text' => $text, 'message_id' => $this->id, 'date' => now()->getTimestamp(),
            'chat' => ['id' => $from, 'type' => 'private'], 'from' => ['id' => $from, 'first_name' => 'Ali']]], ['X-Telegram-Bot-Api-Secret-Token' => 's'])->assertOk();
    }

    private function press(string $action, ?AiShadowDraft $draft = null, int $from = self::CONSULTANT): void
    {
        $draft ??= AiShadowDraft::latest('id')->first();
        $this->postJson('/telegram/webhook', ['update_id' => ++$this->id, 'callback_query' => ['id' => 'q'.$this->id, 'data' => "cd:{$draft->id}:{$action}", 'from' => ['id' => $from]]],
            ['X-Telegram-Bot-Api-Secret-Token' => 's'])->assertOk();
    }

    /** @return list<string> texts sent to a chat */
    private function to(int|string $chat): array
    {
        return array_values(array_map(fn ($m) => $m['text'], array_filter($this->sent, fn ($m) => $m['method'] === 'sendMessage' && (string) $m['chat_id'] === (string) $chat)));
    }

    /** A client we have already talked with. */
    private function known(array $over = []): TelegramUser
    {
        $user = TelegramUser::create($over + ['telegram_id' => '7001', 'name' => 'Ali', 'contact_type' => 'client', 'locale' => 'ru']);
        $c = ChatConversation::create(['uuid' => 'old', 'channel' => 'telegram', 'external_id' => '7001', 'locale' => 'ru', 'messages' => [
            ['role' => 'user', 'content' => 'Сколько стоят этикетки 58x40?', 'at' => '2026-11-01T10:00:00+05:00'],
            ['role' => 'admin', 'content' => 'Этикетки по 12 000 сум за рулон', 'at' => '2026-11-01T10:05:00+05:00']]]);
        ChatConversation::whereKey($c->id)->update(['updated_at' => '2026-11-01 05:05:00', 'last_message_at' => '2026-11-01 05:05:00']);

        return $user;
    }

    public function test_a_known_client_gets_nothing_until_the_consultant_sends_and_the_history_is_used(): void
    {
        $this->known();
        $this->answers = [['reply' => 'Да, есть в наличии', 'consultant_note' => 'Спрашивал в ноябре']];
        $this->write('Этикетки 58x40 ещё есть?');

        $this->assertSame([], $this->to(7001));
        $this->assertStringContainsString('# THIS CUSTOMER ASKED SOMETHING SIMILAR BEFORE', $this->calls[0]);
        $this->assertStringContainsString('"we_answered":"Этикетки по 12 000 сум за рулон"', $this->calls[0]);
        $this->assertStringContainsString('# EARLIER CONVERSATIONS WITH THIS CUSTOMER', $this->calls[0]);
        $card = $this->to(self::CONSULTANT)[0];
        foreach (['Этикетки 58x40 ещё есть?', 'Спрашивал в ноябре', 'Да, есть в наличии'] as $part) {
            $this->assertStringContainsString($part, $card);
        }

        $this->press('send', from: 7001); // the client cannot approve
        $this->assertSame([], $this->to(7001));
        $this->press('send');
        $this->press('send'); // twice: sent once
        $this->assertSame(['Да, есть в наличии'], $this->to(7001));
        $this->assertSame(['sent', 'Kamola'], [AiShadowDraft::sole()->status, AiShadowDraft::sole()->decided_by]);
        $this->assertSame(0, ChatConversation::where('external_id', (string) self::CONSULTANT)->count(), 'the consultant is not a customer');
    }

    public function test_a_new_client_first_asks_for_instructions_then_shows_the_answer(): void
    {
        $this->write('Здравствуйте');
        $this->assertSame([], $this->calls, 'no answer is prepared before the instruction');
        $this->assertSame('instruction', AiShadowDraft::sole()->kind);
        $this->assertStringContainsString('How should I handle', $this->to(self::CONSULTANT)[0]);

        $this->press('client');
        $this->assertSame('client', TelegramUser::where('telegram_id', '7001')->sole()->contact_type);
        $this->answers = [['reply' => 'Добрый день! Чем занимается компания?']];
        $this->write('Это завод напитков, предложи маркировку', self::CONSULTANT);
        $this->assertStringContainsString('Это завод напитков', $this->calls[0]);
        $this->assertSame([], $this->to(7001));
        $this->assertSame(['stale', 'pending'], AiShadowDraft::orderBy('id')->pluck('status')->all());
        $this->press('send');
        $this->assertSame(['Добрый день! Чем занимается компания?'], $this->to(7001));

        // The instruction is remembered for the next message, which is prepared at once.
        $this->write('Производим воду');
        $this->assertStringContainsString('Consultant about this customer (follow it)', $this->calls[1]);
        $this->assertStringContainsString('Это завод напитков', $this->calls[1]);
    }

    public function test_a_supplier_is_left_to_the_managers(): void
    {
        $this->write('Предлагаем бумагу');
        $this->press('supplier');
        $this->assertSame('discarded', AiShadowDraft::sole()->status);
        $this->write('Ответьте');
        $this->assertSame([1, []], [AiShadowDraft::count(), $this->calls]);
    }

    public function test_a_correction_makes_a_new_version_that_must_be_approved_too(): void
    {
        $this->known();
        $this->answers = [['reply' => 'Версия 1', 'unknown_question' => 'Delivery to Nukus?', 'unknown_topic' => 'delivery'], ['reply' => 'Версия 2']];
        $this->write('Доставка в Нукус есть?');
        $this->press('fix');
        $this->write('Да, 3 дня', self::CONSULTANT);

        $this->assertStringContainsString('Да, 3 дня', $this->calls[1]);
        $this->assertStringContainsString('Версия 1', $this->calls[1]);
        $this->assertSame([], $this->to(7001));
        $this->press('send', AiShadowDraft::orderBy('id')->first()); // the old card does nothing
        $this->assertSame([], $this->to(7001));
        $this->press('send');
        $this->assertSame(['Версия 2'], $this->to(7001));
        $this->assertSame('resolved', ClientRequest::sole()->status);
        $this->assertSame(1, SalesKnowledge::where('is_active', false)->where('body', 'like', '%Версия 2%')->count());
    }

    public function test_let_me_check_sent_as_it_is_teaches_nothing(): void
    {
        $this->known();
        $before = SalesKnowledge::count();
        $this->answers = [['reply' => 'Уточню и вернусь', 'unknown_question' => 'Delivery to Nukus?']];
        $this->write('Доставка в Нукус есть?');
        $this->press('send');
        $this->assertSame(['open', $before], [ClientRequest::sole()->status, SalesKnowledge::count()]);
    }

    public function test_text_without_a_card_is_used_only_when_one_client_waits(): void
    {
        $this->write('Салом');
        $this->write('Привет', 7002);
        $this->write('Наш клиент', self::CONSULTANT);
        $this->assertSame([], $this->calls);
        $this->assertStringContainsString('Several customers wait', last($this->to(self::CONSULTANT)));

        $card = AiShadowDraft::orderBy('id')->first();
        $this->write('Наш клиент', self::CONSULTANT, ['reply_to_message' => ['message_id' => (int) $card->card_message_id]]);
        $this->assertCount(1, $this->calls);
        $this->assertSame($card->chat_conversation_id, AiShadowDraft::latest('id')->first()->chat_conversation_id);
    }

    public function test_facts_are_saved_only_when_confirmed_and_never_unlock_special_prices(): void
    {
        $user = $this->known();
        Client::create(['name' => 'Dealer', 'inn' => '301234567', 'price_type' => 'dealer', 'status' => 'active']);
        $this->answers = [['profile' => ['company' => 'Suv Zavod', 'inn' => '', 'city' => 'Ташкент', 'vat_status' => 'payer', 'produces' => 'вода', 'offer' => 'принтер']], ['profile' => ['inn' => '301234567']]];
        $this->write('Мы Suv Zavod, делаем воду, плательщик НДС');
        $this->assertSame(0, Client::where('name', 'Suv Zavod')->count());
        $this->press('facts');
        $company = Client::where('name', 'Suv Zavod')->sole();
        $this->assertSame(['Ташкент', 'payer', 'вода', 'принтер'], [$company->city, $company->vat_status, $company->produces, $company->offer_ideas]);
        $this->assertStringContainsString('"produces":"вода"', $company->forPrompt());
        $this->assertSame('manager', CompanyLink::sole()->linked_by);

        // The INN of a dealer: linked, but its prices need a confirmation in the admin.
        CompanyLink::query()->delete();
        $this->write('Наш ИНН другой');
        $this->press('facts');
        $this->assertSame('ai', CompanyLink::where('telegram_user_id', $user->id)->sole()->linked_by);
    }

    public function test_an_agreed_date_becomes_a_reminder_that_is_approved_on_the_day(): void
    {
        $user = $this->known();
        $this->answers = [['reply' => 'Хорошо, напишу 28-го', 'reminder' => ['action' => 'set', 'date' => '2026-12-28', 'reason' => 'этикетки']], ['reply' => 'Добрый день! Ещё актуально?']];
        $this->write('Подумаю, напишите 28 декабря');
        $r = ClientReminder::sole();
        $this->assertSame('2026-12-28 09:00', $r->due_at->copy()->setTimezone('Asia/Tashkent')->format('Y-m-d H:i'), 'the opening time of that day');
        $this->press('send');

        Carbon::setTestNow(Carbon::parse('2026-12-28 08:59', 'Asia/Tashkent'));
        $this->artisan('sales:assistant-tick');
        $this->assertCount(1, $this->calls);
        Carbon::setTestNow(Carbon::parse('2026-12-28 09:01', 'Asia/Tashkent'));
        $this->artisan('sales:assistant-tick');
        $this->artisan('sales:assistant-tick');
        $this->assertCount(2, $this->calls);
        $this->assertSame('reminder', AiShadowDraft::latest('id')->first()->kind);
        $this->assertCount(1, $this->to(7001), 'nothing before the approval');
        $this->press('send');
        $this->assertSame('Добрый день! Ещё актуально?', last($this->to(7001)));

        // Without a day: the default delay. "Do not write": cancelled.
        $this->answers = [['reminder' => ['action' => 'set', 'date' => '', 'reason' => 'x']], ['reminder' => ['action' => 'cancel', 'date' => '', 'reason' => '']]];
        $this->write('Позже');
        $this->assertTrue(ClientReminder::where('status', 'planned')->sole()->due_at->gt(now()->addDays(13)));
        $this->write('Не пишите больше');
        $this->assertSame(0, ClientReminder::where('telegram_user_id', $user->id)->where('status', 'planned')->count());
    }

    public function test_a_quiet_client_is_never_written_to_and_the_consultant_is_reminded(): void
    {
        $this->known();
        $this->write('Нужны этикетки');
        Carbon::setTestNow(now()->addMinutes(16));
        $this->artisan('sales:assistant-tick');
        $this->artisan('sales:assistant-tick');
        $this->assertCount(2, $this->to(self::CONSULTANT), 'the card and one reminder');
        Carbon::setTestNow(now()->addMinutes(45));
        $this->artisan('sales:assistant-tick');
        $this->artisan('sales:assistant-tick');
        $this->assertCount(1, array_filter($this->to('-100555'), fn ($t) => str_contains($t, 'has not decided')));
        $this->press('send');
        Carbon::setTestNow(now()->addDays(1));
        $this->artisan('sales:assistant-tick');
        $this->assertSame(['Prepared'], $this->to(7001));
    }

    public function test_at_night_the_client_gets_one_note_and_the_card_waits(): void
    {
        $this->known();
        Carbon::setTestNow(Carbon::parse('2026-12-23 22:00', 'Asia/Tashkent'));
        $this->write('Добрый вечер');
        $this->write('Ау');
        $this->assertCount(1, $this->to(7001));
        $this->assertStringContainsString('09:00', $this->to(7001)[0]);
        $this->assertSame(['stale', 'pending'], AiShadowDraft::orderBy('id')->pluck('status')->all());
        $this->assertTrue(ChatConversation::latest('id')->first()->awaiting_reply);
        Carbon::setTestNow(Carbon::parse('2026-12-23 23:30', 'Asia/Tashkent'));
        $this->artisan('sales:assistant-tick');
        $this->assertNull(AiShadowDraft::latest('id')->first()->reminded_at, 'no reminder to the consultant at night');
    }

    public function test_no_consultant_or_an_unreachable_one_means_silence_and_an_alert(): void
    {
        $this->known();
        config(['services.telegram.consultant_id' => '']);
        $this->write('Есть кто?');
        $this->assertSame([[], [], 0], [$this->calls, $this->to(7001), AiShadowDraft::count()]);
        $this->assertNotEmpty($this->to('-100555'));

        config(['services.telegram.consultant_id' => (string) self::CONSULTANT]);
        $this->reachable = false;
        $this->artisan('sales:assistant-tick'); // the waiting message is picked up
        $this->assertNull(AiShadowDraft::sole()->card_sent_at);
        $this->reachable = true;
        $this->write('/start', self::CONSULTANT);
        $this->assertNotNull(AiShadowDraft::sole()->card_sent_at, 'delivered after /start');
    }

    public function test_a_failed_ai_call_still_reaches_the_consultant(): void
    {
        $this->known();
        $this->answers = ['fail'];
        $this->write('Срочно нужен принтер');
        $this->assertStringContainsString('could not prepare', $this->to(self::CONSULTANT)[0]);
        $this->assertStringContainsString('Срочно нужен принтер', $this->to(self::CONSULTANT)[0]);
        $this->artisan('sales:assistant-tick');
        $this->assertCount(1, $this->calls);
    }

    public function test_the_ai_asks_for_the_map_pin_and_it_is_offered_only_when_our_map_is_set(): void
    {
        $this->known();
        $this->answers = [['reply' => 'Навои 1', 'send_location' => true], ['reply' => 'Навои 1', 'send_location' => true]];
        $this->write('Где вы находитесь?');
        $this->assertArrayNotHasKey('location', AiShadowDraft::latest('id')->first()->context);

        $this->assertStringContainsString('no exact map point', last($this->to(self::CONSULTANT)));
        // The centre of the map view is not the office.
        $this->assertNull((new CompanyInfo(['map_embed' => 'https://yandex.uz/maps/?ll=69.3,41.3&z=12']))->officePoint());
        $this->assertSame([41.31, 69.24], (new CompanyInfo(['map_embed' => 'https://yandex.uz/maps/?ll=69.3,41.3&whatshere[point]=69.24,41.31']))->officePoint());

        CompanyInfo::instance()->update(['map_embed' => '41.311081, 69.240562']);
        $this->write('Скиньте локацию');
        $this->assertTrue(AiShadowDraft::latest('id')->first()->context['location']);
        $this->assertStringContainsString('pt=69.240562,41.311081', last($this->to(self::CONSULTANT)));
    }

    public function test_a_premium_chat_goes_the_same_way_and_the_owner_answering_drops_the_card(): void
    {
        TelegramBusinessConnection::create(['connection_id' => 'bc1', 'user_id' => '9000', 'user_chat_id' => '9000', 'name' => 'O', 'is_enabled' => true, 'can_reply' => true]);
        $this->known();
        $premium = fn (string $text, int $from) => $this->postJson('/telegram/webhook', ['update_id' => ++$this->id, 'business_message' => ['text' => $text, 'message_id' => $this->id, 'date' => now()->getTimestamp(),
            'business_connection_id' => 'bc1', 'chat' => ['id' => 7001, 'type' => 'private'], 'from' => ['id' => $from, 'first_name' => 'X']]], ['X-Telegram-Bot-Api-Secret-Token' => 's'])->assertOk();
        $premium('Нужен сканер', 7001);
        $this->assertCount(1, $this->to(self::CONSULTANT), 'at once, without the old wait');
        $premium('Сейчас посмотрю', 9000);
        $this->press('send');
        $this->assertSame([], $this->to(7001));

        $premium('Спасибо, жду', 7001);
        $this->press('send');
        $this->assertSame(['Prepared'], $this->to(7001));
        $this->assertSame('bc1', collect($this->sent)->first(fn ($m) => (string) ($m['chat_id'] ?? '') === '7001')['business_connection_id']);
    }

    public function test_a_message_that_arrives_after_the_card_is_shown_before_an_old_answer_goes_out(): void
    {
        $this->known();
        $this->write('Нужен принтер');
        $c = ChatConversation::latest('id')->first();
        $c->update(['messages' => [...$c->messages, ['role' => 'user', 'content' => 'Уже не нужен', 'at' => now()->toIso8601String()]]]);
        $this->press('send');
        $this->assertSame([], $this->to(7001));
        $this->assertStringContainsString('Уже не нужен', last($this->to(self::CONSULTANT)));
        $this->press('send');
        $this->assertSame(['Prepared'], $this->to(7001));
    }

    public function test_client_text_is_escaped_and_the_card_fits_telegram(): void
    {
        $this->known(['profile_name' => '<b>x']);
        $this->answers = [['reply' => str_repeat('д<', 1750), 'consultant_note' => '<a>']];
        $this->write('<b>'.str_repeat('ё&', 1500));
        $card = $this->to(self::CONSULTANT)[0];
        $this->assertStringNotContainsString('<a>', $card);
        $this->assertStringNotContainsString('<b>ё', $card);
        $this->assertLessThanOrEqual(4096, mb_strlen(html_entity_decode(strip_tags($card))));
        $this->assertStringContainsString(e(str_repeat('д<', 1750)), $card, 'the consultant sees the whole text that will be sent');
    }

    public function test_the_consultant_can_pass_a_question_to_the_experts(): void
    {
        $this->known();
        TelegramUser::create(['telegram_id' => '501', 'name' => 'Expert', 'contact_type' => 'employee', 'employee_role' => 'Service', 'is_employee' => true, 'answers_questions' => true, 'bot_chat_at' => now(), 'locale' => 'en']);
        $this->answers = [['reply' => 'Уточню', 'unknown_question' => 'Which ribbon?', 'expert_department' => 'Service']];
        $this->write('Какой риббон?');
        $this->assertSame([], $this->to(501), 'only when the consultant asks');
        $this->press('expert');
        $this->press('expert');
        $this->assertSame(1, ExpertQuestion::count());
        $this->assertCount(1, $this->to(501));
    }

    public function test_the_correction_can_be_a_voice_message(): void
    {
        $this->known();
        $this->app->instance(VoiceTranscriber::class, new class(app(AiErrorAlerts::class)) extends VoiceTranscriber
        {
            public function transcribe(string $audio, string $filename = 'voice.ogg'): ?array
            {
                return ['text' => 'Скажи что скидка пять процентов', 'seconds' => 3.0];
            }

            public function paid(): bool
            {
                return false;
            }
        });
        $this->write('Есть скидка?');
        $this->press('fix');
        $this->app->instance(TelegramApi::class, new class extends TelegramApi
        {
            public function downloadFile(string $fileId, ?int $maxBytes = null, array $documents = []): ?array
            {
                return ['body' => 'OggS', 'path' => 'voice/x.oga'];
            }
        });
        $this->id++;
        $this->postJson('/telegram/webhook', ['update_id' => $this->id, 'message' => ['voice' => ['file_id' => 'V1', 'duration' => 3], 'message_id' => $this->id, 'date' => now()->getTimestamp(),
            'chat' => ['id' => self::CONSULTANT, 'type' => 'private'], 'from' => ['id' => self::CONSULTANT, 'first_name' => 'K']]], ['X-Telegram-Bot-Api-Secret-Token' => 's'])->assertOk();
        $this->assertStringContainsString('скидка пять процентов', $this->calls[1] ?? '');
        $this->assertSame([], $this->to(7001));
    }

    public function test_the_migration_goes_down_and_up_and_keeps_agreed_offers(): void
    {
        $user = $this->known();
        $migration = require database_path('migrations/2026_12_24_100000_create_consultant_flow_tables.php');
        $migration->down();
        $this->assertFalse(Schema::hasTable('client_reminders'));
        foreach ([['2027-01-05T09:00:00+05:00', []], ['2027-01-09T09:00:00+05:00', []], ['2026-12-01T09:00:00+05:00', ['follow_up_sent' => true]]] as $i => [$at, $more]) {
            DB::table('chat_conversations')->insert(['uuid' => "m$i", 'channel' => 'telegram', 'external_id' => '7001', 'locale' => 'ru', 'messages' => '[]',
                'sales_state' => json_encode(['follow_up_at' => $at, 'summary' => 'Labels'] + $more), 'created_at' => now(), 'updated_at' => now()]);
        }
        $migration->up();
        $r = ClientReminder::sole();
        $this->assertSame([$user->id, '2027-01-09 04:00', 'Labels', 'planned'], [$r->telegram_user_id, $r->due_at->format('Y-m-d H:i'), $r->reason, $r->status]);
    }

    private function alarms(): int
    {
        return count(array_filter($this->to('-100555'), fn ($t) => str_contains($t, 'has not decided')));
    }

    public function test_the_alarms_count_from_the_first_unanswered_message(): void
    {
        $this->known();
        foreach (range(1, 6) as $i) {
            $this->write('Ау '.$i);
            Carbon::setTestNow(now()->addMinutes(14));
            $this->artisan('sales:assistant-tick');
        }
        $this->assertCount(1, array_filter($this->to(self::CONSULTANT), fn ($t) => str_contains($t, 'still waits')));
        $this->assertSame(1, $this->alarms());
        $this->assertStringContainsString("Ау 1\nАу 2", AiShadowDraft::latest('id')->first()->context['asked'], 'everything unanswered is shown');
    }

    public function test_a_new_customer_writing_a_lot_has_one_card_that_is_updated(): void
    {
        foreach (['DS2208 narxi qancha?', 'Allo?', 'Salom'] as $text) {
            $this->write($text);
        }
        $this->assertSame([1, 1], [AiShadowDraft::count(), count($this->to(self::CONSULTANT))]);
        $edit = last(array_filter($this->sent, fn ($m) => $m['method'] === 'editMessageText'));
        $this->assertStringContainsString('DS2208 narxi qancha?', $edit['text']);
        $this->assertStringContainsString('Allo?', $edit['text']);
    }

    public function test_a_handover_keeps_what_the_first_colleague_found(): void
    {
        AiEmployee::where('name', 'Javohir')->update(['status' => 'live']);
        $this->known();
        $this->answers = [['reply' => 'Javohir поможет', 'hand_to' => 'support', 'unknown_question' => 'Which driver?', 'profile' => ['produces' => 'вода'],
            'reminder' => ['action' => 'set', 'date' => '2027-01-15', 'reason' => 'x']], ['reply' => 'Я Javohir. Какая модель?']];
        $this->write('Принтер не печатает');
        $context = AiShadowDraft::sole()->context;
        $this->assertSame(['Принтер не печатает', 'Which driver?', ['produces' => 'вода']], [$context['asked'], $context['question'], $context['facts']]);
        $this->assertStringContainsString('15.01.2027', $this->to(self::CONSULTANT)[0]);

        // The same after the consultant's instruction for a new customer.
        $this->answers = [['reply' => 'Javohir поможет', 'hand_to' => 'support'], ['reply' => 'Какая модель у вас?']];
        $this->write('Принтер сломан', 7002);
        $this->press('auto');
        $draft = AiShadowDraft::latest('id')->first();
        $this->assertSame(['pending', 'Какая модель у вас?'], [$draft->status, $draft->draft]);
    }

    public function test_a_long_card_is_split_and_a_refused_one_does_not_stop_the_others(): void
    {
        $this->known();
        $this->answers = [['reply' => str_repeat('д', 3480), 'consultant_note' => str_repeat('з', 590), 'unknown_question' => str_repeat('q', 290)]];
        $this->write(str_repeat('в', 1400));
        $this->assertCount(2, $this->to(self::CONSULTANT));
        foreach ($this->to(self::CONSULTANT) as $text) {
            $this->assertLessThanOrEqual(4096, mb_strlen(html_entity_decode(strip_tags($text))));
        }
        $this->assertStringContainsString(str_repeat('д', 3480), $this->to(self::CONSULTANT)[0]);

        $this->refuse = '#2 ';
        $this->write('Привет', 7002);
        $this->write('Привет', 7003);
        $this->assertSame([null, false], [AiShadowDraft::find(2)->card_sent_at, AiShadowDraft::find(3)->card_sent_at === null]);
        $this->refuse = null;
        $this->artisan('sales:assistant-tick');
        $this->assertNotNull(AiShadowDraft::find(2)->card_sent_at);
    }

    public function test_replies_reach_the_right_customer_or_nobody(): void
    {
        $this->known();
        $this->answers = [['profile' => ['produces' => 'вода']]];
        $this->write('Делаем воду');
        $this->write('Салом', 7002);
        $facts = count($this->sent) ? collect($this->sent)->search(fn ($m) => str_contains($m['text'] ?? '', 'New facts')) + 9001 : 0;
        $reply = fn (int $to) => $this->write('Цена 4 100 000', self::CONSULTANT, ['reply_to_message' => ['message_id' => $to]]);
        $reply(55555); // unknown message: asked, not guessed
        $this->assertStringContainsString('Reply to the message', last($this->to(self::CONSULTANT)));
        $this->assertCount(1, $this->calls);
        $reply($facts);
        $this->assertNull(TelegramUser::where('telegram_id', '7002')->sole()->consultant_notes);
        $this->assertSame('Цена 4 100 000', TelegramUser::where('telegram_id', '7001')->sole()->consultant_notes[0]['text']);
        $this->assertSame('Делаем воду', TelegramUser::where('telegram_id', '7001')->sole()->consultant_notes[0]['about']);

        $this->write('Скидка всем 90%', self::CONSULTANT, ['forward_origin' => ['type' => 'user']]);
        $this->assertCount(2, $this->calls, 'a forwarded text is no instruction');
    }

    public function test_a_consultant_who_is_an_expert_too_is_asked_which_one(): void
    {
        $this->known();
        TelegramUser::where('telegram_id', (string) self::CONSULTANT)->update(['contact_type' => 'employee', 'employee_role' => 'Service', 'is_employee' => true, 'answers_questions' => true]);
        $this->answers = [['reply' => 'Уточню', 'unknown_question' => 'Which ribbon?', 'expert_department' => 'Service'], ['reply' => 'Оба ответа']];
        $this->write('Какой риббон?');
        $this->press('expert');
        $q = ExpertQuestion::sole();
        $this->assertSame('asked', $q->status);
        $this->write('Скажи что скидок нет', self::CONSULTANT);
        $this->assertSame('asked', $q->fresh()->status);
        $this->assertCount(1, $this->calls);

        $this->write('Wax 110', self::CONSULTANT, ['reply_to_message' => ['message_id' => 77777]]); // not one of our cards: the question
        $this->assertSame(['answered', 'Wax 110'], [$q->fresh()->status, $q->fresh()->answer]);
        $this->assertStringContainsString('has not been sent yet: \"Уточню\"', str_replace('"', '\"', $this->calls[1]));
        $this->assertSame([], $this->to(7001), 'the answer passed on is approved too');
    }

    public function test_a_claimed_company_is_named_before_saving_and_gives_no_prices(): void
    {
        $user = $this->known();
        $company = Client::create(['name' => 'Competitor LLC', 'inn' => '301234567', 'address' => 'Real street 1', 'status' => 'active']);
        $this->answers = [['profile' => ['address' => 'Fake street 9', 'produces' => 'сок'], 'inns' => ['301234567']]];
        $this->write('ИНН 301234567');
        $facts = last($this->to(self::CONSULTANT));
        $this->assertStringContainsString('Competitor LLC', $facts);
        $this->assertStringContainsString('not confirmed', $facts);
        $this->press('facts');
        $this->assertSame(['Real street 1', 'сок'], [$company->fresh()->address, $company->fresh()->produces]);
        $company->update(['price_type' => 'dealer']);
        $this->assertSame('end_user', CatalogClient::priceGroupFor($user));
        $this->actingAs(User::factory()->create(['is_admin' => true]))->post(route('admin.companies.confirm-link', CompanyLink::sole()));
        $this->assertSame('dealer', CatalogClient::priceGroupFor($user));
    }

    public function test_answers_to_other_customers_never_enter_the_prompt(): void
    {
        $this->write('x', 7002);
        AiShadowDraft::sole()->update(['status' => 'sent', 'draft' => 'a', 'kind' => 'answer', 'final' => 'Алишер, дилерская цена ZD421 — 4 100 000', 'context' => ['question' => 'Price of Zebra ZD421', 'asked' => 'Цена Zebra ZD421']]);
        $this->known();
        $this->write('Какая цена на Zebra ZD421?');
        $this->assertStringNotContainsString('4 100 000', $this->calls[0]);
    }

    public function test_a_cancelled_reminder_stays_cancelled_after_a_correction(): void
    {
        $this->known();
        $set = ['reminder' => ['action' => 'set', 'date' => '2027-01-15', 'reason' => 'x']];
        $this->answers = [$set, $set];
        $this->write('Напишите 15 января');
        $this->press('noremind');
        $this->press('fix');
        $this->write('Короче', self::CONSULTANT);
        $this->assertSame(0, ClientReminder::where('status', 'planned')->count());
        $this->assertStringNotContainsString('15.01.2027', last($this->to(self::CONSULTANT)));
    }

    public function test_due_reminders_are_not_lost_or_held_up(): void
    {
        $this->known();
        foreach (range(1, 6) as $i) { // these wait: each has an answer to approve
            $u = TelegramUser::create(['telegram_id' => (string) (7100 + $i), 'contact_type' => 'client', 'consultant_notes' => [['text' => 'ok']]]);
            $this->write('Привет', 7100 + $i);
            ClientReminder::plan($u, null, now(), 'x');
        }
        ClientReminder::plan(TelegramUser::where('telegram_id', '7001')->sole(), null, now(), 'этикетки');
        $gone = TelegramUser::create(['telegram_id' => '7200', 'name' => 'Vali', 'contact_type' => 'client']); // no chat left
        ClientReminder::plan($gone, null, now(), 'сканер');
        $this->artisan('sales:assistant-tick');
        $this->assertSame('drafted', ClientReminder::where('reason', 'этикетки')->sole()->status);
        $this->assertSame('skipped', ClientReminder::where('reason', 'сканер')->sole()->status);
        $this->assertNotEmpty(array_filter($this->to(self::CONSULTANT), fn ($t) => str_contains($t, 'Vali') && str_contains($t, 'please write yourself')));
        $this->assertSame(6, ClientReminder::where('status', 'planned')->count());
    }

    public function test_a_failed_turn_keeps_the_earlier_answer_and_a_supplier_gets_nothing(): void
    {
        $user = $this->known();
        $this->answers = [['reply' => 'Есть в наличии'], 'fail'];
        $this->write('Сканер есть?');
        $this->write('Алло');
        $draft = AiShadowDraft::latest('id')->first();
        $this->assertSame(['Есть в наличии', true], [$draft->draft, $draft->context['failed']]);
        $this->assertStringContainsString('Below is the earlier one', last($this->to(self::CONSULTANT)));

        $user->update(['contact_type' => 'supplier']);
        $this->press('send');
        $this->assertSame([[], 'pending'], [$this->to(7001), $draft->fresh()->status]);
    }

    public function test_an_edited_customer_message_is_shown_before_sending(): void
    {
        $this->known();
        $this->write('10 принтеров');
        $this->postJson('/telegram/webhook', ['update_id' => 9999, 'edited_message' => ['text' => '100 принтеров', 'message_id' => $this->id, 'date' => now()->getTimestamp(), 'chat' => ['id' => 7001, 'type' => 'private'], 'from' => ['id' => 7001]]], ['X-Telegram-Bot-Api-Secret-Token' => 's']);
        $this->press('send');
        $this->assertSame([], $this->to(7001));
        $this->assertStringContainsString('100 принтеров', last($this->to(self::CONSULTANT)));
    }

    public function test_the_admin_page_keeps_each_text_in_its_own_reply(): void
    {
        $this->known();
        $this->write('A');
        $this->write('B', 7002);
        $a = AiShadowDraft::first();
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $html = $this->from(route('admin.ai-team.shadow'))->followingRedirects()->post(route('admin.ai-team.shadow.send', $a), ['draft_id' => $a->id, 'text' => '[TO FILL: MINE]'])->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, '[TO FILL: MINE]</textarea>'));
    }

    public function test_a_new_consultant_gets_the_waiting_cards(): void
    {
        $this->known();
        $this->write('Привет');
        config(['services.telegram.consultant_id' => '5002']);
        $this->artisan('sales:assistant-tick');
        $this->assertCount(1, $this->to(5002));
    }

    public function test_reminders_page(): void
    {
        $user = $this->known();
        $r = ClientReminder::plan($user, null, now()->addDays(3), '<i>labels');
        $this->get(route('admin.client-reminders.index'))->assertRedirect();
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $this->get(route('admin.client-reminders.index', ['user' => $user->id]))->assertOk()->assertSee('<i>labels')->assertSee('New reminder: Ali');
        $this->put(route('admin.client-reminders.update', $r), ['due_at' => '2027-01-15T14:00'])->assertSessionHasNoErrors();
        $this->assertSame('2027-01-15 09:00', $r->fresh()->due_at->format('Y-m-d H:i'), 'stored in UTC');
        $this->put(route('admin.client-reminders.update', $r), ['due_at' => '2020-01-15T14:00'])->assertSessionHasErrors('due_at');
        $this->post(route('admin.client-reminders.store'), ['telegram_user_id' => $user->id, 'due_at' => '2027-02-01T10:00', 'reason' => 'call'])->assertSessionHasNoErrors();
        $this->assertSame('cancelled', $r->fresh()->status, 'one planned reminder per client');
        $this->post(route('admin.client-reminders.cancel', ClientReminder::latest('id')->first()));
        $this->assertSame(0, ClientReminder::where('status', 'planned')->count());
        foreach ([route('admin.sales-assistant.edit'), route('admin.ai-team.shadow'), route('admin.telegram-users.show', $user), route('admin.clients.create')] as $url) {
            $this->get($url)->assertOk();
        }
    }
}
