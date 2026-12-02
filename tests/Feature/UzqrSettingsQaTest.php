<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\UzqrIcon;
use App\Models\UzqrInvoice;
use App\Models\UzqrSetting;
use App\Services\Uzqr\UzqrQr;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** QA of Settings → UzQR and Sales → UzQR payments: rendering, old input, icons, uploads, the QR picture, menu. */
class UzqrSettingsQaTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['is_admin' => true]);
    }

    private function form(array $data = []): array
    {
        return $data + ['enabled' => 1, 'icons_enabled' => 1, 'icon_percent' => 20, 'scale' => 10, 'margin' => 4];
    }

    private function save(User $admin, array $data = [])
    {
        return $this->actingAs($admin)->from(route('admin.uzqr-settings.edit'))->put(route('admin.uzqr-settings.update'), $this->form($data));
    }

    /** Values of the ticked checkboxes named $name on the page. @return list<string> */
    private function ticked(string $html, string $name): array
    {
        preg_match_all('/<input type="checkbox" name="'.preg_quote($name, '/').'" value="([^"]*)"([^>]*)>/', $html, $m, PREG_SET_ORDER);

        return collect($m)->filter(fn ($x) => str_contains($x[2], 'checked'))->map(fn ($x) => $x[1])->values()->all();
    }

    /** Fields with a validation error in the session (read without the framework assertion, so the next page still shows them). @return list<string> */
    private function errorKeys(): array
    {
        $errors = session('errors');

        return is_array($errors) ? array_keys($errors['default']['messages'] ?? []) : ($errors ? $errors->getBag('default')->keys() : []);
    }

    private function png(int $w, int $h, ?callable $draw = null): string
    {
        $im = imagecreatetruecolor($w, $h);
        imagefill($im, 0, 0, imagecolorallocate($im, 255, 255, 255));
        $draw && $draw($im);
        ob_start();
        imagepng($im);

        return (string) ob_get_clean();
    }

    private function upload(string $name, string $bytes): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, $bytes);
    }

    private function breadcrumb(string $html): string
    {
        preg_match('/<nav aria-label="Breadcrumb">(.*?)<\/nav>/s', $html, $m);

        return trim(preg_replace('/\s+/', ' ', strip_tags($m[1] ?? '')));
    }

    private function openGroups(string $html): array
    {
        preg_match_all('/<ul id="nav-group-([a-z-]+)"([^>]*)>/', $html, $m, PREG_SET_ORDER);

        return collect($m)->reject(fn ($x) => str_contains($x[2], 'x-cloak'))->map(fn ($x) => $x[1])->values()->all();
    }

    public function test_guests_and_non_admins_are_kept_out_of_both_pages(): void
    {
        foreach (['admin.uzqr-settings.edit', 'admin.uzqr-settings.preview', 'admin.uzqr.index'] as $name) {
            $this->get(route($name))->assertRedirect(route('admin.login'));
        }
        $user = User::factory()->create();
        foreach (['admin.uzqr-settings.edit', 'admin.uzqr-settings.preview', 'admin.uzqr.index'] as $name) {
            $this->assertNotSame(200, $this->actingAs($user)->get(route($name))->getStatusCode(), $name);
        }
    }

    public function test_the_empty_settings_page_shows_the_defaults(): void
    {
        $html = $this->actingAs($this->admin())->get(route('admin.uzqr-settings.edit'))->assertOk()->getContent();

        $this->assertSame(['1'], $this->ticked($html, 'enabled'));
        $this->assertSame(['1'], $this->ticked($html, 'icons_enabled'));
        $this->assertSame(array_keys(UzqrQr::BUILTIN), $this->ticked($html, 'builtin_icons[]'));
        foreach (['icon_percent' => 20, 'scale' => 10, 'margin' => 4] as $field => $value) {
            $this->assertMatchesRegularExpression('/name="'.$field.'"[^>]*value="'.$value.'"/', $html);
        }
        // Every control has a label; the key is a password field with no value.
        foreach (['api_key', 'base_url', 'inn', 'fiscal_module', 'comment', 'new_icons', 'icon_percent', 'scale', 'margin', 'min_amount', 'max_amount', 'daily_limit'] as $id) {
            $this->assertStringContainsString('for="'.$id.'"', $html, $id);
            $this->assertStringContainsString('id="'.$id.'"', $html, $id);
        }
        $this->assertMatchesRegularExpression('/<input type="password" id="api_key"(?![^>]*value=)[^>]*>/', $html);
        $this->assertStringNotContainsString('remove_key', $html); // nothing saved yet
    }

    public function test_old_input_is_kept_after_a_validation_error_and_the_key_is_not_echoed(): void
    {
        $admin = $this->admin();
        $this->save($admin, ['enabled' => 0, 'icons_enabled' => 0, 'base_url' => 'http://not-https.example.uz', 'inn' => '301234567', 'fiscal_module' => 'AB123456789012',
            'comment' => 'Рахмат! Toʻlov uchun', 'api_key' => 'typed-secret-key-9', 'icon_percent' => 15, 'scale' => 7, 'margin' => 6, 'min_amount' => 5000, 'daily_limit' => 40])
            ->assertRedirect(route('admin.uzqr-settings.edit'));
        $this->assertContains('base_url', $this->errorKeys());

        $html = $this->actingAs($admin)->get(route('admin.uzqr-settings.edit'))->assertOk()->getContent();
        $this->assertStringContainsString('value="http://not-https.example.uz"', $html);
        $this->assertStringContainsString('role="alert"', $html);
        $this->assertStringContainsString('value="301234567"', $html);
        $this->assertStringContainsString('value="AB123456789012"', $html);
        $this->assertStringContainsString('Рахмат! Toʻlov uchun</textarea>', $html);
        $this->assertSame([], $this->ticked($html, 'enabled'));
        $this->assertSame([], $this->ticked($html, 'icons_enabled'));
        foreach (['icon_percent' => 15, 'scale' => 7, 'margin' => 6, 'min_amount' => 5000, 'daily_limit' => 40] as $field => $value) {
            $this->assertMatchesRegularExpression('/name="'.$field.'"[^>]*value="'.$value.'"/', $html, $field);
        }
        $this->assertStringNotContainsString('typed-secret-key-9', $html);
        $this->assertNull(UzqrSetting::current()->storedKey(), 'nothing is saved on an error');
    }

    public function test_unticking_every_builtin_icon_stays_unticked_after_save_and_reload(): void
    {
        $admin = $this->admin();
        $this->assertNull(UzqrSetting::current()->builtin_icons); // never saved = all
        $this->save($admin)->assertSessionHasNoErrors(); // no builtin_icons[] in the request at all

        $this->assertSame([], UzqrSetting::current()->builtin_icons);
        $this->assertSame([], UzqrSetting::current()->builtinIcons());
        $html = $this->actingAs($admin)->get(route('admin.uzqr-settings.edit'))->assertOk()->getContent();
        $this->assertSame([], $this->ticked($html, 'builtin_icons[]'));
        $this->assertSame(['1'], $this->ticked($html, 'icons_enabled'));

        // Ticking two again shows exactly those two.
        $this->save($admin, ['builtin_icons' => ['rfid', 'box']])->assertSessionHasNoErrors();
        $this->assertSame(['rfid', 'box'], $this->ticked($this->actingAs($admin)->get(route('admin.uzqr-settings.edit'))->getContent(), 'builtin_icons[]'));
    }

    public function test_unticked_builtin_icons_stay_unticked_after_a_validation_error(): void
    {
        $admin = $this->admin();
        $this->save($admin, ['builtin_icons' => ['barcode', 'label']])->assertSessionHasNoErrors();

        // The admin unticks both and makes a mistake elsewhere: the form must come back as it was sent.
        $this->save($admin, ['scale' => 99]);
        $this->assertContains('scale', $this->errorKeys());
        $html = $this->actingAs($admin)->get(route('admin.uzqr-settings.edit'))->getContent();
        $this->assertSame([], $this->ticked($html, 'builtin_icons[]'), 'the page shows the saved icons again instead of what was sent');
    }

    public function test_an_uploaded_icons_use_tick_is_saved_and_kept_after_a_validation_error(): void
    {
        Storage::fake('local');
        $admin = $this->admin();
        $this->save($admin, ['new_icons' => [UploadedFile::fake()->image('logo.png', 200, 200)]])->assertSessionHasNoErrors();
        $icon = UzqrIcon::sole();
        $page = fn () => $this->actingAs($admin)->get(route('admin.uzqr-settings.edit'))->getContent();
        $this->assertSame([(string) $icon->id], $this->ticked($page(), 'active_icons[]')); // new = in use

        $this->save($admin)->assertSessionHasNoErrors(); // "Use" unticked
        $this->assertFalse($icon->refresh()->is_active);
        $this->assertSame([], $this->ticked($page(), 'active_icons[]'));

        $this->save($admin, ['active_icons' => [$icon->id]])->assertSessionHasNoErrors();
        $this->assertSame([(string) $icon->id], $this->ticked($page(), 'active_icons[]'));

        // Unticked together with a mistake: nothing is saved, but the form shows what was sent.
        $this->save($admin, ['margin' => 0]);
        $this->assertContains('margin', $this->errorKeys());
        $this->assertTrue($icon->refresh()->is_active);
        $this->assertSame([], $this->ticked($page(), 'active_icons[]'), 'the "Use" tick ignores the old input');
    }

    public function test_a_largest_amount_alone_is_accepted(): void
    {
        $admin = $this->admin();
        $this->save($admin, ['max_amount' => 2000000])->assertSessionHasNoErrors();
        $this->assertSame(2000000.0, (float) UzqrSetting::current()->max_amount);

        $this->save($admin, ['min_amount' => 5000, 'max_amount' => 5000])->assertSessionHasNoErrors();
        $this->save($admin, ['min_amount' => 5000, 'max_amount' => 4999])->assertSessionHasErrors('max_amount');
    }

    public function test_upload_edge_cases(): void
    {
        Storage::fake('local');
        $admin = $this->admin();

        // No file at all, and an empty file field: fine.
        $this->save($admin)->assertSessionHasNoErrors();
        $this->assertSame(0, UzqrIcon::count());

        // More than 10 at once.
        $this->save($admin, ['new_icons' => array_map(fn ($i) => UploadedFile::fake()->image("i$i.png", 64, 64), range(1, 11))])->assertSessionHasErrors('new_icons');
        $this->assertSame(0, UzqrIcon::count());

        // Over 1 MB.
        $this->save($admin, ['new_icons' => [UploadedFile::fake()->image('big.png', 64, 64)->size(1100)]])->assertSessionHasErrors('new_icons.0');
        $this->assertSame(0, UzqrIcon::count());

        // Not a picture, named .png; a PDF; an SVG.
        foreach (['fake.png' => '<?php echo 1; ?>', 'doc.png' => "%PDF-1.4\n%âãÏÓ\n", 'x.svg' => '<svg xmlns="http://www.w3.org/2000/svg" width="64" height="64"><script>alert(1)</script></svg>'] as $name => $bytes) {
            $response = $this->save($admin, ['new_icons' => [$this->upload($name, $bytes)]]);
            $this->assertTrue($response->getSession()->has('errors'), $name);
            $this->assertSame(0, UzqrIcon::count(), $name);
        }
        $this->assertSame([], Storage::disk('local')->allFiles('uzqr-icons'));

        // Too small and too large in pixels.
        foreach ([[8, 8], [4001, 20]] as [$w, $h]) {
            $response = $this->save($admin, ['new_icons' => [$this->upload('size.png', $this->png($w, $h))]]);
            $this->assertTrue($response->getSession()->has('errors'), "$w x $h");
            $this->assertSame(0, UzqrIcon::count(), "$w x $h");
        }
    }

    public function test_transparent_palette_and_animated_pngs_become_plain_pictures_on_white(): void
    {
        Storage::fake('local');
        $admin = $this->admin();

        // Truecolor with an alpha channel: a black disc on a fully transparent background.
        $alpha = imagecreatetruecolor(100, 100);
        imagealphablending($alpha, false);
        imagesavealpha($alpha, true);
        imagefill($alpha, 0, 0, imagecolorallocatealpha($alpha, 0, 0, 0, 127));
        imagefilledellipse($alpha, 50, 50, 40, 40, imagecolorallocatealpha($alpha, 0, 0, 0, 0));
        ob_start();
        imagepng($alpha);
        $alphaPng = (string) ob_get_clean();

        // Palette picture with a transparent colour.
        $palette = imagecreate(100, 100);
        $clear = imagecolorallocate($palette, 0, 255, 0);
        imagecolortransparent($palette, $clear);
        imagefilledellipse($palette, 50, 50, 40, 40, imagecolorallocate($palette, 0, 0, 0));
        ob_start();
        imagepng($palette);
        $palettePng = (string) ob_get_clean();

        // "Animated": an acTL chunk in front of the picture data (readers that do not know APNG show the first frame).
        $actl = pack('N', 8).($body = 'acTL'.pack('NN', 2, 0)).pack('N', crc32($body));
        $apng = substr_replace($alphaPng, $actl, strpos($alphaPng, 'IDAT') - 4, 0);

        $this->save($admin, ['new_icons' => [$this->upload('alpha.png', $alphaPng), $this->upload('palette.png', $palettePng), $this->upload('anim.png', $apng)]])->assertSessionHasNoErrors();
        $this->assertSame(3, UzqrIcon::count());
        foreach (UzqrIcon::all() as $icon) {
            $im = imagecreatefromstring($icon->contents());
            $corner = imagecolorsforindex($im, imagecolorat($im, 2, 2));
            $centre = imagecolorsforindex($im, imagecolorat($im, 50, 50));
            $this->assertSame([255, 255, 255, 0], [$corner['red'], $corner['green'], $corner['blue'], $corner['alpha']], $icon->name.': the transparent part is white');
            $this->assertLessThan(40, $centre['red'], $icon->name.': the drawing is kept');
            $this->assertStringNotContainsString('acTL', $icon->contents());
        }
    }

    public function test_the_limit_of_icons_and_long_or_strange_file_names(): void
    {
        Storage::fake('local');
        $admin = $this->admin();
        for ($i = 0; $i < UzqrIcon::MAX - 1; $i++) {
            UzqrIcon::create(['name' => "Icon $i", 'path' => 'uzqr-icons/'.str_pad((string) $i, 40, 'a').'.png', 'is_active' => true]);
        }
        $all = UzqrIcon::pluck('id')->all();

        // Two more: the first fits (30), the second is refused with a message; the others keep their ticks.
        $long = str_repeat('Этикетка-', 20).'<b>"x"<b>';
        $this->save($admin, ['active_icons' => $all, 'new_icons' => [$this->upload($long.'.png', $this->png(64, 64)), UploadedFile::fake()->image('over.png', 64, 64)]])
            ->assertRedirect(route('admin.uzqr-settings.edit'));
        $this->assertContains('new_icons', $this->errorKeys());
        $this->assertSame(UzqrIcon::MAX, UzqrIcon::count());
        $this->assertSame(UzqrIcon::MAX, UzqrIcon::where('is_active', true)->count());

        $new = UzqrIcon::orderByDesc('id')->first();
        $this->assertSame(100, mb_strlen($new->name));
        $this->assertStringStartsWith('Этикетка-', $new->name);
        $this->assertStringNotContainsString('<', $new->name);

        $html = $this->actingAs($admin)->get(route('admin.uzqr-settings.edit'))->assertOk()->getContent();
        $this->assertStringContainsString('1 picture was not added', $html);
        $this->assertStringContainsString('<span class="max-w-full truncate" title="'.e($new->name).'">', $html); // a long name cannot widen the card
        $this->assertCount(UzqrIcon::MAX, $this->ticked($html, 'active_icons[]'));

        // Deleting one and adding one in the same save works at the limit.
        $this->save($admin, ['active_icons' => $all, 'remove_icons' => [$all[0]], 'new_icons' => [UploadedFile::fake()->image('swap.png', 64, 64)]])->assertSessionHasNoErrors();
        $this->assertSame(UzqrIcon::MAX, UzqrIcon::count());
        $this->assertNull(UzqrIcon::find($all[0]));
    }

    public function test_every_builtin_icon_sits_centred_on_a_white_plate_and_the_code_still_reads(): void
    {
        $settings = UzqrSetting::current();
        $text = 'https://pay.uzqr.test/q/'.str_repeat('INV1234567890', 8); // about as long as a real payment string
        $reader = fn (string $png) => (string) (new QRCode(new QROptions(['readerUseImagickIfAvailable' => false])))->readFromBlob($png);
        $dark = fn ($im, int $x, int $y) => (imagecolorat($im, $x, $y) & 0xFF) < 128;

        foreach (array_keys(UzqrQr::BUILTIN) as $key) {
            // The icon itself: 240 px, only near-black and white (and the greys between them), something drawn.
            $icon = imagecreatefromstring(UzqrQr::builtin($key));
            $this->assertSame([240, 240], [imagesx($icon), imagesy($icon)], $key);
            $ink = 0;
            for ($y = 0; $y < 240; $y += 4) {
                for ($x = 0; $x < 240; $x += 4) {
                    $c = imagecolorsforindex($icon, imagecolorat($icon, $x, $y));
                    $this->assertLessThan(30, max($c['red'], $c['green'], $c['blue']) - min($c['red'], $c['green'], $c['blue']), "$key is monochrome");
                    $ink += $c['red'] < 128 ? 1 : 0;
                }
            }
            $this->assertGreaterThan(150, $ink, "$key has a drawing");
            $this->assertFalse($dark($icon, 2, 2), "$key has a white background");

            $settings->update(['icons_enabled' => true, 'builtin_icons' => [$key], 'icon_percent' => 20, 'scale' => 10, 'margin' => 4]);
            $png = app(UzqrQr::class)->render($text, $settings);
            $im = imagecreatefromstring($png);
            $size = imagesx($im);
            $mid = intdiv($size, 2);
            $this->assertSame($size, imagesy($im));

            // The white plate: its ring (just outside the icon box) has no dark dot, on all four sides, symmetrically.
            $box = (int) round(($size - 2 * 10 * 4) * 0.20); // 20 % of the code without its border (dot 10 × border 4)
            $edge = intdiv($box, 2) + (int) round($box * 0.04);
            for ($i = -$edge; $i <= $edge; $i += 2) {
                foreach ([[$mid + $i, $mid - $edge], [$mid + $i, $mid + $edge], [$mid - $edge, $mid + $i], [$mid + $edge, $mid + $i]] as [$x, $y]) {
                    $this->assertFalse($dark($im, $x, $y), "$key: plate ring at $x,$y");
                }
            }
            // Something is drawn inside the box.
            $inside = 0;
            for ($y = $mid - intdiv($box, 2); $y <= $mid + intdiv($box, 2); $y += 2) {
                for ($x = $mid - intdiv($box, 2); $x <= $mid + intdiv($box, 2); $x += 2) {
                    $inside += $dark($im, $x, $y) ? 1 : 0;
                }
            }
            $this->assertGreaterThan(20, $inside, "$key is drawn in the centre");

            // The three finder squares are whole: dark 7×7 frame, white ring, dark 3×3 core.
            $scale = 10;
            $first = 4 * $scale;
            $last = $size - 4 * $scale - 7 * $scale;
            foreach ([[$first, $first], [$last, $first], [$first, $last]] as [$fx, $fy]) {
                $at = fn (int $col, int $row) => $dark($im, $fx + $col * $scale + 5, $fy + $row * $scale + 5);
                $this->assertTrue($at(0, 0) && $at(6, 0) && $at(0, 6) && $at(6, 6) && $at(3, 0) && $at(0, 3), "$key: finder frame at $fx,$fy");
                $this->assertFalse($at(1, 1) || $at(5, 1) || $at(1, 5) || $at(5, 5), "$key: finder ring at $fx,$fy");
                $this->assertTrue($at(2, 2) && $at(3, 3) && $at(4, 4), "$key: finder core at $fx,$fy");
            }

            $this->assertSame($text, $reader($png), "$key: the code reads back");
        }

        // Icons off: an ordinary code that reads back, with dots in the centre.
        $settings->update(['icons_enabled' => false]);
        $png = app(UzqrQr::class)->render($text, $settings);
        $this->assertSame($text, $reader($png));
    }

    public function test_the_preview_reads_back_with_the_saved_look_and_with_icons_off(): void
    {
        $admin = $this->admin();
        $reader = fn (string $png) => (string) (new QRCode(new QROptions(['readerUseImagickIfAvailable' => false])))->readFromBlob($png);

        foreach ([['icons_enabled' => 1, 'builtin_icons' => ['printer'], 'icon_percent' => 22, 'scale' => 5, 'margin' => 2], ['icons_enabled' => 0, 'scale' => 16, 'margin' => 8],
            ['icons_enabled' => 1, 'scale' => 6, 'margin' => 3]] as $look) { // the last: icons on, none ticked
            $this->save($admin, $look)->assertSessionHasNoErrors();
            $response = $this->actingAs($admin)->get(route('admin.uzqr-settings.preview'))->assertOk()->assertHeader('Content-Type', 'image/png');
            $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
            [$w, $h] = getimagesizefromstring($response->getContent());
            $this->assertSame($w, $h);
            $this->assertSame(0, $w % $look['scale']);
            $this->assertSame('https://example.uz/uzqr-preview-not-a-payment', $reader($response->getContent()));
        }
    }

    public function test_the_payments_page_renders_empty_with_data_and_filtered(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin)->get(route('admin.uzqr.index'))->assertOk()->assertSee('No UzQR payment codes yet')->assertSee('Open UzQR settings');
        $this->actingAs($admin)->get(route('admin.uzqr.index', ['status' => 'paid']))->assertOk()->assertSee('Nothing in this list');
        $this->actingAs($admin)->get(route('admin.uzqr.index', ['status' => ['x']]))->assertOk();

        foreach (array_keys(UzqrInvoice::STATUSES) as $i => $status) {
            UzqrInvoice::create(['external_id' => 'QA'.$i, 'invoice_id' => $status === 'failed' ? null : 'INV'.$i, 'amount' => 10000.5 + $i, 'status' => $status, 'source' => 'group',
                'chat_id' => '-1009001', 'requested_by_name' => 'Азиз <b>O\'g\'li</b>', 'paid_at' => $status === 'paid' ? now() : null, 'card_no' => $status === 'paid' ? '8600****1234' : null,
                'error' => $status === 'failed' ? str_repeat('ОченьДлинноеСловоБезПробелов', 15) : null]);
        }
        $html = $this->actingAs($admin)->get(route('admin.uzqr.index'))->assertOk()->getContent();
        foreach (UzqrInvoice::STATUSES as $label) {
            $this->assertStringContainsString($label, $html);
        }
        $this->assertStringContainsString("10 000.50 so'm", $html);
        $this->assertStringNotContainsString('<b>O', $html); // names are escaped
        $this->assertStringContainsString('Check now', $html);
        $this->assertStringContainsString('for="receipt-', $html);
        $this->assertStringContainsString('break-words', $html); // a long error cannot widen the page on a phone

        $paid = $this->actingAs($admin)->get(route('admin.uzqr.index', ['status' => 'paid']))->assertOk()->getContent();
        $this->assertStringContainsString('8600****1234', $paid);
        $this->assertStringNotContainsString('Check now', $paid);

        // A wrong receipt link comes back with the error shown.
        $invoice = UzqrInvoice::where('status', 'paid')->sole();
        $this->actingAs($admin)->from(route('admin.uzqr.index'))->put(route('admin.uzqr.receipt', $invoice), ['receipt_url' => 'http://ofd.example.uz/x']);
        $this->assertContains('receipt_url', $this->errorKeys());
        $this->actingAs($admin)->get(route('admin.uzqr.index'))->assertSee('The receipt link must start with https://');
    }

    public function test_the_menu_highlights_both_uzqr_pages_and_the_invoice_settings_page(): void
    {
        $admin = $this->admin();
        foreach ([
            'admin.uzqr.index' => ['sales', 'UzQR payments'],
            'admin.uzqr-settings.edit' => ['system', 'Settings'],
            'admin.invoice-parser.edit' => ['system', 'Settings'],
            'admin.invoice-messages.index' => ['sales', 'Invoices'],
        ] as $route => [$group, $label]) {
            $html = $this->actingAs($admin)->get(route($route))->assertOk()->getContent();
            $this->assertSame([$group], $this->openGroups($html), $route);
            $this->assertStringEndsWith('/ '.$label, $this->breadcrumb($html), $route);
        }

        // The sidebar has one "Settings" item and no "UzQR" / "Invoice parser" settings items; both are cards of the hub,
        // and the invoice settings are still linked from Invoices.
        $dashboard = $this->actingAs($admin)->get(route('admin.dashboard'))->getContent();
        preg_match('/<nav class="flex-1[^>]*aria-label="Main".*?<\/nav>/s', $dashboard, $nav);
        $this->assertStringNotContainsString(route('admin.uzqr-settings.edit'), $nav[0]);
        $this->assertStringNotContainsString(route('admin.invoice-parser.edit'), $nav[0]);
        preg_match('/<ul id="nav-group-system".*?<\/ul>/s', $dashboard, $system);
        $this->assertStringContainsString('href="'.route('admin.settings.index').'"', $system[0]);
        $hub = $this->actingAs($admin)->get(route('admin.settings.index'))->assertOk()->getContent();
        $this->assertStringContainsString('href="'.route('admin.uzqr-settings.edit').'"', $hub);
        $this->assertStringContainsString('href="'.route('admin.invoice-parser.edit').'"', $hub);
        preg_match('/<ul id="nav-group-sales".*?<\/ul>/s', $dashboard, $reports);
        $this->assertStringContainsString('href="'.route('admin.uzqr.index').'"', $reports[0]);
        $this->assertStringContainsString(route('admin.invoice-parser.edit'), $this->actingAs($admin)->get(route('admin.invoice-messages.index'))->getContent());
    }

    public function test_settings_routes_are_not_taken_for_an_invoice(): void
    {
        $admin = $this->admin();
        // "settings" and "test" are never read as {uzqrInvoice}.
        $this->assertSame('admin.uzqr-settings.edit', app('router')->getRoutes()->match(request()->create('/admin/uzqr/settings', 'GET'))->getName());
        $this->assertSame('admin.uzqr-settings.update', app('router')->getRoutes()->match(request()->create('/admin/uzqr/settings', 'PUT'))->getName());
        $this->assertSame('admin.uzqr-settings.preview', app('router')->getRoutes()->match(request()->create('/admin/uzqr/settings/preview', 'GET'))->getName());
        $this->assertSame('admin.uzqr.test', app('router')->getRoutes()->match(request()->create('/admin/uzqr/test', 'POST'))->getName());
        $this->assertSame('admin.uzqr.check', app('router')->getRoutes()->match(request()->create('/admin/uzqr/settings/check', 'POST'))->getName());
        $this->actingAs($admin)->post('/admin/uzqr/settings/check')->assertNotFound(); // no invoice called "settings"
        $this->actingAs($admin)->get('/admin/uzqr/settings/icons/preview')->assertNotFound(); // not a built-in icon
    }

    public function test_the_settings_migration_goes_down_and_up_again(): void
    {
        $migration = require database_path('migrations/2026_12_01_110000_create_uzqr_settings_table.php');
        UzqrSetting::current();

        $migration->down();
        $this->assertFalse(Schema::hasTable('uzqr_settings'));
        $this->assertFalse(Schema::hasTable('uzqr_icons'));

        $migration->up();
        $this->assertTrue(Schema::hasColumns('uzqr_settings', ['enabled', 'base_url', 'inn', 'api_key', 'fiscal_module', 'comment', 'icons_enabled', 'builtin_icons', 'icon_percent', 'scale', 'margin', 'min_amount', 'max_amount', 'daily_limit']));
        $this->assertTrue(Schema::hasColumns('uzqr_icons', ['name', 'path', 'is_active']));
        $fresh = UzqrSetting::current();
        $this->assertSame([true, true, null, 20, 10, 4], [$fresh->enabled, $fresh->icons_enabled, $fresh->builtin_icons, $fresh->icon_percent, $fresh->scale, $fresh->margin]);
    }
}
