@extends('admin.layout')
@section('title', $group->title ?: 'Telegram group')
@section('heading', $group->title ?: 'Telegram group')

@section('content')
@php
    $card = 'bg-white border border-slate-200 rounded-xl';
    $btn = 'border border-slate-300 bg-white text-slate-700 text-xs font-medium rounded-lg px-3 py-1.5 hover:bg-slate-50';
    $dark = 'bg-slate-900 text-white text-xs font-medium rounded-lg px-3 py-1.5 hover:bg-slate-700';
    $status = ['member' => 'Member', 'administrator' => 'Admin', 'creator' => 'Owner', 'restricted' => 'Restricted', 'left' => 'Removed / left', 'kicked' => 'Removed (banned)'];
@endphp

<a href="{{ route('admin.telegram-groups.index') }}" class="inline-block text-xs text-slate-500 hover:text-slate-900 mb-4">← All groups</a>

<div class="grid gap-4 lg:grid-cols-3">
    <div class="space-y-4 lg:col-span-2">
        {{-- Whose group it is. --}}
        <section class="{{ $card }} p-5">
            <h2 class="text-xs font-semibold text-slate-500 uppercase tracking-wide mb-3">Group type</h2>
            <form method="POST" action="{{ route('admin.telegram-groups.kind', $group) }}" class="flex flex-wrap items-center gap-2">
                @csrf @method('PUT')
                <label for="group-type" class="sr-only">Group type</label>
                <select id="group-type" name="group_type" class="min-w-0 flex-1 sm:flex-none sm:w-64 border border-slate-300 rounded-lg px-2 py-1.5 text-sm bg-white">
                    <option value="">Not assigned</option>
                    @foreach(\App\Models\TelegramChat::KINDS as $key => $label)<option value="{{ $key }}" @selected($group->group_type === $key)>{{ $label }}</option>@endforeach
                </select>
                <button class="{{ $dark }}">Save</button>
            </form>
            <p class="text-xs text-slate-400 mt-3">A client's group, a partner's (dealer's) group, or one of our own (staff) groups. Voice notes are transcribed only in a group that has a type.</p>
            @error('group_type')<p class="text-xs text-slate-800 mt-2" role="alert">{{ $message }}</p>@enderror
        </section>

        {{-- What the group is used for. --}}
        <section class="{{ $card }} p-5">
            <h2 class="text-xs font-semibold text-slate-500 uppercase tracking-wide mb-3">Used for</h2>
            @if($roles)
                <ul class="space-y-1.5 mb-4">
                    @foreach($roles as $role)
                        <li class="text-sm text-slate-700"><span class="font-medium text-slate-900">{{ \App\Models\TelegramChat::ROLE_NAMES[$role] }}</span> — {{ \Illuminate\Support\Str::after(\App\Models\TelegramChat::ROLES[$role], '— ') }}</li>
                    @endforeach
                </ul>
            @else
                <p class="text-sm text-slate-500 mb-4">Nothing special — an ordinary group{{ $group->is_recorded ? ' whose messages are recorded' : '' }}.</p>
            @endif
            <div class="flex flex-wrap gap-2">
                @foreach(\App\Models\TelegramChat::SETTABLE_ROLES as $role => $field)
                    @php $has = in_array($role, $roles, true); @endphp
                    <form method="POST" action="{{ route('admin.telegram-groups.role', $group) }}"
                          @if($role === 'invoice_source' && ! $has) onsubmit="return confirm('The bot will read invoice photos here, and the group\'s messages will no longer be recorded as conversations. Continue?')" @endif>
                        @csrf @method('PUT')
                        <input type="hidden" name="role" value="{{ $role }}">
                        <input type="hidden" name="on" value="{{ $has ? 0 : 1 }}">
                        <button class="{{ $btn }}">{{ $has ? 'Stop using as '.\App\Models\TelegramChat::ROLE_NAMES[$role] : 'Use as '.\App\Models\TelegramChat::ROLE_NAMES[$role] }}</button>
                    </form>
                @endforeach
            </div>
            <p class="text-xs text-slate-400 mt-3">The sales and alerts chats are set in .env (TELEGRAM_CHAT_ID / TELEGRAM_ALERT_CHAT_ID). All invoice settings: <a href="{{ route('admin.invoice-parser.edit') }}" class="underline hover:text-slate-700">Invoice parser → Settings</a>.</p>
        </section>

        {{-- The invoice source group: whose files are read and where the read invoices go. --}}
        @if(in_array('invoice_source', $roles, true))
            @php $allowed = $invoice->fromIds(); $chosen = old('senders', $allowed ? 'chosen' : 'all') === 'chosen'; $ticked = array_map('strval', array_filter((array) (old('senders') !== null ? old('from_ids', []) : $allowed), 'is_scalar')); $target = is_scalar($t = old('target_chat_id', $invoice->target_chat_id)) ? (string) $t : ''; $otherIds = is_string(old('other_ids')) ? old('other_ids') : ''; @endphp
            <section class="{{ $card }} p-5 scroll-mt-20" id="invoices">
                <h2 class="text-xs font-semibold text-slate-500 uppercase tracking-wide mb-3">Invoice reading</h2>
                @unless($invoice->enabled)<p class="text-sm text-slate-700 mb-3">The invoice parser is switched off (Invoice parser → Settings), so nothing is read now.</p>@endunless
                <form method="POST" action="{{ route('admin.telegram-groups.invoices', $group) }}" class="space-y-5" x-data="{ chosen: {{ $chosen ? 'true' : 'false' }} }">
                    @csrf @method('PUT')
                    <fieldset>
                        <legend class="text-sm font-medium text-slate-900">Whose photos and PDF files are read as invoices</legend>
                        <div class="mt-2 space-y-2">
                            <label class="flex items-center gap-2 text-sm text-slate-700"><input type="radio" name="senders" value="all" @checked(! $chosen) @change="chosen = false" class="size-4 border-slate-300 text-slate-900 focus:ring-slate-400"> Everyone in the group</label>
                            <label class="flex items-center gap-2 text-sm text-slate-700"><input type="radio" name="senders" value="chosen" @checked($chosen) @change="chosen = true" class="size-4 border-slate-300 text-slate-900 focus:ring-slate-400"> Only the people I tick</label>
                        </div>
                        <div class="mt-3 border border-slate-200 rounded-lg" x-show="chosen" @unless($chosen) x-cloak @endunless>
                            @if($invoicePeople)
                                <ul class="divide-y divide-slate-100 max-h-80 overflow-y-auto">
                                    @foreach($invoicePeople as $id => $p)
                                        <li><label class="flex flex-wrap items-center gap-x-3 gap-y-0.5 px-3 py-2 text-sm hover:bg-slate-50">
                                            <input type="checkbox" name="from_ids[]" value="{{ $id }}" @checked(in_array((string) $id, $ticked, true)) class="size-4 rounded border-slate-300 text-slate-900 focus:ring-slate-400">
                                            <span class="font-medium text-slate-900 break-words min-w-0">{{ $p['name'] }}</span>
                                            <span class="text-xs text-slate-400 font-mono">{{ $id }}</span>
                                            @if($p['invoices'])<span class="ml-auto text-xs text-slate-500">{{ $p['invoices'] }} {{ Str::plural('file', $p['invoices']) }} sent</span>@endif
                                        </label></li>
                                    @endforeach
                                </ul>
                            @else
                                <p class="px-3 py-3 text-sm text-slate-500">Nobody is known here yet: people appear after they post a photo or a file in the group. Until then, add their Telegram IDs below.</p>
                            @endif
                            <div class="px-3 py-3 border-t border-slate-100">
                                <label for="other-ids" class="block text-xs text-slate-500 mb-1">Someone not in the list — Telegram IDs, separated by commas</label>
                                <input id="other-ids" type="text" name="other_ids" value="{{ $otherIds }}" maxlength="500" placeholder="123456789, 987654321"
                                       class="w-full sm:max-w-md border border-slate-300 rounded-lg px-3 py-1.5 text-sm font-mono focus:outline-none focus:ring-2 focus:ring-slate-400">
                            </div>
                        </div>
                    </fieldset>
                    <div>
                        <label for="invoice-target" class="block text-sm font-medium text-slate-900">Send the read invoices to</label>
                        <select id="invoice-target" name="target_chat_id" class="mt-2 w-full sm:max-w-md border border-slate-300 rounded-lg px-2 py-1.5 text-sm bg-white">
                            <option value="">No group</option>
                            @if($target !== '' && ! $groupOptions->has($target))<option value="{{ $target }}" selected>{{ $target }}</option>@endif
                            @foreach($groupOptions as $id => $name)<option value="{{ $id }}" @selected($target === (string) $id)>{{ \Illuminate\Support\Str::limit($name, 60) }} · {{ $id }}</option>@endforeach
                        </select>
                        <p class="text-xs text-slate-400 mt-2">That group gets each invoice's photo, turned upright, and its summary (seller, items, total).</p>
                    </div>
                    <button class="{{ $dark }}">Save</button>
                </form>
            </section>
        @endif

        {{-- Companies. --}}
        <section class="{{ $card }}">
            <h2 class="text-xs font-semibold text-slate-500 uppercase tracking-wide px-5 pt-5 pb-3">Companies</h2>
            <ul class="divide-y divide-slate-100 text-sm">
                @forelse($links as $link)
                    <li class="flex flex-wrap items-center gap-2 px-5 py-2.5">
                        <a href="{{ route('admin.clients.show', $link->client) }}" class="font-medium text-slate-900 hover:underline">{{ $link->client?->name }}</a>
                        @if($link->client?->inn)<span class="text-xs text-slate-500 font-mono">{{ $link->client->inn }}</span>@endif
                        <span class="text-xs text-slate-400">{{ $link->linked_by === 'manager' ? 'linked by '.($link->linked_by_name ?: 'a manager') : 'found by the AI (INN written in the group)' }}</span>
                        <form method="POST" action="{{ route('admin.companies.unlink', $link) }}" class="ml-auto" onsubmit="return confirm('Unlink this company from the group?')">
                            @csrf @method('DELETE')
                            <button class="text-xs text-slate-500 underline hover:text-slate-900">Unlink</button>
                        </form>
                    </li>
                @empty
                    <li class="px-5 py-3 text-slate-500">No company yet. When someone writes a company's INN in the group, it is linked automatically.</li>
                @endforelse
            </ul>
            @if($companies->isNotEmpty())
                <form method="POST" action="{{ route('admin.telegram-groups.link', $group) }}" class="flex flex-wrap items-center gap-2 px-5 py-3 border-t border-slate-100">
                    @csrf
                    <label for="link-company" class="sr-only">Company</label>
                    <select id="link-company" name="client_id" required class="min-w-0 flex-1 sm:flex-none sm:w-80 border border-slate-300 rounded-lg px-2 py-1.5 text-sm">
                        <option value="">Choose a company…</option>
                        @foreach($companies as $c)<option value="{{ $c->id }}">{{ \Illuminate\Support\Str::limit($c->name, 70) }}{{ $c->inn ? ' · '.$c->inn : '' }}</option>@endforeach
                    </select>
                    <button class="{{ $dark }}">Link</button>
                </form>
            @endif
        </section>

        {{-- People who wrote there. --}}
        <section class="{{ $card }}">
            <h2 class="text-xs font-semibold text-slate-500 uppercase tracking-wide px-5 pt-5 pb-1">People who wrote here</h2>
            <p class="text-xs text-slate-400 px-5 pb-3">From the recorded messages. A person has a contact page once they write to the bot or the Premium account.</p>
            <ul class="divide-y divide-slate-100 text-sm">
                @forelse($members as $senderId => $m)
                    <li class="flex flex-wrap items-center gap-x-3 gap-y-1 px-5 py-2.5">
                        @if($m['user'])
                            <a href="{{ route('admin.telegram-users.show', $m['user']) }}" class="font-medium text-slate-900 hover:underline">{{ $m['user']->displayName() ?? $m['name'] ?: 'Contact' }}</a>
                            @if($m['user']->contact_type)<span class="text-[11px] rounded-full px-2 py-0.5 border border-slate-200 text-slate-500">{{ \App\Models\TelegramUser::TYPES[$m['user']->contact_type] ?? $m['user']->contact_type }}</span>@endif
                        @else
                            <span class="font-medium text-slate-700">{{ $m['name'] ?: 'Unknown' }}</span>
                            <span class="text-[11px] rounded-full px-2 py-0.5 border border-slate-200 text-slate-400">no contact page</span>
                        @endif
                        <span class="text-xs text-slate-400 font-mono">{{ $senderId }}</span>
                        <span class="ml-auto text-xs text-slate-500">{{ $m['messages'] }} {{ Str::plural('message', $m['messages']) }}@if($m['last']) · {{ rescue(fn () => \Illuminate\Support\Carbon::parse($m['last'])->diffForHumans(), '', false) }}@endif</span>
                    </li>
                @empty
                    <li class="px-5 py-3 text-slate-500">{{ $group->neverRecorded() ? 'This group is not recorded (it is a working chat of the system), so its members are not known.' : 'Nobody has written here since the bot joined.' }}</li>
                @endforelse
            </ul>
        </section>

        {{-- Recorded sessions. --}}
        @if($conversations->isNotEmpty())
            <section class="{{ $card }}">
                <h2 class="text-xs font-semibold text-slate-500 uppercase tracking-wide px-5 pt-5 pb-3">Recorded conversations</h2>
                <ul class="divide-y divide-slate-100 text-sm">
                    @foreach($conversations as $c)
                        <li><a href="{{ route('admin.chat-conversations.show', $c) }}" class="flex items-center gap-3 px-5 py-2.5 hover:bg-slate-50">
                            <span class="text-slate-700">{{ $c->created_at->format('d.m.Y H:i') }} – {{ $c->updated_at->format('d.m.Y H:i') }}</span>
                            <span class="ml-auto text-xs text-slate-500">{{ $c->message_count }} {{ Str::plural('message', $c->message_count) }}</span>
                        </a></li>
                    @endforeach
                </ul>
            </section>
        @endif
    </div>

    <div class="space-y-4">
        <section class="{{ $card }} p-5 text-sm space-y-2">
            <h2 class="text-xs font-semibold text-slate-500 uppercase tracking-wide">Group</h2>
            <p><span class="text-slate-500">ID</span> <span class="font-mono text-slate-900">{{ $group->chat_id }}</span></p>
            <p><span class="text-slate-500">Type</span> <span class="text-slate-900">{{ ucfirst($group->type) }}</span>@if($group->username) · <span class="text-slate-900">{{ '@'.$group->username }}</span>@endif</p>
            <p><span class="text-slate-500">Bot</span> <span class="text-slate-900">{{ $status[$group->bot_status] ?? ($group->bot_status ?: 'In the group (status not reported yet)') }}</span></p>
            <p><span class="text-slate-500">Last activity</span> <span class="text-slate-900">{{ $group->last_seen_at?->format('d.m.Y H:i') ?? '—' }}</span></p>
        </section>

        <section class="{{ $card }} p-5 space-y-3">
            <h2 class="text-xs font-semibold text-slate-500 uppercase tracking-wide">Recording</h2>
            @if($group->neverRecorded())
                <p class="text-sm text-slate-600">This group is a working chat of the system ({{ implode(', ', array_map(fn ($r) => \App\Models\TelegramChat::ROLE_NAMES[$r], $group->neverRecordedRoles())) }}): its messages are never recorded as conversations.</p>
            @else
                <p class="text-sm text-slate-600">{{ $group->is_recorded ? 'New messages are recorded (Conversations, INNs found, members).' : 'New messages are not recorded. What is stored stays.' }}</p>
                <form method="POST" action="{{ route('admin.telegram-groups.recording', $group) }}">
                    @csrf @method('PUT')
                    <input type="hidden" name="is_recorded" value="{{ $group->is_recorded ? 0 : 1 }}">
                    <button class="{{ $group->is_recorded ? $btn : $dark }}">{{ $group->is_recorded ? 'Stop recording' : 'Record again' }}</button>
                </form>
                <p class="text-xs text-slate-400">The bot reads group messages only when its privacy mode is off (BotFather → /setprivacy → Disable) or it is a group admin.</p>
            @endif
        </section>

        @unless($group->isGone())
            <section class="{{ $card }} p-5 space-y-3">
                <h2 class="text-xs font-semibold text-slate-500 uppercase tracking-wide">Leave the group</h2>
                <p class="text-sm text-slate-600">The bot leaves the group. Stored conversations and company links stay; to come back, add the bot again in Telegram.</p>
                <form method="POST" action="{{ route('admin.telegram-groups.leave', $group) }}" onsubmit="return confirm('Make the bot leave this group?')">
                    @csrf
                    <button class="border border-slate-300 text-slate-700 bg-white text-xs font-medium rounded-lg px-3 py-1.5 hover:border-red-300 hover:text-red-700 hover:bg-red-50 disabled:opacity-50 disabled:pointer-events-none" @disabled($roles)>Leave the group</button>
                </form>
                @if($roles)<p class="text-xs text-slate-400">Not possible while the group is used as {{ implode(', ', array_map(fn ($r) => \App\Models\TelegramChat::ROLE_NAMES[$r], $roles)) }}.</p>@endif
            </section>
        @endunless
    </div>
</div>
@endsection
