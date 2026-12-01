<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;

/**
 * One voice message sent for transcription (VoiceTranscriber::transcribeVoice): the Telegram file ID and the text
 * the provider (NeuronAI) returned. status: ok | empty (no speech heard) | failed. Kept KEEP_DAYS (model:prune).
 */
class VoiceTranscription extends Model
{
    use Prunable;

    /** A year: long after the conversation itself (90 days) is gone, so what customers said can still be looked up. */
    public const KEEP_DAYS = 365;

    /** chat_id = the chat the voice was sent in; telegram_id = who sent it (from). */
    protected $fillable = ['file_id', 'file_unique_id', 'chat_id', 'telegram_id', 'message_id', 'source', 'provider', 'status', 'text', 'language', 'seconds', 'cost', 'request_id', 'error'];

    protected function casts(): array
    {
        return ['seconds' => 'float', 'cost' => 'float', 'message_id' => 'integer'];
    }

    public function prunable(): Builder
    {
        return static::where('created_at', '<', now()->subDays(self::KEEP_DAYS));
    }
}
