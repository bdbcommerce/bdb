<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ChatConversation;
use App\Models\Client;
use App\Models\CompanyLink;
use App\Models\InvoiceMessage;
use App\Models\InvoiceParserSetting;
use App\Models\TelegramChat;
use App\Models\TelegramUser;
use App\Services\Companies\CompanyLookup;
use App\Services\SalesAssistant\ConsultantDesk;
use App\Services\Telegram\TelegramApi;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Conversations → Telegram groups: every group the bot is in or was in (TelegramChat), what each is used for,
 * its companies and the people who wrote there; recording on/off and "leave the group".
 */
class TelegramGroupController extends Controller
{
    public function index(Request $request)
    {
        $search = is_string($request->query('q')) ? trim($request->query('q')) : '';
        $kind = is_string($k = $request->query('kind')) && (isset(TelegramChat::KINDS[$k]) || $k === 'none') ? $k : '';
        // ESCAPE: SQLite has no default escape character for LIKE.
        $found = fn () => TelegramChat::whereIn('type', TelegramChat::GROUP_TYPES)
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q->whereRaw("title LIKE ? ESCAPE '\\'", ['%'.addcslashes($search, '%_\\').'%'])
                ->orWhereRaw("chat_id LIKE ? ESCAPE '\\'", ['%'.addcslashes($search, '%_\\').'%'])));
        $groups = $found()
            ->when($kind === 'none', fn ($q) => $q->whereNull('group_type'))
            ->when($kind !== '' && $kind !== 'none', fn ($q) => $q->where('group_type', $kind))
            ->orderByDesc('last_seen_at')->paginate(50)->withQueryString();
        $ids = $groups->pluck('chat_id');
        $links = CompanyLink::whereIn('group_chat_id', $ids)->selectRaw('group_chat_id, count(*) as n')->groupBy('group_chat_id')->pluck('n', 'group_chat_id');
        $sessions = ChatConversation::where('channel', 'group')->whereIn('external_id', $ids)
            ->selectRaw('external_id, count(*) as n, sum(message_count) as messages, max(updated_at) as last')->groupBy('external_id')->get()->keyBy('external_id');

        // The tab counts follow the search, so a tab never promises groups its list will not show.
        $kindCounts = $found()->toBase()->selectRaw('group_type, count(*) as n')->groupBy('group_type')->pluck('n', 'group_type');

        return view('admin.telegram-groups.index', compact('groups', 'links', 'sessions', 'search', 'kind', 'kindCounts'));
    }

    public function show(TelegramChat $telegramGroup)
    {
        abort_unless($telegramGroup->isGroup(), 404);

        return view('admin.telegram-groups.show', [
            'group' => $telegramGroup,
            'roles' => $telegramGroup->roles(),
            'links' => CompanyLink::where('group_chat_id', $telegramGroup->chat_id)->with('client')->get(),
            'companies' => Client::orderBy('name')->limit(1000)->get(['id', 'name', 'inn']),
            'members' => $members = $telegramGroup->members(),
            'invoice' => $invoice = InvoiceParserSetting::current(),
            'invoicePeople' => in_array('invoice_source', $telegramGroup->roles(), true) ? $this->invoicePeople($telegramGroup, $invoice, $members) : [],
            'groupOptions' => $this->invoiceTargets($telegramGroup, $invoice),
            'conversations' => $telegramGroup->conversations()->orderByDesc('id')->limit(20)->get(['id', 'title', 'message_count', 'created_at', 'updated_at']),
        ]);
    }

    /** Client group / partner group / our group (or not assigned). */
    public function kind(Request $request, TelegramChat $telegramGroup)
    {
        abort_unless($telegramGroup->isGroup(), 404);
        $data = $request->validate(['group_type' => ['nullable', 'in:'.implode(',', array_keys(TelegramChat::KINDS))]]);
        $telegramGroup->update(['group_type' => $data['group_type'] ?? null]);

        return back()->with('success', $telegramGroup->kindLabel() ? 'Saved: '.mb_strtolower($telegramGroup->kindLabel()).'.' : 'Saved: the group has no type.');
    }

    /** The same for the groups ticked on the list (one page at most). */
    public function kinds(Request $request)
    {
        $data = $request->validate([
            'groups' => ['required', 'array', 'min:1', 'max:50'],
            'groups.*' => ['integer', 'distinct'],
            'group_type' => ['required', 'in:none,'.implode(',', array_keys(TelegramChat::KINDS))],
        ], ['groups.required' => 'Tick at least one group first.', 'group_type.required' => 'Choose a type.']);
        $type = $data['group_type'] === 'none' ? null : $data['group_type'];
        // Model updates one by one: the list is short, and model events keep working.
        $groups = TelegramChat::whereIn('type', TelegramChat::GROUP_TYPES)->whereKey($data['groups'])->get();
        if ($groups->isEmpty()) {
            return back()->withErrors(['groups' => 'None of the ticked groups exists any more — reload the page.']);
        }
        $groups->each->update(['group_type' => $type]);
        $n = $groups->count();

        return back()->with('success', $n.' '.($n === 1 ? 'group is' : 'groups are').' now: '.($type ? mb_strtolower(TelegramChat::KINDS[$type]) : 'no type').'.');
    }

    public function recording(Request $request, TelegramChat $telegramGroup)
    {
        abort_unless($telegramGroup->isGroup(), 404);
        $on = $request->boolean('is_recorded');
        $telegramGroup->update(['is_recorded' => $on]);

        return back()->with('success', $on ? 'New messages of this group are recorded again.' : 'New messages of this group are no longer recorded (what is stored stays).');
    }

    /** Make this group the invoice source / invoice chat, or take the role away (same rules as Invoice parser → Settings). */
    public function role(Request $request, TelegramChat $telegramGroup)
    {
        abort_unless($telegramGroup->isGroup(), 404);
        $data = $request->validate(['role' => ['required', 'in:'.implode(',', array_keys(TelegramChat::SETTABLE_ROLES))], 'on' => ['required', 'boolean']]);
        $field = TelegramChat::SETTABLE_ROLES[$data['role']];
        $settings = InvoiceParserSetting::current();
        $id = $telegramGroup->chat_id;

        if (! $request->boolean('on')) {
            if (trim((string) $settings->{$field}) === $id) {
                $settings->update([$field => null]);
            }

            return back()->with('success', 'Role removed.');
        }
        $roles = $telegramGroup->roles();
        $error = match (true) {
            $telegramGroup->isGone() => 'The bot is not in this group any more — add it back first.',
            $telegramGroup->type === 'channel' => 'This is a channel: the bot does not read channel posts. Use a group.',
            $data['role'] === 'invoice_chat' && array_intersect($roles, ['sales', 'alerts']) !== [] => 'This is the sales / alerts chat: alerts would reach the accountants. Use another group.',
            $data['role'] === 'invoice_chat' && in_array('approval', $roles, true) => 'This is the approval group: the accountants would see customer chats and could answer them. Use another group.',
            $data['role'] === 'invoice_chat' && in_array('invoice_source', $roles, true) => 'This group is the invoice source: the invoice chat must be another group.',
            $data['role'] === 'invoice_source' && in_array('invoice_chat', $roles, true) => 'This group is the invoice chat: the source must be another group.',
            in_array('json', $roles, true) => 'This group is the JSON recipient: errors would reach it. Change the JSON recipient first.',
            default => null,
        };
        if ($error) {
            return back()->withErrors(['role' => $error]);
        }
        $settings->update([$field => $id]);

        return back()->with('success', $data['role'] === 'invoice_source'
            ? 'The bot now reads invoice photos in this group (its messages are no longer recorded as conversations).'
            : 'Read invoices are now posted to this group.');
    }

    /**
     * The invoice source group's own settings: whose photos / PDFs are read (everyone, or the people ticked) and the
     * group the read invoices are posted to. The same fields and rules as Invoice parser → Settings.
     */
    public function invoices(Request $request, TelegramChat $telegramGroup)
    {
        abort_unless($telegramGroup->isGroup(), 404);
        $settings = InvoiceParserSetting::current();
        if (! in_array('invoice_source', $telegramGroup->roles(), true)) {
            return back()->withErrors(['invoices' => 'This group is not the invoice source. Press "Use as Invoice source" first.']);
        }
        $data = $request->validate([
            'senders' => ['required', 'in:all,chosen'],
            // The list is hidden while "Everyone" is chosen: what is left in it is not checked then.
            'from_ids' => ['exclude_unless:senders,chosen', 'nullable', 'array', 'max:100'],
            'from_ids.*' => ['exclude_unless:senders,chosen', 'string', 'regex:/^-?\d{1,20}$/'],
            'other_ids' => ['exclude_unless:senders,chosen', 'nullable', 'string', 'max:500', 'regex:/^[\s,;]*(-?\d{1,20}([\s,;]+-?\d{1,20})*)?[\s,;]*$/'],
            // The invoice chat (accountants) gets invoices only: never this group, the JSON/error recipient or the alerts chat.
            'target_chat_id' => ['nullable', 'string', 'regex:/^-?[1-9]\d{0,19}$/', // one spelling per chat: no leading zeros
                Rule::notIn(array_values(array_filter([$telegramGroup->chat_id, config('services.telegram.alert_chat_id'), config('services.telegram.chat_id'), ConsultantDesk::groupId(), trim((string) $settings->json_chat_id)], 'filled')))],
        ], [
            'from_ids.*.regex' => 'A sender ID is a number.',
            'other_ids.regex' => 'IDs are numbers separated by commas, e.g. 123456789, 987654321.',
            'target_chat_id.regex' => 'A chat ID is a number, e.g. -1001234567890 for a group.',
            'target_chat_id.not_in' => 'Read invoices cannot go to this group itself, to the sales / alerts chat, the approval group or the JSON recipient. Choose another group.',
        ]);

        $ids = [];
        if ($data['senders'] === 'chosen') {
            $ids = InvoiceParserSetting::parseIds(implode(' ', $data['from_ids'] ?? []).' '.($data['other_ids'] ?? ''));
            if ($ids === []) {
                return back()->withFragment('invoices')->withInput()->withErrors(['from_ids' => 'Tick at least one person, or choose "Everyone in the group".']);
            }
            if (strlen(implode(', ', $ids)) > 1000) {
                return back()->withFragment('invoices')->withInput()->withErrors(['from_ids' => 'Too many people — choose fewer, or "Everyone in the group".']);
            }
        }
        $target = $data['target_chat_id'] ?? null;
        if ($target !== null && $target !== trim((string) $settings->target_chat_id) && ($chat = TelegramChat::where('chat_id', $target)->first()) && ($chat->isGone() || $chat->type === 'channel' || ! $chat->isGroup())) {
            return back()->withFragment('invoices')->withInput()->withErrors(['target_chat_id' => $chat->isGone() ? 'The bot is not in that group any more — add it back first.' : 'Read invoices can be sent only to a group.']);
        }
        $settings->fill(['source_from_ids' => implode(', ', $ids) ?: null, 'target_chat_id' => $target]);
        // Nowhere to send the result: the parser goes off, as on its settings page, instead of silently reading nothing.
        $off = $settings->enabled && ! $settings->hasResultChat();
        $settings->enabled = $settings->enabled && ! $off;
        $settings->save();
        $back = redirect()->to(route('admin.telegram-groups.show', $telegramGroup).'#invoices');
        if ($off) {
            $back->withErrors(['target_chat_id' => 'The invoice parser is now switched off: there is no group to send the read invoices to. Choose a group, then switch it on in Invoice parser → Settings.']);
        }

        return $back->with('success', ($ids ? 'Invoices are read only from '.count($ids).' '.(count($ids) === 1 ? 'person' : 'people') : 'Invoices are read from everyone in the group')
            .($target ? ' and posted to the chosen group.' : '. No invoice chat is chosen.'));
    }

    /** Groups the read invoices may go to: the bot is there, and it is not this group, a channel, the sales / alerts chat or the JSON recipient. */
    private function invoiceTargets(TelegramChat $group, InvoiceParserSetting $settings)
    {
        $refused = TelegramChat::where(fn ($q) => $q->whereIn('bot_status', ['left', 'kicked'])->orWhereNotIn('type', ['group', 'supergroup']))->pluck('chat_id')
            ->merge([$group->chat_id, config('services.telegram.alert_chat_id'), config('services.telegram.chat_id'), ConsultantDesk::groupId(), trim((string) $settings->json_chat_id)])
            ->filter()->map(fn ($id) => (string) $id)->all();

        return TelegramChat::options('groups')->except($refused);
    }

    /**
     * People to tick as invoice senders: who posted invoices in the group, who wrote there while it was recorded,
     * and whoever is allowed now. [id => ['name' => , 'invoices' => ]]
     */
    private function invoicePeople(TelegramChat $group, InvoiceParserSetting $settings, $members): array
    {
        $people = [];
        foreach (InvoiceMessage::where('chat_id', $group->chat_id)->whereNotNull('sender_id')->orderByDesc('id')->limit(500)->get(['sender_id', 'sender']) as $m) {
            $people[(string) $m->sender_id] ??= ['name' => (string) $m->sender, 'invoices' => 0];
            $people[(string) $m->sender_id]['invoices']++;
        }
        foreach ($members as $id => $m) {
            $people[(string) $id] ??= ['name' => (string) $m['name'], 'invoices' => 0];
        }
        foreach ($settings->fromIds() as $id) {
            $people[(string) $id] ??= ['name' => '', 'invoices' => 0];
        }
        $users = TelegramUser::whereIn('telegram_id', array_map('strval', array_keys($people)))->get()->keyBy('telegram_id');
        foreach ($people as $id => $p) {
            $people[$id]['name'] = ($users[$id] ?? null)?->displayName() ?: ($p['name'] !== '' ? mb_substr($p['name'], 0, 100) : 'Unknown');
        }

        return $people;
    }

    public function link(Request $request, TelegramChat $telegramGroup, CompanyLookup $lookup)
    {
        abort_unless($telegramGroup->isGroup(), 404);
        $data = $request->validate(['client_id' => ['required', 'integer', 'exists:clients,id']]);
        $lookup->link(Client::findOrFail($data['client_id']), null, $telegramGroup->chat_id, 'manager', $request->user()->name);

        return back()->with('success', 'Company linked.');
    }

    public function leave(TelegramChat $telegramGroup, TelegramApi $api)
    {
        abort_unless($telegramGroup->isGroup(), 404);
        if ($telegramGroup->isGone()) {
            return back()->withErrors(['leave' => 'The bot is not in this group any more.']);
        }
        if ($roles = $telegramGroup->roles()) {
            return back()->withErrors(['leave' => 'This group is used as: '.implode(', ', array_map(fn ($r) => TelegramChat::ROLE_NAMES[$r], $roles)).'. Change that first.']);
        }
        if ($api->call('leaveChat', ['chat_id' => $telegramGroup->chat_id]) === null) {
            return back()->withErrors(['leave' => 'Telegram did not accept it (the bot may have left already). Try again later.']);
        }
        $telegramGroup->update(['bot_status' => 'left']);

        return back()->with('success', 'The bot left the group. Its stored conversations stay.');
    }
}
