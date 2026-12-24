<?php

namespace App\Models;

use App\Models\SalesAssistantSetting as Settings;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * The client agreed that we write to them again on a day. When it comes the AI only drafts the message: the
 * consultant approves it like any other reply. One planned reminder per client; a new date replaces it.
 */
class ClientReminder extends Model
{
    public const STATUSES = ['planned' => 'Planned', 'drafted' => 'With the consultant', 'cancelled' => 'Cancelled', 'skipped' => 'Skipped'];

    /** No reminder further ahead than this. */
    public const MAX_DAYS = 365;

    protected $fillable = ['telegram_user_id', 'chat_conversation_id', 'due_at', 'reason', 'status', 'created_by'];

    protected function casts(): array
    {
        return ['due_at' => 'datetime'];
    }

    public function telegramUser(): BelongsTo
    {
        return $this->belongsTo(TelegramUser::class);
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(ChatConversation::class, 'chat_conversation_id');
    }

    /** "2027-01-15" or "2027-01-15 14:00" (Tashkent) → a moment in working time; anything unusable → the default delay. */
    public static function dueAt(string $date, Settings $settings): Carbon
    {
        $due = null;
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[ T]([01]\d|2[0-3]):([0-5]\d))?$/', trim($date), $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            $due = Carbon::create((int) $m[1], (int) $m[2], (int) $m[3], (int) ($m[4] ?? 0), (int) ($m[5] ?? 0), 0, Settings::TZ);
            if (! isset($m[4]) && $due->isToday()) { // "later today"
                $due = now()->addHours(3)->setTimezone(Settings::TZ);
            }
        }
        if (! $due || $due->copy()->endOfDay()->isPast() || $due->gt(now()->addDays(self::MAX_DAYS))) {
            $due = now()->addDays($settings->follow_up_days)->setTimezone(Settings::TZ);
        }

        return ($settings->isWorkingTime($due) ? $due : $settings->nextOpening($due))->utc();
    }

    public static function plan(TelegramUser $user, ?ChatConversation $conversation, Carbon $due, ?string $reason, string $by = 'AI'): self
    {
        static::cancelFor($user);

        return static::create(['telegram_user_id' => $user->id, 'chat_conversation_id' => $conversation?->id, 'due_at' => $due,
            'reason' => $reason === null ? null : mb_substr($reason, 0, 300), 'created_by' => mb_substr($by, 0, 100)]);
    }

    public static function cancelFor(TelegramUser $user): int
    {
        return static::where('telegram_user_id', $user->id)->where('status', 'planned')->update(['status' => 'cancelled']);
    }
}
