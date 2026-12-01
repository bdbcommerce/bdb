<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\UzqrIcon;
use App\Models\UzqrInvoice;
use App\Models\UzqrSetting;
use App\Services\Uzqr\UzqrClient;
use App\Services\Uzqr\UzqrQr;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** Settings → UzQR: the connection and its key, the comment under the code, the icons for the centre of the QR, its look, limits. */
class UzqrSettingController extends Controller
{
    public function edit(UzqrClient $client)
    {
        return view('admin.uzqr.settings', [
            'settings' => UzqrSetting::current(),
            'icons' => UzqrIcon::orderBy('id')->get(),
            'missing' => $client->missing(),
            'latest' => UzqrInvoice::orderByDesc('id')->limit(15)->get(),
            'total' => UzqrInvoice::count(),
        ]);
    }

    public function update(Request $request)
    {
        // A detail set in .env is locked: whatever is posted for it (an old tab, a hand-made request) is not even checked.
        foreach (['base_url' => 'base_url', 'inn' => 'inn', 'fiscal_module' => 'fiscal_module', 'key' => 'api_key'] as $name => $field) {
            if (UzqrSetting::fromEnv($name)) {
                $request->offsetUnset($field);
            }
        }
        $data = $request->validate([
            'enabled' => ['boolean'],
            'base_url' => ['nullable', 'string', 'max:200', fn (string $attribute, mixed $value, \Closure $fail) => UzqrClient::validUrl($value) || $fail('The address must be https:// and a public host name (not an IP address or an internal name), with no "?" part, e.g. https://api.example.uz')],
            'inn' => ['nullable', 'string', 'regex:/^(\d{9}|\d{14})\z/'],
            'api_key' => ['nullable', 'string', 'min:8', 'max:500', 'regex:/^[\x21-\x7E]+\z/'],
            'remove_key' => ['boolean'],
            'fiscal_module' => ['nullable', 'string', 'regex:/^[A-Za-z0-9]{14}\z/'],
            'comment' => ['nullable', 'string', 'max:300'],
            'icons_enabled' => ['boolean'],
            'builtin_icons' => ['nullable', 'array'],
            'builtin_icons.*' => ['string', 'in:'.implode(',', array_keys(UzqrQr::BUILTIN))],
            'active_icons' => ['nullable', 'array', 'max:'.UzqrIcon::MAX],
            'active_icons.*' => ['integer'],
            'remove_icons' => ['nullable', 'array', 'max:'.UzqrIcon::MAX],
            'remove_icons.*' => ['integer'],
            'new_icons' => ['nullable', 'array', 'max:10'],
            'new_icons.*' => ['file', 'max:1024', 'mimes:png,jpg,jpeg,webp', 'dimensions:min_width=16,min_height=16,max_width=4000,max_height=4000'],
            'icon_percent' => ['required', 'integer', 'min:10', 'max:22'],
            'scale' => ['required', 'integer', 'min:5', 'max:16'],
            'margin' => ['required', 'integer', 'min:2', 'max:8'],
            'min_amount' => ['nullable', 'numeric', 'min:1', 'max:999999999999'],
            'max_amount' => ['nullable', 'numeric', 'min:1', 'max:999999999999', Rule::when(filled($request->input('min_amount')), 'gte:min_amount')], // alone it is compared with nothing
            'daily_limit' => ['nullable', 'integer', 'min:1', 'max:100000'],
        ], [
            'inn.regex' => 'The INN is 9 digits (a PINFL is 14).',
            'fiscal_module.regex' => 'The fiscal module number is 14 letters and digits.',
            'api_key.regex' => 'The API key has no spaces or non-Latin characters.',
            'new_icons.*.mimes' => 'An icon is a PNG, JPG or WebP picture.',
            'new_icons.*.max' => 'An icon may be at most 1 MB.',
            'new_icons.*.dimensions' => 'An icon is 16 to 4000 pixels wide and high.',
            'max_amount.gte' => 'The largest amount cannot be below the smallest.',
        ]);

        $settings = UzqrSetting::current();
        $settings->fill([
            'enabled' => $request->boolean('enabled'),
            // A detail set in .env is locked in the form: whatever is posted for it is ignored, the saved value stays.
            'base_url' => UzqrSetting::fromEnv('base_url') ? $settings->base_url : (isset($data['base_url']) ? rtrim($data['base_url'], '/') : null),
            'inn' => UzqrSetting::fromEnv('inn') ? $settings->inn : ($data['inn'] ?? null),
            'fiscal_module' => UzqrSetting::fromEnv('fiscal_module') ? $settings->fiscal_module : ($data['fiscal_module'] ?? null),
            // One paragraph of plain text; control characters never reach a caption.
            'comment' => filled($data['comment'] ?? null) ? trim(preg_replace('/[^\P{C}\n]+/u', '', str_replace("\r", '', $data['comment'])) ?? '') ?: null : null,
            'icons_enabled' => $request->boolean('icons_enabled'),
            'builtin_icons' => array_values(array_unique($data['builtin_icons'] ?? [])),
            'icon_percent' => $data['icon_percent'], 'scale' => $data['scale'], 'margin' => $data['margin'],
            'min_amount' => $data['min_amount'] ?? null, 'max_amount' => $data['max_amount'] ?? null, 'daily_limit' => $data['daily_limit'] ?? null,
        ]);
        // The key is written only when a new one is typed; it is never shown again.
        if (filled($data['api_key'] ?? null) && ! UzqrSetting::fromEnv('key')) {
            $settings->api_key = $data['api_key'];
        } elseif ($request->boolean('remove_key')) {
            $settings->api_key = null;
        }
        $settings->save();

        // Uploaded icons: which are used, which are deleted, new ones.
        $remove = array_map('intval', $data['remove_icons'] ?? []);
        UzqrIcon::whereIn('id', $remove)->get()->each->delete();
        $active = array_map('intval', $data['active_icons'] ?? []);
        foreach (UzqrIcon::all() as $icon) {
            $icon->update(['is_active' => in_array($icon->id, $active, true)]);
        }
        $refused = 0;
        foreach ($request->file('new_icons', []) as $file) {
            $png = UzqrIcon::count() < UzqrIcon::MAX ? UzqrQr::normalise((string) file_get_contents($file->getRealPath())) : null;
            if ($png === null) {
                $refused++;

                continue;
            }
            $path = 'uzqr-icons/'.Str::random(40).'.png';
            Storage::disk('local')->put($path, $png);
            // The file's own name, as a label only.
            $name = trim(preg_replace('/[^\p{L}\p{N} ._-]+/u', ' ', pathinfo((string) $file->getClientOriginalName(), PATHINFO_FILENAME)) ?? '');
            UzqrIcon::create(['name' => mb_substr($name, 0, 100) ?: 'Icon', 'path' => $path, 'is_active' => true]);
        }

        $back = redirect()->route('admin.uzqr-settings.edit')->with('success', 'UzQR settings saved.');

        return $refused ? $back->withErrors(['new_icons' => $refused.' '.($refused === 1 ? 'picture was' : 'pictures were').' not added: not a readable picture of 16–4000 px, or the limit of '.UzqrIcon::MAX.' icons is reached.']) : $back;
    }

    /** A built-in or uploaded icon, for the settings page. */
    public function icon(string $icon)
    {
        $png = ctype_digit($icon) ? UzqrIcon::find((int) $icon)?->contents() : UzqrQr::builtin($icon);
        abort_if(! is_string($png) || $png === '', 404);

        return response($png, 200, ['Content-Type' => 'image/png', 'Cache-Control' => 'private, max-age=300', 'X-Content-Type-Options' => 'nosniff']);
    }

    /** A sample code with the saved look (a new random icon each time). It cannot be paid. */
    public function preview(UzqrQr $qr)
    {
        $png = $qr->render('https://example.uz/uzqr-preview-not-a-payment', UzqrSetting::current());
        abort_if($png === null, 500, 'The picture could not be drawn.');

        return response($png, 200, ['Content-Type' => 'image/png', 'Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff']);
    }
}
