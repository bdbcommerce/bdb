<?php

namespace Tests\Feature;

use App\Models\TelegramUser;
use App\Models\User;
use App\Models\UzqrIcon;
use App\Models\UzqrInvoice;
use App\Models\UzqrSetting;
use App\Services\Uzqr\UzqrClient;
use App\Services\Uzqr\UzqrQr;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Settings → UzQR: the key and connection, the comment, the icons for the centre of the code, its look, limits. */
class UzqrSettingsTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'hook-secret';

    private function admin(): User
    {
        return User::factory()->create(['is_admin' => true]);
    }

    private function form(array $data = []): array
    {
        return $data + ['enabled' => 1, 'icons_enabled' => 1, 'icon_percent' => 20, 'scale' => 10, 'margin' => 4];
    }

    public function test_the_key_is_saved_encrypted_and_never_shown(): void
    {
        $admin = $this->admin();
        $this->assertNotSame([], app(UzqrClient::class)->missing());
        $this->actingAs($admin)->get(route('admin.uzqr-settings.edit'))->assertOk()->assertSee('API key (token)')->assertSee('Not working yet')->assertSee('Built-in icons');

        $this->actingAs($admin)->put(route('admin.uzqr-settings.update'), $this->form(['api_key' => 'super-secret-key-1', 'base_url' => 'https://api.uzqr.test/', 'inn' => '301234567',
            'fiscal_module' => 'AB123456789012', 'comment' => "Rahmat!\r\nBDB", 'builtin_icons' => ['barcode', 'rfid'], 'min_amount' => 5000, 'max_amount' => 2000000, 'daily_limit' => 50]))
            ->assertSessionHasNoErrors()->assertRedirect(route('admin.uzqr-settings.edit'));

        $settings = UzqrSetting::current();
        $this->assertSame(['https://api.uzqr.test', '301234567', 'AB123456789012', "Rahmat!\nBDB", ['barcode', 'rfid'], 'super-secret-key-1', 'settings'],
            [$settings->base_url, $settings->inn, $settings->fiscal_module, $settings->comment, $settings->builtinIcons(), $settings->credential('key'), $settings->keySource()]);
        $this->assertStringNotContainsString('super-secret-key-1', (string) DB::table('uzqr_settings')->value('api_key'));
        $this->assertSame([], app(UzqrClient::class)->missing());
        $this->assertStringNotContainsString('super-secret-key-1', json_encode($settings->toArray()));
        $this->actingAs($admin)->get(route('admin.uzqr-settings.edit'))->assertOk()->assertDontSee('super-secret-key-1')->assertSee('Test the connection')->assertSee('A key is saved here');

        // An empty key field keeps the key; the tick removes it; the switch turns everything off.
        $this->actingAs($admin)->put(route('admin.uzqr-settings.update'), $this->form(['base_url' => 'https://api.uzqr.test', 'inn' => '301234567', 'fiscal_module' => 'AB123456789012']));
        $this->assertSame('super-secret-key-1', UzqrSetting::current()->credential('key'));
        $this->actingAs($admin)->put(route('admin.uzqr-settings.update'), $this->form(['enabled' => 0, 'base_url' => 'https://api.uzqr.test', 'inn' => '301234567', 'fiscal_module' => 'AB123456789012']));
        $this->assertStringContainsString('switch', implode(' ', app(UzqrClient::class)->missing()));
        $this->actingAs($admin)->put(route('admin.uzqr-settings.update'), $this->form(['remove_key' => 1]));
        $this->assertNull(UzqrSetting::current()->storedKey());
    }

    public function test_wrong_values_are_refused_and_only_admins_get_in(): void
    {
        $admin = $this->admin();
        foreach ([['base_url' => 'http://api.uzqr.test'], ['base_url' => 'https://user:pw@api.uzqr.test'], ['base_url' => 'https://api.uzqr.test/?x=1'], ['inn' => '12ab'], ['fiscal_module' => 'short'],
            ['api_key' => 'has space in it'], ['api_key' => "key\nX-Header: 1"], ['icon_percent' => 60], ['scale' => 99], ['margin' => 0], ['builtin_icons' => ['../x']],
            ['max_amount' => 100, 'min_amount' => 5000], ['comment' => str_repeat('a', 301)], ['daily_limit' => 0]] as $bad) {
            $this->actingAs($admin)->put(route('admin.uzqr-settings.update'), $this->form($bad))->assertSessionHasErrors(array_key_first($bad) === 'builtin_icons' ? 'builtin_icons.0' : array_key_first($bad));
        }
        $this->assertNull(UzqrSetting::current()->base_url);

        foreach ([['get', 'admin.uzqr-settings.edit', []], ['put', 'admin.uzqr-settings.update', []], ['get', 'admin.uzqr-settings.preview', []], ['get', 'admin.uzqr-settings.icon', ['barcode']]] as [$verb, $name, $args]) {
            $this->actingAs(User::factory()->create())->{$verb}(route($name, $args))->assertRedirect();
        }
    }

    public function test_icons_are_uploaded_cleaned_switched_and_deleted(): void
    {
        Storage::fake('local');
        $admin = $this->admin();
        $this->actingAs($admin)->put(route('admin.uzqr-settings.update'), $this->form(['new_icons' => [
            UploadedFile::fake()->createWithContent('fake.png', '<?php echo 1; ?>'),
        ]]))->assertSessionHasErrors('new_icons.0');
        $this->assertSame(0, UzqrIcon::count());
        $this->actingAs($admin)->put(route('admin.uzqr-settings.update'), $this->form(['new_icons' => [UploadedFile::fake()->image('Zebra-logo.png', 600, 300)]]))->assertSessionHasNoErrors();

        $icon = UzqrIcon::sole();
        $this->assertSame(['Zebra-logo', true], [$icon->name, $icon->is_active]);
        $this->assertTrue($icon->hasSafePath());
        [$w, $h] = getimagesizefromstring($icon->contents());
        $this->assertSame([240, 120], [$w, $h]); // made smaller, re-drawn as PNG
        $this->actingAs($admin)->get(route('admin.uzqr-settings.icon', $icon->id))->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->actingAs($admin)->get(route('admin.uzqr-settings.icon', 'barcode'))->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->actingAs($admin)->get(route('admin.uzqr-settings.icon', 'nothing'))->assertNotFound();
        $this->actingAs($admin)->get(route('admin.uzqr-settings.icon', 99999))->assertNotFound();

        // Not ticked "Use" → switched off; ticked "Delete" → the row and the file go.
        $this->actingAs($admin)->put(route('admin.uzqr-settings.update'), $this->form());
        $this->assertFalse($icon->refresh()->is_active);
        $path = $icon->path;
        $this->actingAs($admin)->put(route('admin.uzqr-settings.update'), $this->form(['remove_icons' => [$icon->id]]));
        $this->assertSame(0, UzqrIcon::count());
        Storage::disk('local')->assertMissing($path);
    }

    public function test_the_picture_has_an_icon_in_the_centre_only_when_switched_on(): void
    {
        $settings = UzqrSetting::current();
        $centre = function (string $png): array {
            $im = imagecreatefromstring($png);
            $mid = intdiv(imagesx($im), 2);
            $dark = 0;
            // Black QR dots fill about half of any area; inside the white plate's edge there are none.
            $box = (int) round((imagesx($im) - 2 * 10 * 4) * 0.20); // 20 % of the code without its border
            $edge = intdiv($box, 2) + (int) round($box * 0.04);
            for ($i = -$edge; $i <= $edge; $i += 2) {
                foreach ([[$mid + $i, $mid - $edge], [$mid + $i, $mid + $edge], [$mid - $edge, $mid + $i], [$mid + $edge, $mid + $i]] as [$x, $y]) {
                    $dark += (imagecolorat($im, $x, $y) & 0xFF) < 128 ? 1 : 0;
                }
            }

            return [imagesx($im), $dark];
        };
        foreach (array_keys(UzqrQr::BUILTIN) as $key) {
            $this->assertStringStartsWith("\x89PNG", UzqrQr::builtin($key), $key);
        }

        $settings->update(['icons_enabled' => true, 'builtin_icons' => ['barcode']]);
        [, $ring] = $centre(app(UzqrQr::class)->render('https://pay.uzqr.test/q/INV123', $settings));
        $this->assertSame(0, $ring, 'a white plate holds the icon');

        $settings->update(['icons_enabled' => false]);
        [$plain, $dots] = $centre(app(UzqrQr::class)->render('https://pay.uzqr.test/q/INV123', $settings));
        $this->assertGreaterThan(10, $dots, 'no icon: the centre is ordinary QR dots');

        // No icon ticked at all: a plain code, not an error. The size follows the dot size.
        $settings->update(['icons_enabled' => true, 'builtin_icons' => [], 'scale' => 5]);
        [$small, $dots] = $centre(app(UzqrQr::class)->render('https://pay.uzqr.test/q/INV123', $settings));
        $this->assertGreaterThan(10, $dots);
        $this->assertLessThan($plain, $small);

        $this->actingAs($this->admin())->get(route('admin.uzqr-settings.preview'))->assertOk()->assertHeader('Content-Type', 'image/png');
    }

    public function test_the_saved_settings_are_used_for_a_real_code(): void
    {
        config(['services.telegram.bot_token' => '123:abc', 'services.telegram.webhook_secret' => self::SECRET, 'services.telegram.chat_id' => '-100555',
            'services.uzqr.fiscal_module' => 'ENV12345678901']);
        Http::fake([
            '*/api/v1/pos/invoice/create' => Http::response(['invoice_id' => 'INV123', 'qr_text' => 'https://pay.uzqr.test/q/INV123']),
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 900]]),
        ]);
        $this->actingAs($this->admin())->put(route('admin.uzqr-settings.update'), $this->form(['api_key' => 'saved-key-123', 'base_url' => 'https://api.uzqr.test', 'inn' => '301234567',
            'comment' => 'Rahmat! BDB', 'min_amount' => 5000]))->assertSessionHasNoErrors();
        TelegramUser::create(['telegram_id' => '7001', 'name' => 'Aziz', 'locale' => 'ru', 'contact_type' => 'employee']);
        $send = fn (int $id, string $text) => $this->postJson('/telegram/webhook', ['update_id' => $id, 'message' => ['message_id' => $id, 'date' => now()->getTimestamp(), 'text' => $text,
            'chat' => ['id' => -1009001, 'type' => 'supergroup', 'title' => 'Team'], 'from' => ['id' => 7001, 'first_name' => 'Aziz']]], ['X-Telegram-Bot-Api-Secret-Token' => self::SECRET])->assertOk();

        $send(1, '2000 uzqr'); // below the saved minimum
        $this->assertSame(0, UzqrInvoice::count());
        $send(2, '10000 uzqr');

        // The saved address, INN and key; the fiscal module still from .env.
        $create = Http::recorded(fn (Request $r) => str_contains($r->url(), 'invoice/create'))->first()[0];
        $this->assertStringStartsWith('https://api.uzqr.test/api/v1/pos/', $create->url());
        [$inn, $digest, $time] = explode(':', $create->header('Auth')[0]);
        $this->assertSame(['301234567', sha1($time.'saved-key-123'), 'ENV12345678901'], [$inn, $digest, $create->data()['fiscal_module']]);
        $photo = Http::recorded(fn (Request $r) => str_contains($r->url(), '/sendPhoto'))->first()[0]->body();
        $this->assertStringContainsString("UzQR · 10 000 so'm", $photo);
        $this->assertStringContainsString('Rahmat! BDB', $photo);
        $this->assertStringNotContainsString('skanerlang', $photo);
    }

    public function test_details_set_in_env_are_shown_locked_and_win_over_saved_ones(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin)->put(route('admin.uzqr-settings.update'), $this->form(['api_key' => 'saved-key-123', 'base_url' => 'https://api.uzqr.test', 'inn' => '301234567', 'fiscal_module' => 'AB123456789012']))->assertSessionHasNoErrors();
        config(['services.uzqr.base_url' => 'https://env.uzqr.test', 'services.uzqr.inn' => '111111111', 'services.uzqr.key' => 'env-key-12345']);

        // The .env values are in use; the fiscal module, not in .env, is still the saved one.
        $settings = UzqrSetting::current();
        $this->assertSame(['https://env.uzqr.test', '111111111', 'env-key-12345', 'AB123456789012', 'env'],
            [$settings->credential('base_url'), $settings->credential('inn'), $settings->credential('key'), $settings->credential('fiscal_module'), $settings->keySource()]);

        // Shown, disabled and without a name; the key only as dots.
        $html = $this->actingAs($admin)->get(route('admin.uzqr-settings.edit'))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/<input type="text" id="base_url" value="https:\/\/env\.uzqr\.test" disabled(?![^>]*name=)[^>]*>/', $html);
        $this->assertMatchesRegularExpression('/<input type="text" id="inn" value="111111111" disabled(?![^>]*name=)[^>]*>/', $html);
        $this->assertMatchesRegularExpression('/<input type="text" id="api_key" value="•+" disabled(?![^>]*name=)[^>]*>/u', $html);
        $this->assertMatchesRegularExpression('/<input type="text" id="fiscal_module" name="fiscal_module" value="AB123456789012"/', $html);
        $this->assertStringContainsString('Set in .env (UZQR_INN). Change it there.', $html);
        $this->assertStringNotContainsString('env-key-12345', $html);
        $this->assertStringNotContainsString('saved-key-123', $html);

        // Whatever is posted for a locked field changes nothing; an unlocked one is saved.
        $this->actingAs($admin)->put(route('admin.uzqr-settings.update'), $this->form(['api_key' => 'forced-key-999', 'base_url' => 'https://other.uzqr.test', 'inn' => '222222222', 'fiscal_module' => 'CD123456789012']))->assertSessionHasNoErrors();
        $settings = UzqrSetting::current();
        $this->assertSame(['https://api.uzqr.test', '301234567', 'saved-key-123', 'CD123456789012'], [$settings->base_url, $settings->inn, $settings->storedKey(), $settings->fiscal_module]);

        // Without the .env lines the saved values are used again.
        config(['services.uzqr.base_url' => null, 'services.uzqr.inn' => null, 'services.uzqr.key' => null]);
        $this->assertSame(['https://api.uzqr.test', 'saved-key-123', 'settings'], [$settings->credential('base_url'), $settings->credential('key'), $settings->keySource()]);
    }
}
