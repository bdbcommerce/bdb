<?php

namespace App\Services\SalesAssistant;

use App\Models\ChatConversation;
use App\Models\SalesAssistantSetting;
use App\Models\TelegramChat;
use App\Models\TelegramUser;
use App\Services\Ai\VoiceTranscriber;
use App\Services\Telegram\TelegramApi;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Voice notes turned into text (VoiceTranscriber — NeuronAI) and written onto the recorded message.
 *
 * read(): a customer's voice for the sales assistant (bot chat and Premium-account chats), so the assistant answers
 * it like a typed message — every customer it talks to. The bot chat forwards every voice to the sales chat whether
 * it is read or not, so a manager hears it when the assistant stays silent.
 *
 * readGroup(): a voice note in a recorded group — nobody is answered; the text is kept on the message, and the
 * transcription row keeps the group (chat_id) and the sender (telegram_id).
 *
 * The cost guards are the limits: a minute per message, PER_HOUR per sender, and the daily caps shared with the
 * older bot flow.
 */
class VoiceReader
{
    /** Voice messages up to this long (seconds) are read. */
    public const MAX_SECONDS = 60;

    /** A minute of Telegram voice is about 0.3 MB. */
    public const MAX_BYTES = 1536 * 1024;

    /** Transcriptions per sender per hour (the same counter as the older bot flow). */
    public const PER_HOUR = 10;

    /** Transcriptions per group per hour, whoever sends them. */
    public const GROUP_PER_HOUR = 30;

    public function __construct(private TelegramApi $api, private VoiceTranscriber $transcriber) {}

    /** TELEGRAM_VOICE_MODE=transcribe and a transcriber key. */
    public function on(): bool
    {
        return config('services.telegram.voice') === 'transcribe' && $this->transcriber->available();
    }

    /**
     * @param  array  $message  the Telegram message (already recorded in $conversation)
     * @param  string  $via  bot | assistant (a Premium-account chat, with its business_connection_id)
     * @return bool true = the text is stored on the message
     */
    public function read(ChatConversation $conversation, TelegramUser $user, array $message, string $via = 'bot', ?string $connection = null): bool
    {
        // From someone the assistant answers.
        if (! $this->on() || SalesAssistantSetting::current()->gate($user) !== 'talk') {
            return false;
        }

        // The assistant's own lock: a turn started meanwhile (the customer typing right after, the tick) waits for the
        // text instead of answering a voice it cannot see. Released before the caller starts the turn.
        $lock = Cache::lock('sales-assistant:'.$conversation->id, 150);
        $locked = $lock->get();
        try {
            return $this->transcribe($message, (string) $user->telegram_id, (string) $conversation->external_id, $via === 'assistant' ? 'premium' : 'bot',
                fn (int $messageId, string $text) => $conversation->setVoiceText($messageId, $text, $via, $connection));
        } finally {
            if ($locked) {
                $lock->release();
            }
        }
    }

    /** A voice note in a recorded group (already stored in $conversation, channel group): text onto the member's message. */
    public function readGroup(ChatConversation $conversation, array $message): bool
    {
        // The same sender the recorded entry has: an anonymous admin or a linked channel writes as `sender_chat`
        // (Telegram then puts a service bot in `from`); any other bot is not a person.
        $senderChat = $message['sender_chat']['id'] ?? null;
        $sender = $senderChat ?? $message['from']['id'] ?? null;
        $chatId = $message['chat']['id'] ?? null;
        if (! $this->on() || ! is_scalar($sender) || ! is_scalar($chatId) || ($senderChat === null && ! empty($message['from']['is_bot']))) {
            return false;
        }
        // Only a group an admin has given a type (Telegram groups → the group → Group type): anyone can add the bot
        // to a group of their own, and that must not start paid transcription.
        if (! TelegramChat::where('chat_id', (string) $chatId)->whereNotNull('group_type')->exists()) {
            return false;
        }
        // The group's own hourly allowance too: one person can write as several senders (anonymous admin, channels).
        if (! RateLimiter::attempt('telegram-voice-group:'.$chatId, self::GROUP_PER_HOUR, fn () => true, 3600)) {
            return false;
        }

        // Groups have their own daily counters, so they cannot use up the customers' day. Everyone writing as a chat
        // (an anonymous admin, "send as channel") shares one hourly allowance per group: those identities are free to make.
        return $this->transcribe($message, (string) $sender, (string) $chatId, 'group',
            fn (int $messageId, string $text) => $conversation->setVoiceText($messageId, $text, 'bot', null, 'member'),
            'telegram-voice:group-', $senderChat !== null ? 'as-chat:'.$chatId : (string) $sender);
    }

