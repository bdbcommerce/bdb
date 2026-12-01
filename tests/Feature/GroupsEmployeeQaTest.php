<?php

namespace Tests\Feature;

use App\Models\ChatConversation;
use App\Models\Client;
use App\Models\CompanyLink;
use App\Models\InvoiceParserSetting;
use App\Models\TelegramBusinessConnection;
use App\Models\TelegramChat;
use App\Models\TelegramUser;
use App\Models\User;
use App\Models\VoiceTranscription;
use App\Services\SalesAssistant\EmployeeReview;
use App\Services\SalesAssistant\VoiceReader;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/** QA: voice notes read in groups, group types, the employee review (responsibilities + AI conclusions). */
class GroupsEmployeeQaTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'test-secret';

    private string $audio;

    private array $neuron;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.telegram.bot_token' => '123:abc', 'services.telegram.webhook_secret' => self::SECRET, 'services.telegram.chat_id' => '-100555',
            'services.telegram.alert_chat_id' => '-100666', 'services.telegram.replies' => false, 'services.telegram.voice' => 'transcribe', 'services.gemini.key' => 'test-key',
            'services.neuronai.key' => 'nai_test_key_123', 'services.neuronai.url' => 'https://my.neuronai.uz/api/v1', 'services.groq.voice_daily_limit' => 300, 'services.groq.voice_daily_seconds' => 7200]);
        $this->audio = self::ogg(7);
        $this->neuron = ['data' => ['text' => 'Zebra printer narxi qancha', 'language' => 'uz', 'duration_seconds' => 7.0, 'cost' => 7, 'balance' => 100], 'request_id' => 'r1'];
    }

    private function fakeVoice(): void
    {
        Http::fake([
            'my.neuronai.uz/*' => fn () => Http::response($this->neuron),
            'api.telegram.org/file/*' => fn () => Http::response($this->audio, 200, ['Content-Type' => 'audio/ogg']),
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['file_path' => 'voice/file_1.oga', 'message_id' => 900]]),
        ]);
    }

    private static function ogg(float $seconds): string
    {
        $page = fn (int $granule, string $body) => 'OggS'."\0\0".pack('P', $granule).pack('V', 1).pack('V', 0).pack('V', 0).chr(1).chr(strlen($body)).$body;

        return $page(0, 'OpusHead'.str_repeat("\0", 11)).$page((int) ($seconds * 48000), str_repeat('a', 200));
    }

    private function update(int $updateId, array $part, string $key = 'message'): void
    {
        $this->postJson('/telegram/webhook', ['update_id' => $updateId, $key => $part + ['date' => now()->getTimestamp()]],
            ['X-Telegram-Bot-Api-Secret-Token' => self::SECRET])->assertOk();
    }

    private function group(int $updateId, array $message, int $chat = -1009001, ?array $from = null, string $key = 'message'): void
    {
        // Voice is transcribed only in a group an admin gave a type; a chat the test created itself keeps its own row.
        TelegramChat::firstOrCreate(['chat_id' => (string) $chat], ['type' => 'supergroup', 'title' => 'Typed group', 'group_type' => 'client']);
        $this->update($updateId, $message + ['message_id' => $updateId, 'chat' => ['id' => $chat, 'type' => 'supergroup', 'title' => 'Dealers'],
            'from' => $from ?? ['id' => 5555, 'first_name' => 'Dealer']], $key);
    }

    private function hits(string $part): int
    {
        return Http::recorded(fn (Request $r) => str_contains($r->url(), $part))->count();
    }

    private function admin(): User
    {
        return User::factory()->create(['is_admin' => true]);
    }

    // ------------------------------------------------------------------ 1. voice notes in groups

    public function test_the_same_message_id_in_two_groups_and_an_edited_caption(): void
    {
        $this->fakeVoice();
        $this->group(10, ['voice' => ['file_id' => 'A', 'duration' => 7]], -1009001);
        $this->neuron['data']['text'] = 'Second group text';
        $this->group(11, ['voice' => ['file_id' => 'B', 'duration' => 7], 'message_id' => 10], -1009002);

        // Each group keeps its own text, each row its own chat.
        $this->assertSame([['-1009001', 'Zebra printer narxi qancha'], ['-1009002', 'Second group text']],
            ChatConversation::where('channel', 'group')->orderBy('id')->get()->map(fn ($c) => [$c->external_id, $c->messages[0]['content'] ?? null])->all());
        $this->assertSame([['-1009001', '5555', 10], ['-1009002', '5555', 10]],
            VoiceTranscription::orderBy('id')->get()->map(fn ($r) => [$r->chat_id, $r->telegram_id, $r->message_id])->all());

        // A caption added later: the transcript stays, nothing is read (paid) again.
        $this->group(12, ['voice' => ['file_id' => 'A', 'duration' => 7], 'message_id' => 10, 'caption' => 'new caption'], -1009001, key: 'edited_message');
        $entry = ChatConversation::where('external_id', '-1009001')->sole()->messages[0];
        $this->assertSame(['new caption', true, 'Zebra printer narxi qancha', true], [$entry['caption'], $entry['edited'], $entry['content'], $entry['transcribed']]);
        $this->assertSame(2, $this->hits('neuronai'));
        $this->assertSame(0, $this->hits('/sendMessage') + $this->hits('/forwardMessage'), 'nobody is answered in a group');
    }

    public function test_bots_limits_and_unreadable_files_cost_nothing(): void
    {
        $this->fakeVoice();
        // Another bot in the group.
        $this->group(1, ['voice' => ['file_id' => 'BOT', 'duration' => 7]], from: ['id' => 4242, 'is_bot' => true, 'first_name' => 'Other bot']);
        // Stated too long, an audio file, not Ogg, really longer than a minute.
        $this->group(2, ['voice' => ['file_id' => 'LONG', 'duration' => 300]]);
        $this->group(3, ['audio' => ['file_id' => 'MP3', 'duration' => 5, 'file_name' => 'song.mp3']]);
        $this->audio = 'ID3-not-ogg';
        $this->group(4, ['voice' => ['file_id' => 'JUNK', 'duration' => 5]]);
        $this->audio = self::ogg(400);
        $this->group(5, ['voice' => ['file_id' => 'LIAR', 'duration' => 5]]);
        $this->assertSame(0, $this->hits('neuronai'));
        $this->assertSame(0, VoiceTranscription::count());

        // Ten per sender per hour, whoever else speaks.
        $this->audio = self::ogg(7);
        foreach (range(20, 20 + VoiceReader::PER_HOUR + 2) as $i) {
            $this->group($i, ['voice' => ['file_id' => 'L'.$i, 'duration' => 7]], from: ['id' => 6666, 'first_name' => 'Chatty']);
        }
        $this->assertSame(VoiceReader::PER_HOUR, $this->hits('neuronai'));
        $this->group(40, ['voice' => ['file_id' => 'OTHER', 'duration' => 7]], from: ['id' => 7777, 'first_name' => 'Quiet']);
        $this->assertSame(VoiceReader::PER_HOUR + 1, $this->hits('neuronai'));

        // The day's budget of seconds is shared with the customers' voices.
        config(['services.groq.voice_daily_seconds' => 70]);
        $this->group(41, ['voice' => ['file_id' => 'CAP', 'duration' => 7]], from: ['id' => 8888, 'first_name' => 'Late']);
        $this->assertSame(VoiceReader::PER_HOUR + 1, $this->hits('neuronai'));
        // All of them are still recorded.
        $this->assertSame(VoiceReader::PER_HOUR + 10, ChatConversation::where('channel', 'group')->sole()->message_count);
    }

    public function test_working_chats_and_channels_never_reach_the_transcriber(): void
    {
        $this->fakeVoice();
        InvoiceParserSetting::current()->update(['enabled' => true, 'source_chat_id' => '-1003333']);

        $this->group(1, ['voice' => ['file_id' => 'INV', 'duration' => 7]], -1003333); // the invoice source group
        $this->group(2, ['voice' => ['file_id' => 'SALES', 'duration' => 7]], -100555);
        $this->group(3, ['voice' => ['file_id' => 'ALERTS', 'duration' => 7]], -100666);
        $this->update(4, ['message_id' => 4, 'chat' => ['id' => -1008888, 'type' => 'channel', 'title' => 'Chan'], 'voice' => ['file_id' => 'CH', 'duration' => 7]], 'channel_post');
        TelegramChat::updateOrCreate(['chat_id' => '-1009002'], ['type' => 'supergroup', 'title' => 'Muted', 'is_recorded' => false]);
        $this->group(5, ['voice' => ['file_id' => 'MUTED', 'duration' => 7]], -1009002);

        $this->assertSame(0, $this->hits('neuronai') + $this->hits('/getFile'));
        $this->assertSame(0, VoiceTranscription::count() + ChatConversation::count());
    }

    public function test_the_conversation_page_shows_the_text_escaped_and_inn_linking_reads_typed_text_only(): void
    {
        $this->fakeVoice();
        Client::create(['name' => 'Spoken LLC', 'inn' => '301234567']);
        Client::create(['name' => 'Typed LLC', 'inn' => '302222222']);
        Client::create(['name' => 'Caption LLC', 'inn' => '303333333']);

        // An INN that is only spoken is not linked: linkGroupCompanies reads the typed text / caption.
        $this->neuron['data']['text'] = '<script>alert(1)</script> INN 301 234 567 bizning firma';
        $this->group(1, ['voice' => ['file_id' => 'X', 'duration' => 7]]);
        $this->assertSame(0, CompanyLink::count());
        $this->group(2, ['text' => 'ИНН 302222222']);
        $this->group(3, ['voice' => ['file_id' => 'Y', 'duration' => 7], 'caption' => 'STIR 303333333']);
        $this->assertEqualsCanonicalizing(['Typed LLC', 'Caption LLC'], CompanyLink::where('group_chat_id', '-1009001')->get()->map(fn ($l) => Client::find($l->client_id)->name)->all());

        $admin = $this->admin();
        $this->actingAs($admin)->get(route('admin.chat-conversations.show', ChatConversation::where('channel', 'group')->sole()))->assertOk()
            ->assertSee('Transcript:')->assertSee('&lt;script&gt;alert(1)&lt;/script&gt; INN 301 234 567 bizning firma', false)->assertDontSee('<script>alert(1)</script>', false);
        $this->actingAs($admin)->get(route('admin.telegram-groups.show', TelegramChat::where('chat_id', '-1009001')->sole()))->assertOk()->assertDontSee('<script>alert(1)</script>', false);
    }

    public function test_the_new_migrations_roll_back_and_come_back_with_the_backfill(): void
    {
        VoiceTranscription::create(['file_id' => 'f1', 'telegram_id' => '111', 'chat_id' => '111', 'provider' => 'neuronai', 'status' => 'ok']);
        VoiceTranscription::create(['file_id' => 'f2', 'telegram_id' => null, 'provider' => 'groq', 'status' => 'failed']);

        $migration = require database_path('migrations/2026_11_28_120000_add_chat_id_to_voice_transcriptions_table.php');
        $migration->down();
        $this->assertFalse(Schema::hasColumn('voice_transcriptions', 'chat_id'));
        $this->assertSame(2, DB::table('voice_transcriptions')->count());
        $migration->up();
        // Rows that were there before the column: the chat is the sender (private chats only, so far).
        $this->assertSame([['111', '111'], [null, null]], DB::table('voice_transcriptions')->orderBy('id')->get()->map(fn ($r) => [$r->telegram_id, $r->chat_id])->all());
        $this->assertContains(['chat_id'], collect(Schema::getIndexes('voice_transcriptions'))->pluck('columns')->all());

        foreach (['2026_11_28_130000_add_group_type_to_telegram_chats_table' => ['telegram_chats', 'group_type'],
            '2026_11_28_140000_add_responsibilities_to_telegram_users_table' => ['telegram_users', 'ai_conclusions']] as $file => [$table, $column]) {
            $migration = require database_path("migrations/{$file}.php");
            $migration->down();
            $this->assertFalse(Schema::hasColumn($table, $column), $file);
            $migration->up();
            $this->assertTrue(Schema::hasColumn($table, $column), $file);
        }
    }

    // ------------------------------------------------------------------ 2. group type

    public function test_tabs_search_and_pages_keep_the_filter(): void
    {
        foreach (range(1, 60) as $i) {
            TelegramChat::create(['chat_id' => '-200'.$i, 'type' => 'supergroup', 'title' => 'Korzinka '.$i, 'group_type' => $i <= 55 ? 'client' : null, 'last_seen_at' => now()->subMinutes($i)]);
        }
        TelegramChat::create(['chat_id' => '-3001', 'type' => 'group', 'title' => 'Dealers', 'group_type' => 'partner']);
        TelegramChat::create(['chat_id' => '4001', 'type' => 'private', 'title' => 'Person', 'group_type' => 'client']);
        $admin = $this->admin();

        $html = $this->actingAs($admin)->get(route('admin.telegram-groups.index', ['kind' => 'client', 'q' => 'Korzinka']))->assertOk()->getContent();
        preg_match('/<nav class="flex flex-wrap[^>]*aria-label="Filter by group type".*?<\/nav>/s', $html, $nav);
        $this->assertSame('All 60 | Client groups 55 | Partner groups 0 | Our groups 0 | No type 5 |', trim(preg_replace('/\s+/', ' ', strip_tags(str_replace('</a>', ' | ', $nav[0] ?? '')))));
        // The tabs keep the search, the next page keeps both, the search form keeps the type.
        foreach (['telegram-groups?q=Korzinka"', 'telegram-groups?kind=none&amp;q=Korzinka"', 'telegram-groups?kind=client&amp;q=Korzinka&amp;page=2"', '<input type="hidden" name="kind" value="client">'] as $part) {
            $this->assertStringContainsString($part, $html);
        }
        $this->actingAs($admin)->get(route('admin.telegram-groups.index', ['kind' => 'client', 'q' => 'Korzinka', 'page' => 2]))->assertOk()->assertSee('Korzinka 55')->assertDontSee('Korzinka 56');
        $this->assertSame(5, preg_match_all('/truncate">Korzinka \d+</', $this->actingAs($admin)->get(route('admin.telegram-groups.index', ['kind' => 'none', 'q' => 'Korzinka']))->getContent()));

        // Odd values are no filter, never an error.
        foreach ([['kind' => 'CLIENT'], ['kind' => ' client'], ['kind' => '0'], ['kind' => "client\0"], ['kind' => 'none', 'q' => '%'], ['kind' => 'none', 'q' => str_repeat('я', 500)], ['page' => 'abc'], ['page' => '-1', 'kind' => ['none']]] as $query) {
            $this->actingAs($admin)->get(route('admin.telegram-groups.index', $query))->assertOk();
        }
        $this->actingAs($admin)->get(route('admin.telegram-groups.index', ['kind' => 'CLIENT', 'q' => 'Dealers']))->assertSee('-3001');
    }

    public function test_seeing_the_group_again_keeps_its_type(): void
    {
        $group = TelegramChat::create(['chat_id' => '-3001', 'type' => 'group', 'title' => 'Dealers', 'group_type' => 'partner']);
        $member = fn (int $id, string $status) => $this->update($id, ['chat' => ['id' => -3001, 'type' => 'supergroup', 'title' => 'Dealers renamed'], 'from' => ['id' => 5], 'new_chat_member' => ['status' => $status]], 'my_chat_member');

        Cache::flush();
        $this->update(1, ['message_id' => 1, 'chat' => ['id' => -3001, 'type' => 'supergroup', 'title' => 'Dealers renamed'], 'from' => ['id' => 5, 'first_name' => 'A'], 'text' => 'hi']);
        $this->assertSame(['supergroup', 'Dealers renamed', 'partner'], array_values($group->refresh()->only(['type', 'title', 'group_type'])));
        $member(2, 'kicked');
        $this->assertSame(['kicked', 'partner'], array_values($group->refresh()->only(['bot_status', 'group_type'])));
        $member(3, 'member');
        $this->assertSame(['member', 'partner'], array_values($group->refresh()->only(['bot_status', 'group_type'])));

        // A value that is not one string changes nothing.
        $this->actingAs($this->admin())->put(route('admin.telegram-groups.kind', $group), ['group_type' => ['client']])->assertSessionHasErrors('group_type');
        $this->assertSame('partner', $group->refresh()->group_type);
    }

    // ------------------------------------------------------------------ 3. employee review

    private function employee(): TelegramUser
    {
        return TelegramUser::create(['telegram_id' => '9000', 'name' => 'Aziz', 'locale' => 'ru', 'contact_type' => 'employee', 'is_employee' => true, 'employee_role' => 'Sales']);
    }

    private function fakeAi(string $text): void
    {
        Http::swap(new Factory);
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['candidates' => [['content' => ['parts' => [['text' => $text]]]]]])]);
    }

    private function chatSession(string $channel, string $chat, array $messages, array $columns = []): ChatConversation
    {
        $conversation = ChatConversation::create(['uuid' => (string) Str::uuid(), 'channel' => $channel, 'external_id' => $chat, 'locale' => 'ru', 'messages' => $messages, 'message_count' => count($messages)]);
        if ($columns) {
            DB::table('chat_conversations')->where('id', $conversation->id)->update($columns);
        }

        return $conversation;
    }

    public function test_the_other_forms_never_touch_the_responsibilities_or_the_conclusions(): void
    {
        $employee = $this->employee();
        $employee->forceFill(['responsibilities' => 'Duties text', 'ai_conclusions' => 'AI text', 'ai_conclusions_at' => now(), 'ai_conclusions_basis' => 'basis'])->save();
        $admin = $this->admin();
        $kept = fn () => array_values($employee->refresh()->only(['responsibilities', 'ai_conclusions', 'ai_conclusions_basis']));

        $this->actingAs($admin)->put(route('admin.telegram-users.update', $employee), ['name' => 'Aziz B', 'contact_type' => 'employee', 'employee_role' => 'Sales', 'locale' => 'ru',
            'responsibilities' => 'INJECTED', 'ai_conclusions' => 'INJECTED'])->assertSessionHasNoErrors();
        $this->actingAs($admin)->put(route('admin.telegram-users.assign', $employee), ['contact_type' => 'employee', 'employee_role' => 'Sales', 'ai_conclusions' => 'INJECTED'])->assertSessionHasNoErrors();
        $this->assertSame(['Aziz B', 'Duties text', 'AI text', 'basis'], [$employee->refresh()->name, ...$kept()]);

        // No longer an employee: the section and both routes are gone, the texts stay for when they come back.
        $this->actingAs($admin)->put(route('admin.telegram-users.assign', $employee), ['contact_type' => 'client'])->assertSessionHasNoErrors();
        $this->actingAs($admin)->get(route('admin.telegram-users.show', $employee))->assertOk()->assertDontSee('id="employee"', false)->assertDontSee('Duties text')->assertDontSee('AI text');
        $this->actingAs($admin)->put(route('admin.telegram-users.responsibilities', $employee), ['responsibilities' => 'x'])->assertNotFound();
        $this->actingAs($admin)->post(route('admin.telegram-users.conclusions', $employee))->assertNotFound();
        $this->assertSame(['Duties text', 'AI text', 'basis'], $kept());

        // Marked an employee by the older tick alone.
        $old = TelegramUser::create(['telegram_id' => '9001', 'name' => 'Old', 'locale' => 'ru', 'is_employee' => true]);
        $this->actingAs($admin)->get(route('admin.telegram-users.show', $old))->assertOk()->assertSee('id="employee"', false)->assertSee('What this person is responsible for');
        $this->actingAs($admin)->put(route('admin.telegram-users.responsibilities', $old), ['responsibilities' => 'Old duties'])->assertSessionHas('success');
        $this->assertSame('Old duties', $old->refresh()->responsibilities);
    }

    public function test_responsibilities_line_breaks_limit_and_old_input(): void
    {
        $employee = $this->employee();
        $admin = $this->admin();
        $save = fn (mixed $text) => $this->actingAs($admin)->from(route('admin.telegram-users.show', $employee))->put(route('admin.telegram-users.responsibilities', $employee), ['responsibilities' => $text]);

        // 3999 characters as the browser counts them (LF), 4038 as it sends them (CRLF): accepted.
        $save(rtrim(str_repeat(str_repeat('a', 99)."\r\n", 40)))->assertSessionHasNoErrors()->assertRedirect(route('admin.telegram-users.show', $employee).'#employee');
        $this->assertSame([3999, false], [mb_strlen($employee->refresh()->responsibilities), str_contains($employee->responsibilities, "\r")]);

        // Too long: refused, the typed text is shown again, the stored one stays.
        $save(str_repeat('я', 4001))->assertSessionHasErrors('responsibilities');
        $this->actingAs($admin)->get(route('admin.telegram-users.show', $employee))->assertOk()->assertSee(str_repeat('я', 4001));
        $this->assertSame(3999, mb_strlen($employee->refresh()->responsibilities));
        $save(['x'])->assertSessionHasErrors('responsibilities');

        $save("Цены <b>только</b> из прайса\nO‘zbek tilida javob beradi")->assertSessionHasNoErrors();
        $this->actingAs($admin)->get(route('admin.telegram-users.show', $employee))->assertOk()->assertSee('Цены &lt;b&gt;только&lt;/b&gt; из прайса', false)->assertSee('O‘zbek tilida javob beradi');
        $save("  \r\n \t ")->assertSessionHasNoErrors();
        $this->assertNull($employee->refresh()->responsibilities);
    }

    public function test_what_the_review_reads(): void
    {
        $employee = $this->employee();
        $review = app(EmployeeReview::class);
        $at = now()->subDay()->toIso8601String();

        // A session last updated more than 30 days ago is not read.
        $this->chatSession('group', '-1', [['role' => 'member', 'sender_id' => '9000', 'content' => 'OLD TALK', 'at' => now()->subDays(40)->toIso8601String()]], ['updated_at' => now()->subDays(31)]);
        $this->assertSame(['dialogues' => [], 'messages' => 0], $review->collect($employee));

        // A group where only the employee writes is read.
        $this->chatSession('group', '-3', [['role' => 'member', 'sender_id' => '9000', 'sender' => 'Aziz', 'content' => 'Alone here', 'at' => $at]]);
        $found = $review->collect($employee);
        $this->assertSame([1, 1, ['Employee']], [count($found['dialogues']), $found['messages'], array_column($found['dialogues'][0]['lines'], 'from')]);

        // A Premium account's chats count only once its connection row says whose account it is (a switched-off connection still does).
        ChatConversation::query()->delete();
        $this->chatSession('telegram', '7001', [['role' => 'user', 'content' => 'Q', 'via' => 'assistant', 'connection' => 'bc1', 'at' => $at], ['role' => 'owner', 'content' => 'A', 'via' => 'assistant', 'connection' => 'bc1', 'at' => $at]]);
        $this->chatSession('business', '7002', [['role' => 'user', 'content' => 'Q2', 'at' => $at], ['role' => 'owner', 'content' => 'A2', 'at' => $at]], ['business_connection_id' => 'bc1']);
        $this->assertSame(0, $review->collect($employee)['messages']);
        TelegramBusinessConnection::create(['connection_id' => 'bc1', 'user_id' => '9000', 'user_chat_id' => '9000', 'name' => 'Aziz', 'is_enabled' => false, 'can_reply' => false]);
        $this->assertSame(2, $review->collect($employee)['messages']);
    }

    public function test_what_goes_to_the_ai_is_bounded(): void
    {
        $employee = $this->employee();
        $long = str_repeat('Очень длинное сообщение сотрудника. ', 200);
        foreach (range(1, EmployeeReview::MAX_CONVERSATIONS + 5) as $i) {
            $this->chatSession('group', '-50'.$i, array_map(fn ($n) => ['role' => 'member', 'sender_id' => $n % 2 ? '9000' : '5', 'sender' => 'Secret Name', 'content' => $long.' +998 90 123 45 67', 'caption' => $long,
                'at' => now()->subHour()->toIso8601String()], range(1, EmployeeReview::LINES + 20)));
        }

        $found = app(EmployeeReview::class)->collect($employee);
        $lines = array_merge(...array_column($found['dialogues'], 'lines'));
        // All the text together stays near MAX_CHARS, whatever the number of conversations.
        $this->assertLessThanOrEqual(EmployeeReview::MAX_CONVERSATIONS, count($found['dialogues']));
        $this->assertLessThanOrEqual(EmployeeReview::MAX_CHARS + EmployeeReview::TEXT, array_sum(array_map(fn ($l) => mb_strlen($l['text']), $lines)));
        $this->assertSame(EmployeeReview::TEXT, max(array_map(fn ($l) => mb_strlen($l['text']), $lines)));
        $json = json_encode($found, JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('Secret Name', $json);
        $this->assertLessThan(90000, mb_strlen($json));
    }

    public function test_unusable_ai_answers_keep_the_old_text_and_a_huge_one_is_cut(): void
    {
        $employee = $this->employee();
        $admin = $this->admin();
        $this->chatSession('group', '-3', [['role' => 'member', 'sender_id' => '9000', 'content' => 'Alone here', 'at' => now()->subHour()->toIso8601String()]]);
        $employee->forceFill(['ai_conclusions' => 'Old text'])->save();
        $ask = fn () => $this->actingAs($admin)->post(route('admin.telegram-users.conclusions', $employee));

        $this->fakeAi(json_encode(['conclusions' => '   ']));
        $ask()->assertSessionHasErrors('conclusions')->assertRedirect(route('admin.telegram-users.show', $employee).'#employee');
        $this->fakeAi('I cannot answer in JSON, sorry.');
        $ask()->assertSessionHasErrors('conclusions');
        $this->assertSame(['Old text', null], [$employee->refresh()->ai_conclusions, $employee->ai_conclusions_at]);

        $this->fakeAi(json_encode(['conclusions' => '<script>alert(1)</script>'.str_repeat('Ж', 20000)]));
        $ask()->assertSessionHas('success', 'Conclusions updated.');
        $this->assertSame(4000, mb_strlen($employee->refresh()->ai_conclusions));
        $this->actingAs($admin)->get(route('admin.telegram-users.show', $employee))->assertOk()->assertDontSee('<script>alert(1)</script>', false)->assertSee('Update conclusions')->assertSee('1 conversations, 1 messages of the employee');

        // Four a minute per admin; the fifth is refused with a page (HTML, not JSON) and no AI call.
        $ask()->assertRedirect();
        $sent = $this->hits('generativelanguage');
        $fifth = $ask()->assertStatus(429);
        $this->assertStringContainsString('text/html', (string) $fifth->headers->get('Content-Type'));
        $this->assertSame($sent, $this->hits('generativelanguage'));
        // Another admin has their own counter.
        $this->actingAs($this->admin())->post(route('admin.telegram-users.conclusions', $employee))->assertRedirect();
    }
}
