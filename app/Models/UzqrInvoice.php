<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * A UzQR payment code an employee asked for in a Telegram chat ("10000 sumga uzqr"): the invoice UzQR made,
 * the chat the QR picture went to, and whether it was paid. Payment records: never pruned.
 */
class UzqrInvoice extends Model
{
    public const STATUSES = [
        'pending' => 'Waiting for payment',
        'paid' => 'Paid',
        'rejected' => 'Rejected',
        'cancelled' => 'Cancelled',
        'expired' => 'Expired',
        'failed' => 'Not created',
    ];

    /** UzQR keeps an invoice / QR this long. */
    public const LIFE_HOURS = 24;

    protected $fillable = [
        'external_id', 'invoice_id', 'qr_text', 'amount', 'status', 'pay_id', 'card_type', 'card_no', 'source', 'chat_id', 'connection_id',
        'requested_by', 'requested_by_name', 'request_message_id', 'qr_message_id', 'error', 'receipt_url', 'receipt_sent_at',
        'paid_at', 'checked_at', 'notified_at',
    ];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'receipt_sent_at' => 'datetime', 'paid_at' => 'datetime', 'checked_at' => 'datetime', 'notified_at' => 'datetime'];
    }

    public function scopePending(Builder $query): Builder
    {
        return $query->where('status', 'pending')->whereNotNull('invoice_id');
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? $this->status;
    }

    /** "10 000" / "10 000.50" */
    public function amountText(): string
    {
        return self::formatAmount((float) $this->amount);
    }

    public static function formatAmount(float $amount): string
    {
        return number_format($amount, fmod($amount, 1.0) === 0.0 ? 0 : 2, '.', ' ');
    }
}
