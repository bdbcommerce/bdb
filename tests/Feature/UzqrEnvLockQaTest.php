<?php

namespace Tests\Feature;

use App\Models\TelegramUser;
use App\Models\User;
use App\Models\UzqrInvoice;
use App\Models\UzqrSetting;
use App\Services\Uzqr\UzqrClient;
use App\Services\Uzqr\UzqrDesk;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

/** QA: UzQR connection details in .env win over the saved ones and are locked in the form; admin alert allowances. */
class UzqrEnvLockQaTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'hook-secret';

    private const ADMINS = '-100777';

    private const ENV = ['base_url' => 'https://env.uzqr.test', 'inn' => '111111111', 'key' => 'env-key-12345', 'fiscal_module' => 'ENV12345678901'];

    private const SAVED = ['base_url' => 'https://saved.uzqr.test', 'inn' => '301234567', 'api_key' => 'saved-key-123', 'fiscal_module' => 'AB123456789012'];

    private int $mid = 10;

    private array $create = [['invoice_id' => 'INV123', 'qr_text' => 'https://pay.uzqr.test/q/INV123'], 200];

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.telegram.bot_token' => '123456:abcdefTOKEN', 'services.telegram.webhook_secret' => self::SECRET, 'services.telegram.chat_id' => '-100555',
            'services.telegram.alert_chat_id' => self::ADMINS]);
        Http::fake([
            '*/api/v1/pos/invoice/create' => fn () => Http::response(...$this->create),
            '*/api/v1/pos/invoice/status*' => Http::response(['error' => ['error_code' => 3001, 'message' => 'Invoice was not found']], 404),
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 901]]),
            '*' => Http::response([], 500),
        ]);
        Sleep::fake();
    }

    private function admin(): User
    {
        return User::factory()->create(['is_admin' => true]);
    }

    private function form(array $data = []): array
    {
        return $data + ['enabled' => 1, 'icons_enabled' => 1, 'icon_percent' => 20, 'scale' => 10, 'margin' => 4];
    }

    private function env(array $names): void
    {
        foreach (self::ENV as $name => $value) {
            config(['services.uzqr.'.$name => in_array($name, $names, true) ? $value : null]);
        }
    }

    private function saveAll(User $admin): void
    {
        $this->env([]);
        $this->actingAs($admin)->put(route('admin.uzqr-settings.update'), $this->form(self::SAVED))->assertSessionHasNoErrors();
    }

    private function hook(array $update): void
    {
        static $id = 700000;
        $this->postJson('/telegram/webhook', ['update_id' => ++$id] + $update, ['X-Telegram-Bot-Api-Secret-Token' => self::SECRET])->assertOk();
    }

    private function bot(string $text, int $from = 7005): void
    {
        $this->hook(['message' => ['message_id' => ++$this->mid, 'date' => now()->getTimestamp(), 'text' => $text,
            'chat' => ['id' => $from, 'type' => 'private'], 'from' => ['id' => $from, 'first_name' => 'Aziz']]]);
    }

    private function group(string $text, int $from = 7005, int|string $chat = -1009001): void
    {
        $this->hook(['message' => ['message_id' => ++$this->mid, 'date' => now()->getTimestamp(), 'text' => $text,
            'chat' => ['id' => (int) $chat, 'type' => 'supergroup', 'title' => 'Team'], 'from' => ['id' => $from, 'first_name' => 'Aziz']]]);
    }

    private function employee(int $id = 7005): TelegramUser
    {
        return TelegramUser::create(['telegram_id' => (string) $id, 'name' => 'Aziz', 'locale' => 'ru', 'contact_type' => 'employee']);
    }

    /** @return list<string> */
    private function sentTo(string $chat): array
    {
        return Http::recorded(fn (Request $r) => str_contains($r->url(), '/sendMessage') && (string) ($r->data()['chat_id'] ?? '') === $chat)
            ->map(fn ($pair) => (string) $pair[0]->data()['text'])->values()->all();
    }

    /** Every label points at exactly one control, whatever is locked. */
    private function assertLabelsHaveControls(string $html): void
    {
        preg_match_all('/<label[^>]*\sfor="([^"]+)"/', $html, $m);
        $this->assertNotEmpty($m[1]);
        foreach (array_unique($m[1]) as $id) {
            $this->assertSame(1, preg_match_all('/<(?:input|select|textarea)\b[^>]*\sid="'.preg_quote($id, '/').'"/', $html), 'label for="'.$id.'"');
        }
    }

    public function test_the_page_with_none_some_and_all_env_values(): void
    {
        $admin = $this->admin();
        $this->saveAll($admin);
        $fields = ['base_url' => 'base_url', 'inn' => 'inn', 'key' => 'api_key', 'fiscal_module' => 'fiscal_module'];

        foreach ([[], ['key'], ['base_url', 'fiscal_module'], ['inn'], ['base_url', 'inn', 'key', 'fiscal_module']] as $set) {
            $this->env($set);
            $html = $this->actingAs($admin)->get(route('admin.uzqr-settings.edit'))->assertOk()->getContent();
            $this->assertLabelsHaveControls($html);
            $this->assertStringNotContainsString(self::ENV['key'], $html);
            $this->assertStringNotContainsString(self::SAVED['api_key'], $html);
            foreach ($fields as $name => $id) {
                $this->assertSame(1, preg_match('/<input\b[^>]*\sid="'.$id.'"[^>]*>/', $html, $tag), $id);
                $lockedNow = in_array($name, $set, true);
                $this->assertSame($lockedNow, str_contains($tag[0], ' disabled'), $id.' disabled');
                $this->assertSame(! $lockedNow, str_contains($tag[0], ' name="'.$id.'"'), $id.' name');
                $this->assertSame($lockedNow, str_contains($html, 'Set in .env ('.UzqrSetting::ENV[$name].'). Change it there.'), $id.' hint');
                if ($lockedNow) {
                    // aria-describedby points at the hint.
                    $this->assertStringContainsString('aria-describedby="'.$id.'_hint"', $tag[0]);
                    $this->assertStringContainsString('<p id="'.$id.'_hint"', $html);
                    if ($name !== 'key') {
                        $this->assertStringContainsString('value="'.self::ENV[$name].'"', $tag[0]);
                    }
                } elseif ($name !== 'key') {
                    $this->assertStringContainsString('value="'.self::SAVED[$id].'"', $tag[0]);
                }
            }
            // A saved key can always be removed, also while the .env key is the one in use.
            $this->assertStringContainsString('name="remove_key"', $html);
            // Everything is filled either way: the test button is there.
            $this->assertStringContainsString('Test the connection', $html);
        }
    }

    public function test_all_from_env_with_nothing_saved(): void
    {
        $admin = $this->admin();
        $this->env(array_keys(self::ENV));
        $this->assertSame([], app(UzqrClient::class)->missing());
        $html = $this->actingAs($admin)->get(route('admin.uzqr-settings.edit'))->assertOk()->assertSee('Test the connection')->getContent();
        $this->assertStringNotContainsString('name="remove_key"', $html);
        $this->assertStringNotContainsString('name="api_key"', $html);
        $this->assertStringNotContainsString(self::ENV['key'], $html);
        $this->assertLabelsHaveControls($html);

        // The form as the browser sends it (disabled fields are not sent) saves the rest.
        $this->actingAs($admin)->put(route('admin.uzqr-settings.update'), $this->form(['comment' => 'Rahmat', 'min_amount' => 5000, 'max_amount' => 900000, 'daily_limit' => 7]))
            ->assertSessionHasNoErrors()->assertRedirect(route('admin.uzqr-settings.edit'));
        $s = UzqrSetting::current();
        $this->assertSame([null, null, null, null, 'Rahmat', 7], [$s->base_url, $s->inn, $s->fiscal_module, $s->storedKey(), $s->comment, (int) $s->daily_limit]);
        $this->assertSame([], app(UzqrClient::class)->missing());
    }

    public function test_saving_the_rest_keeps_saved_values_under_the_locks(): void
    {
        $admin = $this->admin();
        $this->saveAll($admin);
        $this->env(array_keys(self::ENV));

        $this->actingAs($admin)->put(route('admin.uzqr-settings.update'), $this->form(['comment' => 'Yangi', 'min_amount' => 2000]))->assertSessionHasNoErrors();
        $s = UzqrSetting::current();
        $this->assertSame([self::SAVED['base_url'], self::SAVED['inn'], self::SAVED['fiscal_module'], self::SAVED['api_key'], 'Yangi'], [$s->base_url, $s->inn, $s->fiscal_module, $s->storedKey(), $s->comment]);

        // A validation error elsewhere: the page comes back, still locked, no key.
        $this->actingAs($admin)->from(route('admin.uzqr-settings.edit'))->put(route('admin.uzqr-settings.update'), $this->form(['comment' => 'Kept text', 'scale' => 99]))->assertSessionHasErrors('scale');
        $html = $this->actingAs($admin)->get(route('admin.uzqr-settings.edit'))->assertOk()->getContent();
        $this->assertStringContainsString('Kept text', $html);
        $this->assertStringNotContainsString(self::ENV['key'], $html);
        $this->assertMatchesRegularExpression('/id="base_url" value="https:\/\/env\.uzqr\.test" disabled/', $html);

        // Partly locked: only the open field is saved.
        $this->env(['base_url', 'key']);
        $this->actingAs($admin)->put(route('admin.uzqr-settings.update'), $this->form(['inn' => '222222222', 'fiscal_module' => 'CD123456789012']))->assertSessionHasNoErrors();
        $s = UzqrSetting::current();
        $this->assertSame([self::SAVED['base_url'], '222222222', 'CD123456789012', self::SAVED['api_key']], [$s->base_url, $s->inn, $s->fiscal_module, $s->storedKey()]);
        // Emptying an open field while others are locked clears only that one.
        $this->actingAs($admin)->put(route('admin.uzqr-settings.update'), $this->form(['inn' => '', 'fiscal_module' => 'CD123456789012']))->assertSessionHasNoErrors();
        $this->assertSame([self::SAVED['base_url'], null], [UzqrSetting::current()->base_url, UzqrSetting::current()->inn]);
        $this->assertContains('the company INN', app(UzqrClient::class)->missing());
    }

    public function test_removing_the_saved_key_under_an_env_key(): void
    {
        $admin = $this->admin();
        $this->saveAll($admin);
        $this->env(['key']);
        $this->assertSame(['env', self::ENV['key'], self::SAVED['api_key']], [UzqrSetting::current()->keySource(), UzqrSetting::current()->credential('key'), UzqrSetting::current()->storedKey()]);

        // Not ticked: kept.
        $this->actingAs($admin)->put(route('admin.uzqr-settings.update'), $this->form(self::SAVED))->assertSessionHasNoErrors();
        $this->assertSame(self::SAVED['api_key'], UzqrSetting::current()->storedKey());

        // Ticked together with a typed key (a hand-made request): the typed key is not saved, the saved one goes.
        $this->actingAs($admin)->put(route('admin.uzqr-settings.update'), $this->form(['remove_key' => 1, 'api_key' => 'typed-key-999'] + self::SAVED))->assertSessionHasNoErrors();
        $s = UzqrSetting::current();
        $this->assertSame([null, 'env', self::ENV['key']], [$s->storedKey(), $s->keySource(), $s->credential('key')]);
        $this->assertSame([], app(UzqrClient::class)->missing());
        $html = $this->actingAs($admin)->get(route('admin.uzqr-settings.edit'))->assertOk()->getContent();
        $this->assertStringNotContainsString('name="remove_key"', $html);

        // Without the .env line there is no key any more.
        $this->env([]);
        $this->assertSame([null, ''], [UzqrSetting::current()->keySource(), UzqrSetting::current()->credential('key')]);
        $this->assertContains('the API key', app(UzqrClient::class)->missing());
    }

    /** OPEN FINDING (QA, minor): what a stale tab (opened before .env was filled) or a hand-made request posts for a locked field is still validated, so the whole save is refused. */
    public function test_posted_values_for_locked_fields_are_ignored_even_when_invalid(): void
    {
        $admin = $this->admin();
        $this->saveAll($admin);
        $this->env(array_keys(self::ENV));

        $this->actingAs($admin)->put(route('admin.uzqr-settings.update'), $this->form(['base_url' => 'http://plain.test', 'inn' => '12ab', 'fiscal_module' => 'short', 'api_key' => 'short', 'comment' => 'Saved anyway']))
            ->assertSessionHasNoErrors();
        $s = UzqrSetting::current();
        $this->assertSame([self::SAVED['base_url'], self::SAVED['inn'], self::SAVED['fiscal_module'], self::SAVED['api_key'], 'Saved anyway'], [$s->base_url, $s->inn, $s->fiscal_module, $s->storedKey(), $s->comment]);
    }

    public function test_invalid_env_values_are_reported_as_missing_and_nothing_crashes(): void
    {
        $admin = $this->admin();
        $this->withoutMiddleware(ThrottleRequests::class); // the test button allows 6 a minute
        $this->saveAll($admin); // valid saved values must NOT rescue a bad .env line: .env wins
        $this->employee();

        foreach ([
            ['base_url', 'http://env.uzqr.test', 'the UzQR API address (an https address)'],
            ['base_url', 'https://10.0.0.5', 'the UzQR API address (an https address)'],
            ['base_url', 'not a url', 'the UzQR API address (an https address)'],
            ['inn', '12ab', 'the company INN'],
            ['inn', 12345, 'the company INN'],
            ['fiscal_module', 'short', 'the fiscal module number (14 characters)'],
            ['fiscal_module', true, 'the fiscal module number (14 characters)'],
        ] as [$name, $value, $label]) {
            $this->env([]);
            config(['services.uzqr.'.$name => $value]);
            $this->assertSame([$label], app(UzqrClient::class)->missing(), $name.'='.var_export($value, true));

            $html = $this->actingAs($admin)->get(route('admin.uzqr-settings.edit'))->assertOk()->assertSee('Not working yet')->assertDontSee('Test the connection')->getContent();
            $this->assertStringContainsString('Set in .env ('.UzqrSetting::ENV[$name].'). Change it there.', $html);
            $this->actingAs($admin)->from(route('admin.uzqr-settings.edit'))->post(route('admin.uzqr.test'))->assertSessionHasErrors('uzqr');
            // Saving the rest still works.
            $this->actingAs($admin)->put(route('admin.uzqr-settings.update'), $this->form(self::SAVED))->assertSessionHasNoErrors();
            // A command: told as "not set up", no request to UzQR, no invoice.
            $this->bot('10000 uzqr');
        }
        $this->assertSame(0, UzqrInvoice::count());
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/api/v1/pos/'));
        $this->assertStringContainsString('UzQR is not set up yet', implode("\n", $this->sentTo('7005')));
    }

    public function test_env_values_with_a_trailing_slash_or_spaces(): void
    {
        $this->env(array_keys(self::ENV));
        config(['services.uzqr.base_url' => 'https://env.uzqr.test/']);
        $this->assertSame([], app(UzqrClient::class)->missing());
        app(UzqrClient::class)->test();
        Http::assertSent(fn (Request $r) => $r->url() === 'https://env.uzqr.test/api/v1/pos/invoice/create');

        // Only spaces = not set: the saved value is used (none here).
        config(['services.uzqr.inn' => '   ']);
        $this->assertFalse(UzqrSetting::fromEnv('inn'));
        $this->assertSame(['the company INN'], app(UzqrClient::class)->missing());
    }

    public function test_the_connection_test_and_a_real_code_use_the_env_values(): void
    {
        $admin = $this->admin();
        $this->saveAll($admin);
        $this->env(array_keys(self::ENV));
        $this->employee();

        // Test the connection: an empty create, 400 = works.
        $this->create = [['error' => ['error_code' => 1002, 'message' => 'external_id is required']], 400];
        $this->actingAs($admin)->from(route('admin.uzqr-settings.edit'))->post(route('admin.uzqr.test'))->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->create = [['error' => ['error_code' => 1001, 'message' => 'Bad key env-key-12345 / saved-key-123']], 401];
        $this->actingAs($admin)->from(route('admin.uzqr-settings.edit'))->post(route('admin.uzqr.test'))->assertSessionHasErrors('uzqr');
        $shown = session('errors')->first('uzqr');
        $this->assertStringNotContainsString('env-key-12345', $shown);
        $this->assertStringNotContainsString('saved-key-123', $shown);

        // A real code.
        $this->create = [['invoice_id' => 'INV123', 'qr_text' => 'https://pay.uzqr.test/q/INV123'], 200];
        $this->bot('10000 uzqr');
        $this->assertSame('pending', UzqrInvoice::sole()->status);

        $calls = Http::recorded(fn (Request $r) => str_contains($r->url(), '/api/v1/pos/'));
        $this->assertCount(3, $calls);
        foreach ($calls as [$request]) {
            $this->assertSame('https://env.uzqr.test/api/v1/pos/invoice/create', $request->url());
            [$inn, $digest, $time] = explode(':', $request->header('Auth')[0]);
            $this->assertSame([self::ENV['inn'], sha1($time.self::ENV['key'])], [$inn, $digest]);
        }
        $this->assertSame(self::ENV['fiscal_module'], $calls->last()[0]->data()['fiscal_module']);
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'saved.uzqr.test'));
    }

    public function test_a_mix_of_env_and_saved_values_makes_a_real_code(): void
    {
        $admin = $this->admin();
        $this->saveAll($admin);
        $this->env(['inn', 'key']);
        $this->employee();
        $this->bot('10000 uzqr');

        $request = Http::recorded(fn (Request $r) => str_contains($r->url(), '/api/v1/pos/'))->first()[0];
        [$inn, $digest, $time] = explode(':', $request->header('Auth')[0]);
        $this->assertSame(['https://saved.uzqr.test/api/v1/pos/invoice/create', self::ENV['inn'], sha1($time.self::ENV['key']), self::SAVED['fiscal_module']],
            [$request->url(), $inn, $digest, $request->data()['fiscal_module']]);
    }

    public function test_both_keys_are_masked_in_uzqr_words_before_the_cut(): void
    {
        $admin = $this->admin();
        $this->saveAll($admin);
        $this->env(array_keys(self::ENV));
        $this->employee();

        // The saved (unused) key and the .env key, the second one across the 200-character cut.
        $this->create = [['error' => ['error_code' => 1001, 'message' => 'x', 'user_message' => 'saved-key-123 '.str_repeat('a', 180).'env-key-12345']], 401];
        $this->bot('10000 uzqr');

        $all = UzqrInvoice::sole()->error."\n".implode("\n", $this->sentTo('7005'))."\n".implode("\n", $this->sentTo(self::ADMINS));
        $this->assertCount(1, $this->sentTo(self::ADMINS));
        foreach (['saved-key', 'env-key', 'env-'] as $part) {
            $this->assertStringNotContainsString($part, $all);
        }
    }

    public function test_six_slips_then_a_fault_still_alerts_in_the_bot_chat_and_in_a_group(): void
    {
        $this->env(array_keys(self::ENV));
        $this->employee();

        // Bot chat: slips are the person's own, the admins hear nothing; the person is told 6 times.
        foreach (range(1, UzqrDesk::PROBLEMS_PER_HOUR + 2) as $i) {
            $this->bot('5 uzqr');
        }
        $this->assertSame([], $this->sentTo(self::ADMINS));
        $this->assertCount(UzqrDesk::PROBLEMS_PER_HOUR, $this->sentTo('7005'));

        $this->create = [['error' => ['error_code' => 1001, 'message' => 'Auth failed']], 401];
        $this->bot('10000 uzqr');
        $this->assertCount(1, $this->sentTo(self::ADMINS), 'the fault after the slips did not reach the admins');
        $this->assertCount(UzqrDesk::PROBLEMS_PER_HOUR + 1, $this->sentTo('7005'), 'the person was not told about the fault');
        $this->assertStringContainsString('Auth failed', last($this->sentTo('7005')));

        // Group: slips use their own allowance (6 plain lines, 6 admin notes), the fault after them is still told to both.
        $this->create = [['invoice_id' => 'INV123', 'qr_text' => 'https://pay.uzqr.test/q/INV123'], 200];
        foreach (range(1, UzqrDesk::PROBLEMS_PER_HOUR + 2) as $i) {
            $this->group('5 uzqr');
        }
        $this->assertCount(UzqrDesk::PROBLEMS_PER_HOUR, $this->sentTo('-1009001'));
        $this->assertCount(1 + UzqrDesk::PROBLEMS_PER_HOUR, $this->sentTo(self::ADMINS));

        $this->create = [['error' => ['error_code' => 1001, 'message' => 'Auth failed']], 401];
        $this->group('10000 uzqr');
        $this->assertCount(UzqrDesk::PROBLEMS_PER_HOUR + 1, $this->sentTo('-1009001'));
        $this->assertCount(2 + UzqrDesk::PROBLEMS_PER_HOUR, $this->sentTo(self::ADMINS));
        $this->assertStringContainsString('Auth failed', last($this->sentTo(self::ADMINS)));

        // And faults themselves are capped: 10 more → 6 in all for that chat.
        foreach (range(1, 10) as $i) {
            $this->group('10000 uzqr');
        }
        $faults = array_filter($this->sentTo(self::ADMINS), fn (string $t) => str_contains($t, 'the group') && str_contains($t, 'Auth failed'));
        $this->assertCount(UzqrDesk::PROBLEMS_PER_HOUR, $faults);
    }

    public function test_25_codes_ending_with_an_error_send_at_most_six_alerts_an_hour(): void
    {
        $this->env(array_keys(self::ENV));
        foreach (range(1, 25) as $i) {
            UzqrInvoice::create(['external_id' => 'EXT'.$i, 'invoice_id' => 'INV'.$i, 'amount' => 10000, 'status' => 'pending', 'source' => 'group', 'chat_id' => '-100900'.$i]);
        }
        $desk = app(UzqrDesk::class);
        foreach (UzqrInvoice::all() as $invoice) {
            $desk->check($invoice);
        }
        $this->assertSame(25, UzqrInvoice::where('status', 'rejected')->count());
        $this->assertCount(UzqrDesk::PROBLEMS_PER_HOUR, $this->sentTo(self::ADMINS));

        // The codes' allowance is its own: a fault asked in a chat right after still alerts.
        $this->employee();
        $this->create = [['error' => ['error_code' => 1001, 'message' => 'Auth failed']], 401];
        $this->bot('10000 uzqr');
        $this->assertCount(UzqrDesk::PROBLEMS_PER_HOUR + 1, $this->sentTo(self::ADMINS));

        // An hour later the codes may alert again.
        $this->travel(61)->minutes();
        $late = UzqrInvoice::create(['external_id' => 'EXT99', 'invoice_id' => 'INV99', 'amount' => 10000, 'status' => 'pending', 'source' => 'bot', 'chat_id' => '7005']);
        $desk->check($late);
        $this->assertCount(UzqrDesk::PROBLEMS_PER_HOUR + 2, $this->sentTo(self::ADMINS));
    }

    public function test_a_group_that_is_the_admin_chat_gets_only_the_detailed_message(): void
    {
        $this->env(array_keys(self::ENV));
        $this->employee();
        $this->create = [['error' => ['error_code' => 1001, 'message' => 'Auth failed']], 401];

        $this->group('10000 uzqr', 7005, self::ADMINS);
        $got = $this->sentTo(self::ADMINS);
        $this->assertCount(1, $got);
        $this->assertStringContainsString('Auth failed', $got[0]);
        $this->assertStringNotContainsString('kod yaratilmadi', $got[0]);

        // With no alerts chat the sales chat is the admins' chat: same rule.
        config(['services.telegram.alert_chat_id' => null]);
        $this->group('10000 uzqr', 7005, '-100555');
        $got = $this->sentTo('-100555');
        $this->assertCount(1, $got);
        $this->assertStringContainsString('Auth failed', $got[0]);

        // Any other group: the plain line there, the details to the admins.
        $this->group('10000 uzqr', 7005, -1009001);
        $this->assertSame(['UzQR: kod yaratilmadi / код не создан.'], $this->sentTo('-1009001'));
        $this->assertCount(2, $this->sentTo('-100555'));
    }
}
