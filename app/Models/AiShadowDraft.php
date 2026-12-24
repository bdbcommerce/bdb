<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A reply the AI prepared. Nothing is sent until the consultant (ConsultantDesk, in Telegram) or an admin sends it (as
 * is → sent, changed → edited) or discards it. A newer turn or a person's reply makes a waiting draft stale.
 */
class AiShadowDraft extends Model
{
    public const STATUSES = ['pending' => 'Waiting', 'sent' => 'Sent as is', 'edited' => 'Edited, then sent', 'discarded' => 'Discarded', 'stale' => 'Out of date'];

    protected $fillable = ['chat_conversation_id', 'ai_employee_id', 'prompt_version', 'draft', 'final', 'status', 'decided_by', 'decided_at',
        'kind', 'context', 'card_message_id', 'card_sent_at', 'awaiting_at', 'reminded_at', 'escalated_at'];

    public const KINDS = ['answer' => 'Answer', 'instruction' => 'Instruction needed', 'reminder' => 'Reminder'];

    protected $attributes = ['kind' => 'answer'];

    protected function casts(): array
    {
        return ['decided_at' => 'datetime', 'context' => 'array', 'card_sent_at' => 'datetime', 'awaiting_at' => 'datetime', 'reminded_at' => 'datetime', 'escalated_at' => 'datetime'];
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(ChatConversation::class, 'chat_conversation_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(AiEmployee::class, 'ai_employee_id');
    }

    /** Waits for the consultant. Drafts of the old flow have no context: they stay for an admin on the page only. */
    public function scopeWaiting(Builder $query): void
    {
        $query->where('status', 'pending')->whereNotNull('context');
    }

    /** @return array{decided: int, sent: int, edited: int, discarded: int, rate: int|null} rate = % sent unchanged */
    public static function stats(int $employeeId): array
    {
        $counts = static::where('ai_employee_id', $employeeId)->whereIn('status', ['sent', 'edited', 'discarded'])->where('draft', '!=', '')
            ->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status');
        $decided = (int) $counts->sum();

        return ['decided' => $decided, 'sent' => (int) ($counts['sent'] ?? 0), 'edited' => (int) ($counts['edited'] ?? 0),
            'discarded' => (int) ($counts['discarded'] ?? 0), 'rate' => $decided ? (int) round(100 * ($counts['sent'] ?? 0) / $decided) : null];
    }
}
