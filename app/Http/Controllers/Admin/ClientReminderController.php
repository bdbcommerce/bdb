<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ClientReminder;
use App\Models\SalesAssistantSetting;
use App\Models\TelegramUser;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/** AI team → Reminders: when we agreed to write to a customer again. The message is approved by the consultant on the day. */
class ClientReminderController extends Controller
{
    public function index()
    {
        return view('admin.ai-team.reminders', [
            'planned' => ClientReminder::where('status', 'planned')->with('telegramUser', 'conversation')->orderBy('due_at')->paginate(50),
            'past' => ClientReminder::where('status', '!=', 'planned')->with('telegramUser')->latest('updated_at')->limit(20)->get(),
            'user' => TelegramUser::find((int) request()->query('user')),
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate(['telegram_user_id' => ['required', 'integer', 'exists:telegram_users,id'], 'reason' => ['required', 'string', 'max:300']] + $this->dateRules());
        ClientReminder::plan(TelegramUser::findOrFail($data['telegram_user_id']), null, $this->date($data['due_at']), $data['reason'], $request->user()->name);

        return redirect()->route('admin.client-reminders.index')->with('success', 'Reminder planned.');
    }

    public function update(Request $request, ClientReminder $reminder)
    {
        $data = $request->validate($this->dateRules());
        $changed = ClientReminder::whereKey($reminder->id)->where('status', 'planned')->update(['due_at' => $this->date($data['due_at'])]);

        return $changed ? back()->with('success', 'Date changed.') : back()->withErrors(['due_at' => 'This reminder is no longer planned.']);
    }

    public function cancel(ClientReminder $reminder)
    {
        ClientReminder::whereKey($reminder->id)->where('status', 'planned')->update(['status' => 'cancelled']);

        return back()->with('success', 'Reminder cancelled.');
    }

    private function dateRules(): array
    {
        return ['due_at' => ['required', 'date_format:Y-m-d\TH:i', function ($attribute, $value, $fail) {
            $at = rescue(fn () => $this->date($value), null, false);
            if (! $at || $at->isPast() || $at->gt(now()->addDays(ClientReminder::MAX_DAYS))) {
                $fail('Pick a date from now up to a year ahead.');
            }
        }]];
    }

    private function date(string $value): Carbon
    {
        return Carbon::createFromFormat('Y-m-d\TH:i', $value, SalesAssistantSetting::TZ)->utc();
    }
}
