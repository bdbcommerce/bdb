@extends('admin.layout')
@section('title', 'UzQR settings')
@section('heading', 'UzQR — Settings')

@php
    $input = 'w-full border border-slate-300 rounded-lg px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-slate-400';
    $card = 'bg-white border border-slate-200 rounded-xl p-6 space-y-4';
    $h = 'text-xs font-semibold text-slate-500 uppercase tracking-wide';
    $hint = 'text-xs text-slate-400 mt-1';
    $check = 'size-4 rounded border-slate-300 text-slate-900 focus:ring-slate-400';
    $env = fn (string $name) => \App\Models\UzqrSetting::fromEnv($name);
    $locked = 'bg-slate-100 text-slate-500 cursor-not-allowed';
    $envHint = fn (string $name) => 'Set in .env ('.\App\Models\UzqrSetting::ENV[$name].'). Change it there.';
    // After a validation error the form comes back as it was sent: a box nobody ticked sends nothing.
    $sent = session()->hasOldInput();
    $builtin = $sent ? (array) old('builtin_icons', []) : $settings->builtinIcons();
    $oldIds = fn (string $field) => array_map('strval', array_filter((array) old($field, []), 'is_scalar'));
    $source = $settings->keySource();
@endphp

@section('content')
<div class="w-full space-y-6">
    <div class="bg-white border border-slate-200 rounded-xl p-6 text-sm text-slate-600 space-y-2">
        <p><b class="text-slate-900">What this is.</b> One of our people writes the amount and "uzqr" in Telegram — <span class="font-mono text-slate-900">10000 sumga uzqr</span> — and the bot posts a UzQR payment code for that amount in the same chat. The list of codes and payments: <a href="{{ route('admin.uzqr.index') }}" class="underline hover:text-slate-900">UzQR payments</a>.</p>
        @if($missing)
            <p class="text-slate-900 font-medium" role="status">Not working yet — missing: {{ implode(', ', $missing) }}.</p>
        @else
            <form method="POST" action="{{ route('admin.uzqr.test') }}" class="flex flex-wrap items-center gap-3">
                @csrf
                <span>The connection details are filled in.</span>
                <button class="border border-slate-300 bg-white text-slate-700 text-xs font-medium rounded-lg px-3 py-1.5 hover:bg-slate-50">Test the connection</button>
            </form>
        @endif
    </div>

    <form method="POST" action="{{ route('admin.uzqr-settings.update') }}" enctype="multipart/form-data" class="space-y-6">
        @csrf @method('PUT')

        <div class="{{ $card }}">
            <h2 class="{{ $h }}">Connection</h2>
            <label class="flex items-center gap-2 text-sm text-slate-700">
                <input type="hidden" name="enabled" value="0">
                <input type="checkbox" name="enabled" value="1" @checked(old('enabled', $settings->enabled)) class="{{ $check }}"> UzQR payment codes are switched on
            </label>
            <div class="grid gap-4 sm:grid-cols-2">
                <div>
                    <label for="api_key" class="block text-sm font-medium text-slate-700 mb-1">API key (token)</label>
                    @if($env('key'))
                        <input type="text" id="api_key" value="••••••••••••" disabled aria-describedby="api_key_hint" class="{{ $input }} {{ $locked }} font-mono">
                        <p id="api_key_hint" class="{{ $hint }}">{{ $envHint('key') }} The key itself is never shown.</p>
                    @else
                        <input type="password" id="api_key" name="api_key" autocomplete="new-password" maxlength="500" placeholder="{{ $source ? 'Leave empty to keep the current key' : 'Paste the key from the UzQR cabinet' }}" class="{{ $input }} font-mono">
                        <p class="{{ $hint }}">{{ $source === 'settings' ? 'A key is saved here (encrypted). It is never shown again.' : 'No key yet. Create one in the UzQR cabinet and paste it here.' }}</p>
                    @endif
                    @if($settings->storedKey() !== null)
                        <label class="mt-2 inline-flex items-center gap-2 text-xs text-slate-600"><input type="checkbox" name="remove_key" value="1" class="{{ $check }}"> Remove the saved key</label>
                    @endif
                </div>
                <div>
                    <label for="base_url" class="block text-sm font-medium text-slate-700 mb-1">UzQR API address</label>
                    @if($env('base_url'))
                        <input type="text" id="base_url" value="{{ config('services.uzqr.base_url') }}" disabled aria-describedby="base_url_hint" class="{{ $input }} {{ $locked }}">
                        <p id="base_url_hint" class="{{ $hint }}">{{ $envHint('base_url') }}</p>
                    @else
                        <input type="url" id="base_url" name="base_url" value="{{ old('base_url', $settings->base_url) }}" maxlength="200" placeholder="https://…" class="{{ $input }}">
                        <p class="{{ $hint }}">Starts with https://, without /api/v1/pos. UzQR gives it with the key.</p>
                    @endif
                </div>
                <div>
                    <label for="inn" class="block text-sm font-medium text-slate-700 mb-1">Company INN</label>
                    @if($env('inn'))
                        <input type="text" id="inn" value="{{ config('services.uzqr.inn') }}" disabled aria-describedby="inn_hint" class="{{ $input }} {{ $locked }} font-mono">
                        <p id="inn_hint" class="{{ $hint }}">{{ $envHint('inn') }}</p>
                    @else
                        <input type="text" id="inn" name="inn" value="{{ old('inn', $settings->inn) }}" maxlength="14" inputmode="numeric" placeholder="9 digits (PINFL: 14)" class="{{ $input }} font-mono">
                    @endif
                </div>
                <div>
                    <label for="fiscal_module" class="block text-sm font-medium text-slate-700 mb-1">Fiscal module number</label>
                    @if($env('fiscal_module'))
                        <input type="text" id="fiscal_module" value="{{ config('services.uzqr.fiscal_module') }}" disabled aria-describedby="fiscal_module_hint" class="{{ $input }} {{ $locked }} font-mono">
                        <p id="fiscal_module_hint" class="{{ $hint }}">{{ $envHint('fiscal_module') }}</p>
                    @else
                        <input type="text" id="fiscal_module" name="fiscal_module" value="{{ old('fiscal_module', $settings->fiscal_module) }}" maxlength="14" placeholder="14 letters and digits" class="{{ $input }} font-mono">
                        <p class="{{ $hint }}">UzQR requires it on every invoice.</p>
                    @endif
                </div>
            </div>
        </div>

        <div class="{{ $card }}">
            <h2 class="{{ $h }}">Text under the code</h2>
            <div>
                <label for="comment" class="block text-sm font-medium text-slate-700 mb-1">Comment</label>
                <textarea id="comment" name="comment" rows="3" maxlength="300" class="{{ $input }}" placeholder="To'lov uchun QR kodni skanerlang.&#10;Отсканируйте QR-код для оплаты.">{{ old('comment', $settings->comment) }}</textarea>
                <p class="{{ $hint }}">Shown to the payer under the first line, which is always "UzQR · amount so'm". Empty = the two lines shown in grey. Up to 300 characters.</p>
            </div>
        </div>

        <div class="{{ $card }}">
            <h2 class="{{ $h }}">Icon in the centre</h2>
            <label class="flex items-center gap-2 text-sm text-slate-700">
                <input type="hidden" name="icons_enabled" value="0">
                <input type="checkbox" name="icons_enabled" value="1" @checked(old('icons_enabled', $settings->icons_enabled)) class="{{ $check }}"> Put an icon in the centre of each code — a different one each time, picked at random from those ticked below
            </label>
            <fieldset>
                <legend class="text-sm font-medium text-slate-700 mb-2">Built-in icons</legend>
                <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-3">
                    @foreach(\App\Services\Uzqr\UzqrQr::BUILTIN as $key => $label)
                        <label class="flex flex-col items-center gap-2 border border-slate-200 rounded-lg p-3 text-xs text-slate-700 hover:bg-slate-50">
                            <img src="{{ route('admin.uzqr-settings.icon', $key) }}" alt="" width="64" height="64" loading="lazy" class="size-16">
                            <span class="inline-flex items-center gap-2"><input type="checkbox" name="builtin_icons[]" value="{{ $key }}" @checked(in_array($key, (array) $builtin, true)) class="{{ $check }}"> {{ $label }}</span>
                        </label>
                    @endforeach
                </div>
            </fieldset>
            <fieldset>
                <legend class="text-sm font-medium text-slate-700 mb-2">Your icons</legend>
                @if($icons->isNotEmpty())
                    <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-3 mb-3">
                        @foreach($icons as $icon)
                            <div class="flex flex-col items-center gap-2 border border-slate-200 rounded-lg p-3 text-xs text-slate-700">
                                <img src="{{ route('admin.uzqr-settings.icon', $icon->id) }}" alt="" width="64" height="64" loading="lazy" class="size-16 object-contain">
                                <span class="max-w-full truncate" title="{{ $icon->name }}">{{ $icon->name }}</span>
                                <label class="inline-flex items-center gap-2"><input type="checkbox" name="active_icons[]" value="{{ $icon->id }}" aria-label="Use {{ $icon->name }}" @checked($sent ? in_array((string) $icon->id, $oldIds('active_icons'), true) : $icon->is_active) class="{{ $check }}"> Use</label>
                                <label class="inline-flex items-center gap-2 text-slate-500"><input type="checkbox" name="remove_icons[]" value="{{ $icon->id }}" aria-label="Delete {{ $icon->name }}" @checked($sent && in_array((string) $icon->id, $oldIds('remove_icons'), true)) class="{{ $check }}"> Delete</label>
                            </div>
                        @endforeach
                    </div>
                @endif
                <label for="new_icons" class="block text-sm text-slate-700 mb-1">Add pictures</label>
                <input type="file" id="new_icons" name="new_icons[]" multiple accept="image/png,image/jpeg,image/webp" class="block w-full text-sm text-slate-600 file:mr-3 file:rounded-lg file:border file:border-slate-300 file:bg-white file:px-3 file:py-1.5 file:text-xs file:font-medium file:text-slate-700">
                <p class="{{ $hint }}">PNG, JPG or WebP, up to 1 MB each, up to {{ \App\Models\UzqrIcon::MAX }} in all. Simple dark pictures on a light background scan best; a square shape fits best.</p>
            </fieldset>
        </div>

        <div class="{{ $card }}">
            <h2 class="{{ $h }}">QR picture</h2>
            <div class="grid gap-4 sm:grid-cols-3">
                <div>
                    <label for="icon_percent" class="block text-sm font-medium text-slate-700 mb-1">Icon size, % of the width</label>
                    <input type="number" id="icon_percent" name="icon_percent" min="10" max="22" required value="{{ old('icon_percent', $settings->iconPercent()) }}" class="{{ $input }}">
                    <p class="{{ $hint }}">10–22, of the code without its border. A bigger icon is harder to scan.</p>
                </div>
                <div>
                    <label for="scale" class="block text-sm font-medium text-slate-700 mb-1">Picture size (dot size, pixels)</label>
                    <input type="number" id="scale" name="scale" min="5" max="16" required value="{{ old('scale', $settings->scale()) }}" class="{{ $input }}">
                    <p class="{{ $hint }}">5–16. 10 gives a picture of about 500–700 pixels.</p>
                </div>
                <div>
                    <label for="margin" class="block text-sm font-medium text-slate-700 mb-1">White border (dots)</label>
                    <input type="number" id="margin" name="margin" min="2" max="8" required value="{{ old('margin', $settings->margin()) }}" class="{{ $input }}">
                    <p class="{{ $hint }}">2–8. Scanners need at least 4 on a dark background.</p>
                </div>
            </div>
            <div class="flex flex-wrap items-start gap-4">
                <img src="{{ route('admin.uzqr-settings.preview') }}?v={{ $settings->updated_at?->timestamp }}" alt="Sample QR code with the saved settings" width="224" height="224" class="size-56 border border-slate-200 rounded-lg">
                <p class="text-xs text-slate-500 max-w-sm">A sample with the <b>saved</b> settings — save first to see a change; reload for another icon. It is not a payment code. Before using a new icon, scan a real code once with a banking app.</p>
            </div>
        </div>

        <div class="{{ $card }}">
            <h2 class="{{ $h }}">Limits</h2>
            <div class="grid gap-4 sm:grid-cols-3">
                <div>
                    <label for="min_amount" class="block text-sm font-medium text-slate-700 mb-1">Smallest amount, so'm</label>
                    <input type="number" id="min_amount" name="min_amount" min="1" step="0.01" value="{{ old('min_amount', $settings->min_amount !== null ? (float) $settings->min_amount : null) }}" placeholder="{{ number_format((float) config('services.uzqr.min_amount'), 0, '.', ' ') }}" class="{{ $input }}">
                </div>
                <div>
                    <label for="max_amount" class="block text-sm font-medium text-slate-700 mb-1">Largest amount, so'm</label>
                    <input type="number" id="max_amount" name="max_amount" min="1" step="0.01" value="{{ old('max_amount', $settings->max_amount !== null ? (float) $settings->max_amount : null) }}" placeholder="{{ number_format((float) config('services.uzqr.max_amount'), 0, '.', ' ') }}" class="{{ $input }}">
                </div>
                <div>
                    <label for="daily_limit" class="block text-sm font-medium text-slate-700 mb-1">Codes a day, everyone together</label>
                    <input type="number" id="daily_limit" name="daily_limit" min="1" max="100000" value="{{ old('daily_limit', $settings->daily_limit) }}" placeholder="{{ (int) config('services.uzqr.daily_limit') }}" class="{{ $input }}">
                </div>
            </div>
            <p class="{{ $hint }}">Empty = the value shown in grey. One person can ask for at most {{ \App\Services\Uzqr\UzqrDesk::PER_HOUR }} codes an hour.</p>
        </div>

        <button class="bg-slate-900 text-white text-sm font-medium rounded-lg px-5 py-2.5 hover:bg-slate-700">Save</button>
    </form>

    <div class="bg-white border border-slate-200 rounded-xl overflow-hidden" id="latest">
        <div class="px-6 py-4 flex flex-wrap items-center gap-3 border-b border-slate-100">
            <h2 class="{{ $h }}">Latest payment codes</h2>
            <a href="{{ route('admin.uzqr.index') }}" class="ml-auto text-xs font-medium text-slate-700 underline hover:text-slate-900">All {{ $total }} — UzQR payments</a>
        </div>
        @if($latest->isEmpty())
            <p class="px-6 py-8 text-sm text-slate-500 text-center">No UzQR payment codes yet</p>
        @else
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead>
                        <tr class="text-left text-xs text-slate-500">
                            <th scope="col" class="px-6 py-2 font-medium">Created</th>
                            <th scope="col" class="px-3 py-2 font-medium text-right">Amount, so'm</th>
                            <th scope="col" class="px-3 py-2 font-medium">Status</th>
                            <th scope="col" class="px-3 py-2 font-medium">Asked by</th>
                            <th scope="col" class="px-3 py-2 font-medium">Fiscal receipt</th>
                            <th scope="col" class="px-6 py-2 font-medium">Note</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($latest as $invoice)
                            <tr class="border-t border-slate-100 align-top">
                                <td class="px-6 py-2 whitespace-nowrap text-slate-600">{{ $invoice->created_at->timezone('Asia/Tashkent')->format('d.m.Y H:i') }}</td>
                                <td class="px-3 py-2 whitespace-nowrap text-right font-semibold text-slate-900">{{ $invoice->amountText() }}</td>
                                <td class="px-3 py-2 whitespace-nowrap"><span class="text-[11px] font-medium rounded-full px-2 py-0.5 {{ ['paid' => 'bg-slate-900 text-white', 'pending' => 'border border-slate-400 text-slate-700'][$invoice->status] ?? 'border border-slate-200 text-slate-500' }}">{{ $invoice->statusLabel() }}</span></td>
                                <td class="px-3 py-2 text-slate-600">{{ $invoice->requested_by_name ?: '—' }}</td>
                                <td class="px-3 py-2 whitespace-nowrap text-slate-600">{{ $invoice->status !== 'paid' ? '—' : ($invoice->receipt_sent_at ? 'Sent '.$invoice->receipt_sent_at->timezone('Asia/Tashkent')->format('d.m.Y H:i') : 'Not sent yet') }}</td>
                                <td class="px-6 py-2 text-xs text-slate-600 wrap-anywhere min-w-40">{{ $invoice->error ?: ($invoice->paid_at ? 'paid '.$invoice->paid_at->timezone('Asia/Tashkent')->format('d.m.Y H:i') : '') }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
</div>
@endsection
