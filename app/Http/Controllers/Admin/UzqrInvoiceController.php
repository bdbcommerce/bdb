<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\UzqrInvoice;
use App\Services\Uzqr\UzqrClient;
use App\Services\Uzqr\UzqrDesk;
use Illuminate\Http\Request;

/** Reports & documents → UzQR payments: every payment code asked for in Telegram, its status, cancel, receipt link. */
class UzqrInvoiceController extends Controller
{
    public function index(Request $request, UzqrClient $client)
    {
        $status = is_string($s = $request->query('status')) && isset(UzqrInvoice::STATUSES[$s]) ? $s : '';

        return view('admin.uzqr.index', [
            'invoices' => UzqrInvoice::when($status !== '', fn ($q) => $q->where('status', $status))->orderByDesc('id')->paginate(50)->withQueryString(),
            'status' => $status,
            'counts' => UzqrInvoice::toBase()->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status'),
            'paidToday' => (float) UzqrInvoice::where('status', 'paid')->where('paid_at', '>=', now('Asia/Tashkent')->startOfDay()->utc())->sum('amount'),
            'missing' => $client->missing(),
        ]);
    }

    /** The instruction's settings test: an empty request — 400 = the connection works, 401 = wrong INN or key. */
    public function test(UzqrClient $client)
    {
        if ($missing = $client->missing()) {
            return back()->withErrors(['uzqr' => 'Missing in Settings → UzQR: '.implode(', ', $missing).'.']);
        }
        $answer = $client->test();

        return match (true) {
            $answer['status'] === 400 => back()->with('success', 'UzQR answered: the connection and the key work.'),
            $answer['status'] === 401 || $answer['status'] === 403 => back()->withErrors(['uzqr' => 'UzQR refused the INN or the API key ('.$answer['message'].').']),
            default => back()->withErrors(['uzqr' => 'UzQR test failed: '.($answer['message'] ?: 'unexpected answer').'.']),
        };
    }

    public function check(UzqrInvoice $uzqrInvoice, UzqrDesk $desk)
    {
        $desk->check($uzqrInvoice);

        return back()->with('success', 'Status: '.mb_strtolower($uzqrInvoice->statusLabel()).'.');
    }

    public function cancel(UzqrInvoice $uzqrInvoice, UzqrDesk $desk)
    {
        $problem = $desk->cancel($uzqrInvoice);

        return $problem === null ? back()->with('success', 'The payment code was cancelled.') : back()->withErrors(['uzqr' => $problem]);
    }

    public function receipt(Request $request, UzqrInvoice $uzqrInvoice, UzqrDesk $desk)
    {
        $data = $request->validate(['receipt_url' => ['required', 'string', 'max:500', 'url:https']], ['receipt_url.url' => 'The receipt link must start with https://.']);
        $problem = $desk->receipt($uzqrInvoice, $data['receipt_url']);

        return $problem === null ? back()->with('success', 'The receipt link was sent to UzQR.') : back()->withErrors(['uzqr' => $problem]);
    }
}