    /**
     * @param  callable(int, string): bool  $store  writes the text onto the recorded message
     * @param  string  $counters  prefix of the daily counters (customers and groups count apart, with the same caps)
     */
    private function transcribe(array $message, string $senderId, string $chatId, string $source, callable $store, string $counters = 'telegram-voice:', ?string $hourly = null): bool
    {
        $hourly ??= $senderId; // whose hourly allowance it is
        // Voice notes only: audio files are music or recordings of unknown length.
        $voice = is_array($message['voice'] ?? null) ? $message['voice'] : null;
        $fileId = is_string($voice['file_id'] ?? null) ? $voice['file_id'] : null;
        $messageId = is_int($message['message_id'] ?? null) ? $message['message_id'] : null;
        $duration = is_numeric($voice['duration'] ?? null) ? (int) $voice['duration'] : 0;
        if (! $fileId || $messageId === null) {
            return false;
        }
        // What the sender's app states first; the real length is read from the file below.
        if ($duration < 1 || $duration > self::MAX_SECONDS || (is_numeric($voice['file_size'] ?? null) && (int) $voice['file_size'] > self::MAX_BYTES)) {
            return false;
        }

        // Free checks first: the sender's hourly allowance and whether today's caps still have room.
        $day = now()->toDateString();
        $dayKey = "{$counters}day:{$day}";
        $secondsKey = "{$counters}seconds:{$day}";
        Cache::add($dayKey, 0, now()->endOfDay());
        Cache::add($secondsKey, 0, now()->endOfDay());
        if ((int) Cache::get($secondsKey, 0) >= max(0, (int) config('services.groq.voice_daily_seconds'))
            || (int) Cache::get($dayKey, 0) >= max(0, (int) config('services.groq.voice_daily_limit'))
            || ! RateLimiter::attempt("telegram-voice:{$hourly}", self::PER_HOUR, fn () => true, 3600)) {
            return false;
        }

        $file = $this->api->downloadFile($fileId, self::MAX_BYTES);
        if (! $file) {
            $this->transcriber->downloadFailed();

            return false;
        }
        // Telegram voice is one Ogg Opus stream. A file whose length cannot be read, that is longer, or that is far
        // bigger than speech of that length can be (the length is a number the sender writes) is not sent: paid per second.
        $real = VoiceTranscriber::oggSeconds($file['body']);
        if ($real === null || $real > self::MAX_SECONDS + 1 || ! VoiceTranscriber::plausibleSize($file['body'], $real)) {
            return false;
        }

        // Only a file that will really be sent counts against the day (junk cannot use the caps up), and its seconds
        // are taken before the call, so parallel messages cannot all pass the check and a failed call still counts.
        $reserved = (int) ceil(max(1, $real));
        if (Cache::increment($dayKey) > max(0, (int) config('services.groq.voice_daily_limit'))
            || Cache::increment($secondsKey, $reserved) - $reserved >= max(0, (int) config('services.groq.voice_daily_seconds'))) {
            return false;
        }

        $result = $this->transcriber->transcribeVoice(
            ['file_id' => $fileId, 'file_unique_id' => $voice['file_unique_id'] ?? null, 'chat_id' => $chatId, 'telegram_id' => $senderId, 'message_id' => $messageId, 'source' => $source],
            $file['body'], 'voice.ogg',
        );
        if ($result === null) {
            return false;
        }
        // The transcriber measured more than the file says: the difference is counted too.
        if (($extra = (int) ceil($result['seconds'] ?? 0) - $reserved) > 0) {
            Cache::increment($secondsKey, $extra);
        }

        $text = $result['text'];
        if ($text === null || VoiceTranscriber::isHallucination($text)) {
            return false; // silence, or words Whisper-like models invent for it
        }

        return $store($messageId, mb_substr($text, 0, 1500));
    }
}
