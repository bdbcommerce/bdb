<?php

namespace Tests\Feature;

use App\Models\AiShadowDraft;
use App\Models\ChatConversation;
use App\Models\SalesAssistantSetting;
use App\Models\TelegramBusinessConnection;
use App\Models\TelegramUser;
use App\Models\User;
use App\Services\SalesAssistant\SalesAssistantAi;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

/** A customer's picture is read by Claude and shown to the consultant with what is on it. Claude and Telegram are faked. */
class ConsultantPictureTest extends TestCase
{
    use RefreshDatabase;

    private const CONSULTANT = 5001;

    private const JPEG = '/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDAAgGBgcGBQgHBwcJCQgKDBQNDAsLDBkSEw8UHRofHh0aHBwgJC4nICIsIxwcKDcpLDAxNDQ0Hyc5PTgyPC4zNDL/wAALCAABAAEBAREA/8QAFAABAAAAAAAAAAAAAAAAAAAACf/EABQQAQAAAAAAAAAAAAAAAAAAAAD/2gAIAQEAAD8AKp//2Q==';

    /** @var list<array> requests that read pictures */
    public array $reads = [];

    /** @var list<string> the data of the answer turns */
    public array $turns = [];

    public array $seen = ['Принтер этикеток Zebra ZD421'];

    public string $reply = 'Prepared';

    public bool $broken = false;

    /** @var array<int, string> error by request number */
    public array $errors = [];

    public ?Closure $duringTurn = null;

    private int $fileStatus = 200;

    public ?Closure $duringRead = null;

    private array $sent = [];

    private string $path = 'photos/a.jpg';

