@extends('admin.layout')
@section('title', 'Sales assistant')
@section('heading', 'Sales assistant — Settings')

@php
    $input = 'w-full border border-slate-300 rounded-lg px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-slate-400';
    $days = array_map('intval', (array) old('work_days', $settings->workDays()));
    $num = fn (string $name, string $label, string $hint, int $min, int $max) => compact('name', 'label', 'hint', 'min', 'max');
@endphp

@section('content')
<div class="w-full space-y-6">
    <div class="bg-white border border-slate-200 rounded-xl p-6 text-sm text-slate-600 space-y-2">
        <p><b class="text-slate-900">What it does.</b> For every customer message the AI reads the earlier conversations, finds related questions and prepares an answer. The <b>consultant</b> gets it in the bot chat and sends it, corrects it (text or voice) or answers personally. <b>Nothing the AI writes reaches a customer without this approval.</b> For a new customer the AI first asks the consultant how to handle them.</p>
        <p>Step by step it collects a picture of the customer's business — company, INN, location, VAT, what they produce, what they buy and what we can offer. The consultant confirms the facts before they are saved in <a href="{{ route('admin.clients.index') }}" class="underline">Companies</a>. When a customer wants to be contacted later, a <a href="{{ route('admin.client-reminders.index') }}" class="underline">reminder</a> is planned.</p>
        @php $consultantId = \App\Services\SalesAssistant\ConsultantDesk::consultantId(); $consultant = $consultantId ? \App\Models\TelegramUser::where('telegram_id', $consultantId)->first() : null; @endphp
        @php $groupId = \App\Services\SalesAssistant\ConsultantDesk::groupId(); $group = $groupId ? \App\Models\TelegramChat::where('chat_id', $groupId)->first() : null; @endphp
        @if ($groupId)
            <p>Approval group: <b class="text-slate-900">{{ $group?->title ?: $groupId }}</b> ({{ $groupId }}, set in .env). The cards go there; any member of the group may send or correct an answer, by the buttons or by replying to the card. Keep the group private (no public link) and only your own people in it.</p>
            @if (! $group || $group->isGone())
                <p class="rounded-lg border border-amber-300 bg-amber-50 text-amber-800 px-3 py-2">The bot {{ $group ? 'is no longer in' : 'has not seen' }} this group{{ $group ? '' : ' yet' }}: add it there and write a message, or the cards cannot be delivered.</p>
            @endif
        @elseif (filled(config('services.telegram.group_id')))
            <p class="rounded-lg border border-amber-300 bg-amber-50 text-amber-800 px-3 py-2"><b>TELEGRAM_GROUP_ID</b> in .env is not a group ID (it must start with a minus), so it is ignored.</p>
        @endif
        @if ($groupId && ! $consultantId)
        @elseif (! $consultantId)
            <p class="rounded-lg border border-amber-300 bg-amber-50 text-amber-800 px-3 py-2"><b>No consultant is set:</b> the AI prepares and sends nothing. Put the person's Telegram ID in <code>TELEGRAM_CONSULTANT_ID</code> in .env, or a group's ID in <code>TELEGRAM_GROUP_ID</code>.</p>
        @elseif (! $groupId && ! $consultant?->bot_chat_at)
            <p class="rounded-lg border border-amber-300 bg-amber-50 text-amber-800 px-3 py-2"><b>Consultant {{ $consultantId }}</b> has not opened the bot yet: ask them to press /start, or the cards cannot reach them.</p>
        @else
            <p>Consultant: <b class="text-slate-900">{{ $consultant?->displayName() ?? $consultantId }}</b> ({{ $consultantId }}, TELEGRAM_CONSULTANT_ID in .env).</p>
        @endif
    </div>

    <form method="POST" action="{{ route('admin.sales-assistant.update') }}" class="bg-white border border-slate-200 rounded-xl p-6 space-y-6">
        @csrf @method('PUT')

        <div class="grid gap-5 sm:grid-cols-2">
            @foreach (['bot_mode' => 'Telegram bot chat', 'business_mode' => 'Premium-account (Business) chats'] as $field => $label)
                <div>
                    <label for="{{ $field }}" class="block text-sm font-medium text-slate-700 mb-1">{{ $label }}</label>
                    <select id="{{ $field }}" name="{{ $field }}" class="{{ $input }}">
                        @foreach (\App\Models\SalesAssistantSetting::MODES as $value => $name)
                            <option value="{{ $value }}" @selected(old($field, $settings->{$field}) === $value)>{{ $name }}</option>
                        @endforeach
                    </select>
                    @error($field)<p class="text-xs text-red-600 mt-1">{{ $message }}</p>@enderror
                </div>
            @endforeach
        </div>

        <fieldset class="space-y-3">
            <legend class="text-sm font-medium text-slate-700">Working hours (Tashkent time)</legend>
            <div class="flex flex-wrap gap-x-4 gap-y-1">
                @foreach (\App\Models\SalesAssistantSetting::DAYS as $d => $name)
                    <label class="flex items-center gap-2 text-sm text-slate-700">
                        <input type="checkbox" name="work_days[]" value="{{ $d }}" @checked(in_array($d, $days, true)) class="rounded border-slate-300"> {{ $name }}
                    </label>
                @endforeach
            </div>
            @error('work_days')<p class="text-xs text-red-600">{{ $message }}</p>@enderror
            <div class="flex flex-wrap items-center gap-2 text-sm text-slate-700">
                <label for="work_start" class="sr-only">Start</label>
                <input id="work_start" type="time" name="work_start" value="{{ old('work_start', $settings->work_start) }}" class="border border-slate-300 rounded-lg px-3 py-2 text-sm">
                <span>–</span>
                <label for="work_end" class="sr-only">End</label>
                <input id="work_end" type="time" name="work_end" value="{{ old('work_end', $settings->work_end) }}" class="border border-slate-300 rounded-lg px-3 py-2 text-sm">
            </div>
            @error('work_start')<p class="text-xs text-red-600">{{ $message }}</p>@enderror
            @error('work_end')<p class="text-xs text-red-600">{{ $message }}</p>@enderror
            <div class="max-w-xl">
                <label for="off_hours_mode" class="block text-sm font-medium text-slate-700 mb-1">Outside working hours</label>
                <select id="off_hours_mode" name="off_hours_mode" class="{{ $input }}">
                    @foreach (\App\Models\SalesAssistantSetting::OFF_HOURS_MODES as $value => $name)
                        <option value="{{ $value }}" @selected(old('off_hours_mode', $settings->offHoursMode()) === $value)>{{ $name }}</option>
                    @endforeach
                </select>
                <p class="text-xs text-slate-400 mt-1">The note is sent once per closed period in the customer's language, e.g. “{{ $settings->offHoursNote('en') }}”. It is the only text sent without the consultant.</p>
                @error('off_hours_mode')<p class="text-xs text-red-600 mt-1">{{ $message }}</p>@enderror
            </div>
            <div class="max-w-xl">
                <label for="holidays" class="block text-sm font-medium text-slate-700 mb-1">Holidays and days off (one per line)</label>
                <textarea id="holidays" name="holidays" rows="5" maxlength="5000" placeholder="2027-01-01 New Year&#10;2027-03-20 – 2027-03-23 Navruz&#10;09.05.2027 Remembrance Day" class="{{ $input }} font-mono">{{ old('holidays', $settings->holidays) }}</textarea>
                <p class="text-xs text-slate-400 mt-1">A date (2027-03-21 or 21.03.2027) or a range up to 31 days, then the name. These days are off hours all day: the note says the office is closed for the holiday, reminders and expert questions wait, and the AI knows the next 60 days' holidays.</p>
                @error('holidays')<p class="text-xs text-red-600 mt-1">{{ $message }}</p>@enderror
            </div>
            <input type="hidden" name="morning_summary" value="0">
            <label class="flex items-start gap-2 text-sm text-slate-700">
                <input type="checkbox" name="morning_summary" value="1" @checked(old('morning_summary', $settings->morning_summary)) class="mt-0.5 rounded border-slate-300">
                <span><span class="font-medium">Morning summary to the sales chat</span>
                    <span class="block text-xs text-slate-400">When the office opens: who wrote while it was closed, what they want, whether the AI answered and who still waits, and the new requests — with links. Nothing is sent when nobody wrote.</span></span>
            </label>
        </fieldset>

        <div class="grid gap-5 sm:grid-cols-2 lg:grid-cols-4">
            @foreach ([
                $num('close_after_hours', 'Close incomplete after (hours)', 'The request closes as incomplete; the manager still gets what was collected.', 1, 168),
                $num('follow_up_days', 'Remind later after (days)', 'When a customer agreed to hear from us later without naming a day. The consultant approves the message.', 1, 90),
                $num('expert_remind_minutes', 'Expert reminder after (minutes)', 'An expert who has not answered the AI\'s question gets one reminder (working time only).', 5, 480) + ['value' => $settings->expertRemindMinutes()],
                $num('expert_escalate_minutes', 'To the main admin after (minutes)', 'Still no answer: the question goes to the main admin (working time only).', 10, 960) + ['value' => $settings->expertEscalateMinutes()],
                $num('lead_remind_minutes', 'Request not taken — remind after (minutes)', 'Nobody tapped "I take it" (or marked it handled): the main admin is reminded in the bot (working time only).', 5, 480) + ['value' => $settings->leadRemindMinutes()],
                $num('large_order_sum', 'Large order from (sum)', 'Catalog prices × quantity: from this total the AI confirms the request and hands it to a manager at once. 0 = off.', 0, 100000000000) + ['value' => $settings->largeOrderSum()],
            ] as $f)
                <div>
                    <label for="{{ $f['name'] }}" class="block text-sm font-medium text-slate-700 mb-1">{{ $f['label'] }}</label>
                    <input id="{{ $f['name'] }}" type="number" name="{{ $f['name'] }}" min="{{ $f['min'] }}" max="{{ $f['max'] }}" value="{{ old($f['name'], $f['value'] ?? $settings->{$f['name']}) }}" class="{{ $input }}">
                    <p class="text-xs text-slate-400 mt-1">{{ $f['hint'] }}</p>
                    @error($f['name'])<p class="text-xs text-red-600 mt-1">{{ $message }}</p>@enderror
                </div>
            @endforeach
        </div>

        <div class="grid gap-5 sm:grid-cols-2">
            <div>
                <label for="model" class="block text-sm font-medium text-slate-700 mb-1">AI model</label>
                <select id="model" name="model" class="{{ $input }}">
                    @foreach (\App\Models\SalesAssistantSetting::MODELS as $value => $name)
                        <option value="{{ $value }}" @selected(old('model', $settings->model) === $value)>{{ $name }}</option>
                    @endforeach
                </select>
                <p class="text-xs text-slate-400 mt-1">Uses ANTHROPIC_API_KEY. Every customer message is a paid request.</p>
                @error('model')<p class="text-xs text-red-600 mt-1">{{ $message }}</p>@enderror
            </div>
            <div>
                <label for="employee_ids" class="block text-sm font-medium text-slate-700 mb-1">More employees (Telegram IDs or @usernames)</label>
                <x-admin.chat-picker name="employee_ids" kind="people" separator="newline" rows="3" maxlength="3000" :value="old('employee_ids', $settings->employee_ids)" placeholder="123456789 or @aziz_sales — one per line" :class="$input" />
                <p class="text-xs text-slate-400 mt-1">For staff who never wrote to the bot. Others: set the type “Employee” on their page in Customers → Contacts.</p>
                @error('employee_ids')<p class="text-xs text-red-600 mt-1">{{ $message }}</p>@enderror
            </div>
        </div>

        <fieldset class="border-t border-slate-100 pt-6 space-y-4">
            <legend class="text-sm font-semibold text-slate-900">Employees</legend>
            <div class="max-w-md">
                <label for="employee_roles" class="block text-sm font-medium text-slate-700 mb-1">Employee roles (one per line)</label>
                <textarea id="employee_roles" name="employee_roles" rows="6" maxlength="2000" class="{{ $input }}">{{ old('employee_roles', implode("\n", $settings->employeeRoles())) }}</textarea>
                <p class="text-xs text-slate-400 mt-1">Offered on an employee's page (Sales, Support, Finance, CEO…).</p>
                @error('employee_roles')<p class="text-xs text-red-600 mt-1">{{ $message }}</p>@enderror
            </div>
        </fieldset>

        <div class="border-t border-slate-100 pt-6">
            <input type="hidden" name="reorder_hints" value="0">
            <label class="flex items-start gap-2 text-sm text-slate-700">
                <input type="checkbox" name="reorder_hints" value="1" @checked(old('reorder_hints', $settings->reorder_hints)) class="mt-0.5 rounded border-slate-300">
                <span><span class="font-medium">Reorder hints to the sales chat</span>
                    <span class="block text-xs text-slate-400">Once a day: "Ali usually orders ribbons about every 30 days — last order 36 days ago" (from the order history; a manager decides to write).</span></span>
            </label>
        </div>

        <fieldset class="border-t border-slate-100 pt-6 space-y-3">
            <legend class="text-sm font-semibold text-slate-900">Data sent to Claude</legend>
            <input type="hidden" name="claude_data_section" value="1">
            <p class="text-xs text-slate-500">Every customer message the AI answers is one request to the Claude API (Anthropic). It always contains the conversation, the prompts, the knowledge, the website data and the catalog prices this customer may see. Untick what should stay on our server. The weekly and daily sales reports always hide phones; experts never see them.</p>
            @foreach (\App\Models\SalesAssistantSetting::CLAUDE_DATA as $key => [$label, $help])
                <label class="flex items-start gap-2 text-sm text-slate-700">
                    <input type="checkbox" name="claude_data[{{ $key }}]" value="1" @checked(old('claude_data_section') ? old('claude_data.'.$key) : $settings->sendsToClaude($key)) class="mt-0.5 rounded border-slate-300">
                    <span><span class="font-medium">{{ $label }}</span><span class="block text-xs text-slate-400">{{ $help }}</span></span>
                </label>
            @endforeach
        </fieldset>

        <div class="flex justify-end">
            <button type="submit" class="bg-slate-900 text-white text-sm font-medium rounded-lg px-5 py-2.5 hover:bg-slate-700 transition-colors">Save settings</button>
        </div>
    </form>

    <div class="grid gap-6">
        @foreach (['Employees — never talked to' => [$employees, 'employees']] as $title => [$list, $filter])
            <div class="bg-white border border-slate-200 rounded-xl p-6 text-sm" data-list="{{ $filter }}">
                <h2 class="text-xs font-semibold text-slate-500 uppercase tracking-wide mb-3">{{ $title }}</h2>
                @forelse ($list as $u)
                    <a href="{{ route('admin.telegram-users.show', $u) }}" class="block py-1 underline text-slate-700">{{ $u->displayName() }}</a>
                @empty
                    <p class="text-slate-500">Nobody yet. Tick it on a user's page in <a href="{{ route('admin.telegram-users.index') }}" class="underline">Customers → Contacts</a>.</p>
                @endforelse
                @if ($list->isNotEmpty())
                    <a href="{{ route('admin.telegram-users.index', ['filter' => $filter]) }}" class="inline-block mt-2 text-xs text-slate-500 underline">Show in Users</a>
                @endif
            </div>
        @endforeach
    </div>
</div>
@endsection
