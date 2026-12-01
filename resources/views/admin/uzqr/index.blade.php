@extends('admin.layout')
@section('title', 'UzQR payments')
@section('heading', 'UzQR payments')

@section('content')
@php
    $btn = 'border border-slate-300 bg-white text-slate-700 text-xs font-medium rounded-lg px-3 py-1.5 hover:bg-slate-50';
    $badge = ['paid' => 'bg-slate-900 text-white', 'pending' => 'border border-slate-400 text-slate-700'];
    $sources = ['premium' => 'Premium chat', 'group' => 'Group', 'bot' => 'Bot chat'];
@endphp
<div class="w-full space-y-4">
    <div class="bg-white border border-slate-200 rounded-xl p-5 text-sm text-slate-600 space-y-2">
        <p><b class="text-slate-900">How it works.</b> One of our people writes the amount and "uzqr" as a whole message — <span class="font-mono text-slate-900">10000 sumga uzqr</span>, <span class="font-mono text-slate-900">uzqr 250 000</span>, <span class="font-mono text-slate-900">1,5 mln uzqr</span> — and the bot posts a UzQR payment code for that amount in the same chat. When it is paid, that chat and the sales chat are told.</p>
        <p>Who may ask: the Premium account's owner in a customer's chat, and contacts marked <b>Employee</b> in groups and in the bot chat. The same words from a customer do nothing. A code lives 24 hours.</p>
        @if($missing)
            <p class="text-slate-900 font-medium" role="status">UzQR is not working yet — missing: {{ implode(', ', $missing) }}. <a href="{{ route('admin.uzqr-settings.edit') }}" class="underline">Open UzQR settings</a>.</p>
        @else
            <form method="POST" action="{{ route('admin.uzqr.test') }}" class="flex flex-wrap items-center gap-3">
                @csrf
                <span>The connection details are filled in (<a href="{{ route('admin.uzqr-settings.edit') }}" class="underline">UzQR settings</a>).</span>
                <button class="{{ $btn }}">Test the connection</button>
            </form>
        @endif
    </div>

    <div class="flex flex-wrap items-center gap-2">
        @foreach(['' => 'All'] + \App\Models\UzqrInvoice::STATUSES as $key => $label)
            @php $n = $key === '' ? $counts->sum() : ($counts[$key] ?? 0); @endphp
            <a href="{{ route('admin.uzqr.index', array_filter(['status' => $key])) }}" @if($status === (string) $key) aria-current="true" @endif
               class="text-xs font-medium rounded-full px-3 py-1.5 border {{ $status === (string) $key ? 'bg-slate-900 text-white border-slate-900' : 'bg-white text-slate-600 border-slate-300 hover:bg-slate-50' }}">{{ $label }} <span class="{{ $status === (string) $key ? 'text-slate-300' : 'text-slate-400' }}">{{ $n }}</span></a>
        @endforeach
        <span class="ml-auto text-sm text-slate-600">Paid today: <b class="text-slate-900">{{ \App\Models\UzqrInvoice::formatAmount($paidToday) }} so'm</b></span>
    </div>

    <div class="bg-white border border-slate-200 rounded-xl overflow-hidden">
        @forelse($invoices as $invoice)
            <div class="px-4 py-3 border-b border-slate-100 last:border-b-0 text-sm">
                <div class="flex flex-wrap items-center gap-x-4 gap-y-1">
                    <span class="font-semibold text-slate-900">{{ $invoice->amountText() }} so'm</span>
                    <span class="text-[11px] font-medium rounded-full px-2 py-0.5 {{ $badge[$invoice->status] ?? 'border border-slate-200 text-slate-500' }}">{{ $invoice->statusLabel() }}</span>
                    <span class="text-xs text-slate-500">{{ $sources[$invoice->source] ?? $invoice->source }} <span class="font-mono">{{ $invoice->chat_id }}</span></span>
                    @if($invoice->requested_by_name)<span class="text-xs text-slate-500">asked by {{ $invoice->requested_by_name }}</span>@endif
                    <span class="ml-auto text-xs text-slate-400">{{ $invoice->created_at->timezone('Asia/Tashkent')->format('d.m.Y H:i') }}</span>
                </div>
                <div class="mt-1 flex flex-wrap items-center gap-x-4 gap-y-1 text-xs text-slate-500">
                    @if($invoice->invoice_id)<span>Invoice <span class="font-mono">{{ $invoice->invoice_id }}</span></span>@endif
                    @if($invoice->pay_id)<span>Payment <span class="font-mono">{{ $invoice->pay_id }}</span></span>@endif
                    @if($invoice->paid_at)<span>paid {{ $invoice->paid_at->timezone('Asia/Tashkent')->format('d.m.Y H:i') }}</span>@endif
                    @if($invoice->card_no)<span class="font-mono">{{ $invoice->card_no }}</span>@endif
                    @if($invoice->error)<span class="text-slate-700 break-words min-w-0">{{ $invoice->error }}</span>@endif
                </div>
                @if($invoice->status === 'pending' && $invoice->invoice_id)
                    <div class="mt-2 flex flex-wrap gap-2">
                        <form method="POST" action="{{ route('admin.uzqr.check', $invoice) }}">@csrf<button class="{{ $btn }}">Check now</button></form>
                        <form method="POST" action="{{ route('admin.uzqr.cancel', $invoice) }}" onsubmit="return confirm('Cancel this payment code?')">@csrf<button class="{{ $btn }}">Cancel</button></form>
                    </div>
                @elseif($invoice->status === 'paid')
                    <form method="POST" action="{{ route('admin.uzqr.receipt', $invoice) }}" class="mt-2 flex flex-wrap items-center gap-2">
                        @csrf @method('PUT')
                        <label for="receipt-{{ $invoice->id }}" class="sr-only">Fiscal receipt link</label>
                        <input id="receipt-{{ $invoice->id }}" type="url" name="receipt_url" value="{{ $invoice->receipt_url }}" maxlength="500" required placeholder="Fiscal receipt link (https://…)"
                               class="min-w-0 flex-1 sm:max-w-xl border border-slate-300 rounded-lg px-3 py-1.5 text-xs focus:outline-none focus:ring-2 focus:ring-slate-400">
                        <button class="{{ $btn }}">{{ $invoice->receipt_sent_at ? 'Send again' : 'Send to UzQR' }}</button>
                        @if($invoice->receipt_sent_at)<span class="text-xs text-slate-400">sent {{ $invoice->receipt_sent_at->timezone('Asia/Tashkent')->format('d.m.Y H:i') }}</span>@endif
                    </form>
                @endif
            </div>
        @empty
            <div class="px-6 py-16 text-center">
                <p class="text-sm font-medium text-slate-500">{{ $status !== '' ? 'Nothing in this list' : 'No UzQR payment codes yet' }}</p>
            </div>
        @endforelse
    </div>
    <div>{{ $invoices->links() }}</div>
</div>
@endsection
