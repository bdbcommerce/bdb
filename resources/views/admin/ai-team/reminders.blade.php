@extends('admin.layout')
@section('title', 'Reminders')
@section('heading', 'AI Sales & Support Team — Reminders')

@php $tz = \App\Models\SalesAssistantSetting::TZ; @endphp

@section('content')
<div class="w-full space-y-6">
    <p class="text-sm text-slate-600 max-w-3xl">Customers who agreed that we write to them later. On the day, in working hours, the AI prepares a short message and the consultant approves it in Telegram. One planned reminder per customer (Tashkent time).</p>
    @error('due_at')<p class="text-sm text-red-700" role="alert">{{ $message }}</p>@enderror

    @if ($user)
        <form method="POST" action="{{ route('admin.client-reminders.store') }}" class="bg-white border border-slate-200 rounded-xl p-4 space-y-3">
            @csrf
            <input type="hidden" name="telegram_user_id" value="{{ $user->id }}">
            <h2 class="text-sm font-semibold text-slate-900">New reminder: {{ $user->displayName() ?? $user->telegram_id }}</h2>
            <div class="flex flex-wrap items-end gap-3">
                <label class="text-sm text-slate-600">When<input type="datetime-local" name="due_at" value="{{ is_string(old('due_at')) ? old('due_at') : '' }}" required class="block mt-1 rounded-lg border-slate-300 text-sm"></label>
                <label class="text-sm text-slate-600 grow max-w-xl">What about<input type="text" name="reason" value="{{ is_string(old('reason')) ? old('reason') : '' }}" maxlength="300" required class="block mt-1 w-full rounded-lg border-slate-300 text-sm"></label>
                <button class="bg-slate-900 text-white text-sm font-medium rounded-lg px-4 py-2 hover:bg-slate-700">Plan</button>
            </div>
            @error('reason')<p class="text-xs text-red-700">{{ $message }}</p>@enderror
        </form>
    @endif

    <section class="bg-white border border-slate-200 rounded-xl divide-y divide-slate-100" aria-labelledby="planned-h">
        <h2 id="planned-h" class="px-5 py-3 text-sm font-semibold text-slate-900">Planned ({{ $planned->total() }})</h2>
        @forelse ($planned as $r)
            <div class="px-5 py-3 flex flex-wrap items-center gap-x-4 gap-y-2 text-sm">
                <div class="grow min-w-[14rem]">
                    <a href="{{ route('admin.telegram-users.show', $r->telegramUser) }}" class="font-medium text-slate-900 underline">{{ $r->telegramUser->displayName() ?? $r->telegramUser->telegram_id }}</a>
                    <p class="text-slate-600">{{ $r->reason ?: '—' }}</p>
                    <p class="text-xs text-slate-500">Planned by {{ $r->created_by }}</p>
                </div>
                <form method="POST" action="{{ route('admin.client-reminders.update', $r) }}" class="flex items-center gap-2">
                    @csrf @method('PUT')
                    <label for="due-{{ $r->id }}" class="sr-only">When</label>
                    <input id="due-{{ $r->id }}" type="datetime-local" name="due_at" value="{{ $r->due_at->copy()->setTimezone($tz)->format('Y-m-d\TH:i') }}" required class="rounded-lg border-slate-300 text-sm">
                    <button class="text-sm text-slate-700 underline">Save date</button>
                </form>
                <form method="POST" action="{{ route('admin.client-reminders.cancel', $r) }}">@csrf<button class="text-sm text-slate-500 underline hover:text-red-700">Cancel</button></form>
            </div>
        @empty
            <p class="px-5 py-4 text-sm text-slate-500">Nothing is planned. The AI plans a reminder when a customer agrees; you can add one from a contact's page.</p>
        @endforelse
    </section>
    {{ $planned->links() }}

    @if ($past->isNotEmpty())
        <section class="bg-white border border-slate-200 rounded-xl divide-y divide-slate-100" aria-labelledby="past-h">
            <h2 id="past-h" class="px-5 py-3 text-sm font-semibold text-slate-900">Earlier</h2>
            @foreach ($past as $r)
                <p class="px-5 py-2.5 text-sm text-slate-600">{{ $r->due_at->copy()->setTimezone($tz)->format('d.m.Y H:i') }} · {{ $r->telegramUser?->displayName() ?? '—' }} · {{ $r->reason ?: '—' }} · <span class="text-slate-900">{{ \App\Models\ClientReminder::STATUSES[$r->status] ?? $r->status }}</span></p>
            @endforeach
        </section>
    @endif
</div>
@endsection