    private int $id = 100;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.telegram.bot_token' => '123:abc', 'services.telegram.webhook_secret' => 's', 'services.telegram.chat_id' => '-100555', 'services.telegram.replies' => false,
            'services.anthropic.key' => 'sk-ant-test', 'services.telegram.consultant_id' => (string) self::CONSULTANT]);
        SalesAssistantSetting::current()->update(['bot_mode' => 'on', 'business_mode' => 'on']);
        TelegramUser::create(['telegram_id' => (string) self::CONSULTANT, 'name' => 'Kamola', 'locale' => 'en', 'bot_chat_at' => now()]);
        Http::fake(function ($request) {
            if (str_contains($request->url(), '/file/')) {
                return Http::response(base64_decode(self::JPEG), $this->fileStatus);
            }
            $this->sent[] = ['method' => basename($request->url())] + $request->data();

            return Http::response(['ok' => true, 'result' => ['message_id' => 9000 + count($this->sent), 'file_path' => $this->path]]);
        });
        $this->app->instance(SalesAssistantAi::class, new class($this) extends SalesAssistantAi
        {
            public function __construct(private ConsultantPictureTest $test) {}

            public function turn(string $apiKey, string $model, string $system, string $data, array $images, array $schema): array
            {
                $usage = ['model' => $model, 'input_tokens' => 1, 'output_tokens' => 1];
                if (isset($schema['properties']['pictures'])) {
                    $this->test->reads[] = compact('system', 'images');
                    if ($this->test->broken) {
                        throw new RuntimeException('overloaded');
                    }
                    if ($error = $this->test->errors[count($this->test->reads)] ?? null) {
                        throw new RuntimeException($error);
                    }
                    $during = $this->test->duringRead;
                    $this->test->duringRead = null;
                    $during && $during();

                    return ['text' => json_encode(['pictures' => $this->test->seen])] + $usage;
                }
                $this->test->turns[] = $data;
                $during = $this->test->duringTurn;
                $this->test->duringTurn = null;
                $during && $during();

                return ['text' => json_encode(['reply' => $this->test->reply, 'language' => 'uz', 'stage' => 'need', 'summary' => ''])] + $usage;
            }
        });
        Carbon::setTestNow(Carbon::parse('2026-12-23 10:00', 'Asia/Tashkent')); // Wednesday
    }

    private function send(array $message, string $kind = 'message'): void
    {
        $this->id++;
        $this->postJson('/telegram/webhook', ['update_id' => $this->id, $kind => $message + ['message_id' => $this->id, 'date' => now()->getTimestamp(),
            'chat' => ['id' => 7001, 'type' => 'private'], 'from' => ['id' => 7001, 'first_name' => 'Ali']]], ['X-Telegram-Bot-Api-Secret-Token' => 's'])->assertOk();
    }

    private function photo(string $fileId = 'P1', array $extra = []): array
    {
        return $extra + ['photo' => [['file_id' => 'small', 'width' => 1, 'height' => 1], ['file_id' => $fileId, 'width' => 9, 'height' => 9]]];
    }

    private function known(): void
    {
        TelegramUser::create(['telegram_id' => '7001', 'name' => 'Ali', 'contact_type' => 'client', 'locale' => 'ru',
            'consultant_notes' => [['at' => '2026-12-01', 'text' => 'Regular client']]]);
    }

    /** @return list<array> what a method sent to the consultant */
    private function got(string $method): array
    {
        return array_values(array_filter($this->sent, fn ($m) => $m['method'] === $method && (string) ($m['chat_id'] ?? '') === (string) self::CONSULTANT));
    }

    public function test_a_new_customers_picture_reaches_the_consultant_with_what_is_on_it(): void
    {
        $this->send($this->photo('P1', ['caption' => 'Bormi?']));

        $this->assertCount(1, $this->reads);
        $this->assertSame('image/jpeg', $this->reads[0]['images'][0]['type']);
        $this->assertStringContainsString('in English', $this->reads[0]['system'], 'the language of the consultant');
        $this->assertSame([], $this->turns, 'no answer before the instruction');
        $this->assertSame(['P1'], array_column($this->got('sendPhoto'), 'photo'));
        $card = $this->got('sendMessage')[0]['text'];
        $this->assertStringContainsString('[photo] Bormi?', $card);
        $this->assertStringContainsString('🖼 <b>On the picture:</b> Принтер этикеток Zebra ZD421', $card);
        $this->assertSame([], array_filter($this->sent, fn ($m) => (string) ($m['chat_id'] ?? '') === '7001'), 'the customer gets nothing');

        // A reply to the picture is an instruction for this customer; the picture is not posted or read again.
        $picture = 9000 + 1 + array_search('sendPhoto', array_column($this->sent, 'method'), true);
        $this->send(['chat' => ['id' => self::CONSULTANT, 'type' => 'private'], 'from' => ['id' => self::CONSULTANT, 'first_name' => 'K'], 'text' => 'We have it, 5 pcs', 'reply_to_message' => ['message_id' => $picture]]);
        $this->assertStringContainsString('We have it, 5 pcs', $this->turns[0]);
        $this->assertStringContainsString('on it, read automatically: Принтер этикеток Zebra ZD421', $this->turns[0]);
        $this->assertSame([1, 1], [count($this->reads), count($this->got('sendPhoto'))]);
        $this->assertSame('Prepared', AiShadowDraft::latest('id')->first()->draft);
    }

    public function test_a_known_customer_gets_an_answer_prepared_from_the_picture(): void
    {
        $this->known();
        $this->seen = ['<b>Zebra</b> & co'];
        $this->send($this->photo());

        $this->assertStringContainsString('<b>Zebra</b> & co', $this->turns[0]);
        $card = $this->got('sendMessage')[0]['text'];
        $this->assertStringContainsString('&lt;b&gt;Zebra&lt;/b&gt; &amp; co', $card);
        $this->assertStringContainsString('Prepared', $card);

        $admin = User::factory()->create(['is_admin' => true]);
        $this->actingAs($admin)->get(route('admin.chat-conversations.show', ChatConversation::sole()))->assertOk()
            ->assertSee('Read by the AI:')->assertSee('On the picture (read by the AI):')->assertDontSee('<b>Zebra</b>', false);
    }

    public function test_the_consultant_hears_of_a_picture_also_when_the_ai_has_nothing_to_say(): void
    {
        $this->known();
        $this->reply = '';
        $this->send($this->photo());

        $this->assertSame(['instruction', ''], [AiShadowDraft::sole()->kind, AiShadowDraft::sole()->draft]);
        $this->assertStringContainsString('Zebra ZD421', $this->got('sendMessage')[0]['text']);
    }

    public function test_an_album_is_read_whole_although_the_pictures_come_one_by_one(): void
    {
        $this->duringRead = function () {
            $c = ChatConversation::sole(); // recorded by other webhooks meanwhile
            $c->update(['messages' => [...$c->messages, ...array_map(fn ($p) => ['role' => 'user', 'type' => 'photo', 'file_id' => $p, 'message_id' => 500, 'at' => now()->toIso8601String()], ['P2', 'P3'])]]);
        };
        $this->send($this->photo('P1'));

        $this->assertSame([1, 2], array_map(fn ($r) => count($r['images']), $this->reads));
        $this->assertSame(['P1', 'P2', 'P3'], array_column($this->got('sendPhoto'), 'photo'));
        $this->assertSame(1, AiShadowDraft::count(), 'one card for the album');
        $this->assertCount(3, ChatConversation::sole()->messages);
        // One answer for two pictures: the other is marked as looked at, never asked for again.
        $this->assertSame(['Принтер этикеток Zebra ZD421', 'Принтер этикеток Zebra ZD421', ''], array_column(ChatConversation::sole()->messages, 'picture'));
    }

    public function test_an_unknown_file_is_never_passed_on_and_a_picture_sent_as_a_file_is(): void
    {
        $this->path = 'documents/app.apk';
        $this->send(['document' => ['file_id' => 'APK', 'file_name' => 'photo.jpg']]);
        $this->assertSame([[], []], [$this->reads, $this->got('sendDocument')]);

        $this->path = 'documents/a.jpg';
        $this->send(['document' => ['file_id' => 'JPG', 'file_name' => 'a.jpg']]);
        $this->assertCount(1, $this->reads);
        $this->assertSame(['JPG'], array_column($this->got('sendDocument'), 'document'));
    }

    public function test_the_picture_still_arrives_when_it_cannot_be_read_or_reading_is_off(): void
    {
        $this->broken = true;
        $this->send($this->photo('P1'));
        $this->assertCount(1, $this->got('sendPhoto'));
        $this->assertStringNotContainsString('On the picture', $this->got('sendMessage')[0]['text']);

        SalesAssistantSetting::current()->update(['claude_data' => ['photos' => false]]);
        $this->broken = false;
        $reads = count($this->reads);
        $this->send($this->photo('P2'));
        $this->assertCount($reads, $this->reads, 'photos are not sent to Claude');
        $this->assertSame(['P1', 'P2'], array_column($this->got('sendPhoto'), 'photo'));
    }

    public function test_a_picture_in_a_premium_chat_and_its_edited_caption(): void
    {
        TelegramBusinessConnection::create(['connection_id' => 'bc1', 'user_id' => '5555', 'name' => 'Boss', 'is_enabled' => true, 'can_reply' => true]);
        $this->send($this->photo('P1', ['business_connection_id' => 'bc1']), 'business_message');
        $this->assertSame(['P1'], array_column($this->got('sendPhoto'), 'photo'));
        $this->assertStringContainsString('Zebra ZD421', $this->got('sendMessage')[0]['text']);

        $this->send($this->photo('P1', ['business_connection_id' => 'bc1', 'message_id' => $this->id, 'caption' => 'Narxi?']), 'edited_business_message');
        $entry = ChatConversation::sole()->messages[0];
        $this->assertSame(['Narxi?', 'Принтер этикеток Zebra ZD421'], [$entry['caption'], $entry['picture']]);
    }

    public function test_a_waiting_answer_survives_when_the_ai_has_nothing_to_add(): void
    {
        $this->known();
        $this->send($this->photo('P1'));
        $this->reply = '';
        $this->send(['text' => 'ok']);
        $this->assertSame(['Prepared', 'pending'], [AiShadowDraft::sole()->draft, AiShadowDraft::sole()->status]);

        // Another picture makes a new card, with the same answer.
        $this->send($this->photo('P2'));
        $this->assertSame([['stale', 'Prepared'], ['pending', 'Prepared']], AiShadowDraft::orderBy('id')->get()->map(fn ($d) => [$d->status, $d->draft])->all());
        $this->assertSame(['P1', 'P2'], array_column($this->got('sendPhoto'), 'photo'));
    }

    public function test_a_known_customers_picture_arrives_although_nothing_was_read_and_nothing_is_answered(): void
    {
        $this->known();
        SalesAssistantSetting::current()->update(['claude_data' => ['photos' => false]]);
        $this->reply = '';
        $this->path = 'documents/a.jpg';
        $this->send(['document' => ['file_id' => 'JPG', 'file_name' => 'a.jpg']]);
        $this->assertSame([], $this->reads);
        $this->assertSame(['JPG'], array_column($this->got('sendDocument'), 'document'), 'its content is a picture');
        $this->assertStringNotContainsString('could not show', $this->got('sendMessage')[0]['text']);

        $this->path = 'documents/x.apk';
        $this->send(['document' => ['file_id' => 'APK', 'file_name' => 'x.jpg']]);
        $this->assertCount(1, $this->got('sendDocument'));
        $edits = $this->got('editMessageText');
        $this->assertStringContainsString('a file I could not show here', end($edits)['text']);
    }

    public function test_many_pictures_fit_on_the_card_and_each_has_its_words(): void
    {
        $this->seen = array_fill(0, 4, str_repeat('Длинное описание ', 55));
        $photos = fn (int $n) => array_map(fn ($i) => ['role' => 'user', 'type' => 'photo', 'file_id' => 'A'.$i, 'message_id' => 500 + $i, 'at' => now()->toIso8601String()], range(1, $n));
        $this->duringRead = function () use ($photos) {
            $c = ChatConversation::sole();
            $c->update(['messages' => [...$c->messages, ...$photos(9)]]);
        };
        $this->send($this->photo('A0'));

        $this->assertSame(array_map(fn ($i) => 'A'.$i, range(0, 9)), array_column($this->got('sendPhoto'), 'photo'));
        $this->assertCount(10, array_filter(array_column(ChatConversation::sole()->messages, 'picture')));
        foreach ($this->got('sendPhoto') as $i => $p) {
            $this->assertStringContainsString('· '.($i + 1)."\nДлинное", $p['caption']);
            $this->assertLessThanOrEqual(1024, mb_strlen($p['caption']) + 10);
        }
        $card = $this->got('sendMessage')[0]['text'];
        $this->assertStringContainsString('On the picture 10:', $card);
        $this->assertStringContainsString('+ 6 more', $card);
        $this->assertLessThan(4096, mb_strlen($card));
    }

    public function test_an_edited_caption_and_the_same_file_again_are_not_read_twice(): void
    {
        $this->send($this->photo('P1'));
        $this->send($this->photo('P1', ['message_id' => $this->id, 'caption' => 'Narxi?']), 'edited_message');
        $this->send($this->photo('P1'));

        $this->assertCount(1, $this->reads);
        $this->assertSame(['Принтер этикеток Zebra ZD421', 'Принтер этикеток Zebra ZD421'], array_column(ChatConversation::sole()->messages, 'picture'));
    }

    public function test_two_customers_with_the_same_picture_are_both_shown(): void
    {
        $this->send($this->photo('P1'));
        $this->send($this->photo('P1', ['chat' => ['id' => 7002, 'type' => 'private'], 'from' => ['id' => 7002, 'first_name' => 'Vali']]));
        $this->assertCount(2, $this->got('sendPhoto'));
    }

    public function test_one_file_claude_refuses_does_not_stop_the_others(): void
    {
        $this->errors = [2 => 'Claude API error 400: Could not process image', 4 => 'Claude API error 400: Could not process image'];
        $this->duringRead = function () {
            $c = ChatConversation::sole();
            $c->update(['messages' => [...$c->messages, ...array_map(fn ($p) => ['role' => 'user', 'type' => 'photo', 'file_id' => $p, 'message_id' => 500, 'at' => now()->toIso8601String()], ['P2', 'BAD'])]]);
        };
        $this->send($this->photo('P1'));
        // P1; P2 and BAD together: refused; P2 alone; BAD alone: refused.
        $this->assertSame([1, 2, 1, 1], array_map(fn ($r) => count($r['images']), $this->reads));
        $this->assertSame(['Принтер этикеток Zebra ZD421', 'Принтер этикеток Zebra ZD421', ''], array_column(ChatConversation::sole()->messages, 'picture'));
        $this->assertCount(3, $this->got('sendPhoto'));
        $this->send(['text' => 'hello']);
        $this->assertCount(4, $this->reads, 'not asked for again');
    }

    public function test_an_empty_claude_balance_is_no_fault_of_the_picture(): void
    {
        $this->errors = [1 => 'Claude API error 400: Your credit balance is too low to access the Anthropic API'];
        $this->send($this->photo('P1'));
        $this->assertArrayNotHasKey('picture', ChatConversation::sole()->messages[0]);
        $this->send(['text' => 'hello']);
        $this->assertSame('Принтер этикеток Zebra ZD421', ChatConversation::sole()->messages[0]['picture'], 'read with the next message');
    }

    public function test_a_picture_is_not_lost_when_the_customer_writes_during_a_silent_turn(): void
    {
        $this->known();
        $this->reply = '';
        $this->duringTurn = function () {
            $c = ChatConversation::sole();
            $c->update(['messages' => [...$c->messages, ['role' => 'user', 'content' => 'ok', 'message_id' => 500, 'at' => now()->toIso8601String()]]]);
        };
        $this->send($this->photo());
        $this->assertCount(2, $this->turns);
        $this->assertSame('pending', AiShadowDraft::sole()->status);
        $this->assertCount(1, $this->got('sendPhoto'));
    }

    public function test_a_failed_download_is_tried_again_with_the_next_message(): void
    {
        SalesAssistantSetting::current()->update(['claude_data' => ['photos' => false]]);
        $this->path = 'documents/a.jpg';
        $this->fileStatus = 500;
        $this->send(['document' => ['file_id' => 'JPG', 'file_name' => 'a.jpg']]);
        $this->assertSame([], $this->got('sendDocument'));
        $this->assertStringContainsString('could not show here', $this->got('sendMessage')[0]['text']);

        $this->fileStatus = 200;
        $this->send(['text' => 'hello']);
        $this->assertCount(1, $this->got('sendDocument'));
        $edits = $this->got('editMessageText');
        $this->assertStringNotContainsString('could not show here', end($edits)['text']);
    }

    public function test_a_picture_is_shown_while_a_reminder_waits_and_numbered_when_only_one_was_read(): void
    {
        $this->known();
        $this->send(['text' => 'hello']);
        AiShadowDraft::sole()->update(['kind' => 'reminder']);
        $this->reply = '';
        $this->errors = [1 => 'Claude API error 529: overloaded'];
        $this->send($this->photo('P1'));
        $this->assertSame(['P1'], array_column($this->got('sendPhoto'), 'photo'));

        $c = ChatConversation::sole();
        $c->setPictureTexts(['P1' => '']);
        $this->send($this->photo('P2'));
        $cards = $this->got('sendMessage');
        $this->assertStringContainsString('On the picture 2:', end($cards)['text']);
    }
}
