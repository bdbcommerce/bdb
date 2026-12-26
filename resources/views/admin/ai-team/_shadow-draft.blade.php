{{-- One waiting shadow reply with Send / Discard. Needs $draft (AiShadowDraft). --}}
<div class="rounded-lg border border-dashed border-slate-400 bg-white p-3 space-y-2">
    <p class="text-xs text-slate-600">
        <span class="font-semibold text-slate-900">{{ $draft->employee?->name ?? 'AI employee' }}</span>
        {{ $draft->employee ? '· '.mb_strtolower($draft->employee->role) : '' }} · {{ mb_strtolower(\App\Models\AiShadowDraft::KINDS[$draft->kind] ?? 'answer') }}{{ $draft->prompt_version ? ' (prompt v'.$draft->prompt_version.')' : '' }}
        · {{ $draft->created_at->timezone(config('app.timezone'))->format('d.m H:i') }} — not sent yet
    </p>
    @if (filled($draft->context['asked'] ?? null))<p class="text-xs text-slate-600"><b>Customer wrote:</b> {{ \Illuminate\Support\Str::limit($draft->context['asked'], 300) }}</p>@endif
    @foreach (array_filter((array) ($draft->context['pictures'] ?? []), 'is_string') as $picture)<p class="text-xs text-slate-600"><b>On the picture (read by the AI):</b> {{ $picture }}</p>@endforeach
    @if (filled($draft->context['note'] ?? null))<p class="text-xs text-slate-600"><b>AI's note:</b> {{ $draft->context['note'] }}</p>@endif
    @if (filled($draft->context['question'] ?? null))<p class="text-xs text-slate-600"><b>The AI is not sure about:</b> {{ $draft->context['question'] }}</p>@endif
    @if ($draft->kind === 'instruction' && $draft->draft === '')<p class="text-xs text-slate-600">{{ ! empty($draft->context['failed']) ? 'The AI could not prepare an answer.' : 'The AI needs an instruction.' }} The consultant is asked in Telegram how to handle this customer; you can also answer here.</p>@endif
    @if (! empty($draft->context['location']))<p class="text-xs text-slate-600">A map pin of our office is sent after the reply.</p>@endif
    <form method="POST" action="{{ route('admin.ai-team.shadow.send', $draft) }}" class="space-y-2">
        @csrf
        <input type="hidden" name="draft_id" value="{{ $draft->id }}">
        <label for="draft-{{ $draft->id }}" class="sr-only">Reply to send</label>
        <textarea id="draft-{{ $draft->id }}" name="text" rows="3" maxlength="3500" required class="w-full rounded-lg border-slate-300 text-sm">{{ (string) old('draft_id') === (string) $draft->id && is_string(old('text')) ? old('text') : $draft->draft }}</textarea>
        <div class="flex flex-wrap items-center gap-2">
            <button class="bg-slate-900 text-white text-sm font-medium rounded-lg px-3 py-1.5 hover:bg-slate-700">Send to the customer</button>
            <span class="text-xs text-slate-500">Edit first if needed — every change is kept to train {{ $draft->employee?->name ?? 'the AI' }}.</span>
        </div>
    </form>
    <form method="POST" action="{{ route('admin.ai-team.shadow.discard', $draft) }}">
        @csrf
        <button class="text-xs text-slate-500 underline hover:text-slate-900">Discard (I will answer myself)</button>
    </form>
</div>
