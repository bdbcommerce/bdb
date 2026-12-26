<?php

namespace App\Services\Telegram;

use App\Models\ChatConversation;
use App\Models\Client;
use App\Models\CompanyLink;
use App\Models\SalesAssistantSetting;
use App\Models\TelegramBusinessConnection;
use App\Models\TelegramChat;
use App\Models\TelegramUser;
use App\Services\Ai\SpeechSynthesizer;
use App\Services\Companies\CompanyLookup;
use App\Services\SalesAssistant\SalesAssistant;
use App\Services\SalesAssistant\VoiceReader;
use App\Services\Uzqr\UzqrDesk;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * Records chats the bot only listens to — nothing here sends a reply:
 * - business: private chats of a Telegram Premium account that connected the bot
 *   (Telegram Business). Messages from the account owner get role "owner", the other
 *   side "user".
 * - group: groups the bot is a member of, every message as role "member" with the sender's name.
 *   The sales and alert chats (lead notifications, internal) are not recorded.
 * Edits update the stored text; deletions (business only, Telegram reports no group deletions)
 * are marked, the text is kept.
 */
class TelegramRecorder
{
    /** Message fields that are metadata, not the message itself. */
    private const META = [
        'message_id', 'message_thread_id', 'from', 'sender_chat', 'sender_boost_count', 'sender_business_bot', 'sender_tag',
        'date', 'edit_date', 'business_connection_id', 'chat', 'is_topic_message', 'is_automatic_forward', 'is_from_offline',
        'forward_origin', 'forward_from', 'forward_from_chat', 'forward_from_message_id', 'forward_signature', 'forward_sender_name', 'forward_date',
        'reply_to_message', 'external_reply', 'quote', 'reply_to_story', 'reply_to_checklist_task_id', 'via_bot',
        'has_protected_content', 'media_group_id', 'author_signature', 'paid_star_count', 'is_paid_post', 'suggested_post_info',
        'direct_messages_topic', 'text', 'entities', 'link_preview_options', 'effect_id', 'caption', 'caption_entities',
        'show_caption_above_media', 'has_media_spoiler', 'reply_markup',
    ];

    /** A chat idle longer than this, or this long, starts a new conversation. */
    private const SESSION_HOURS = 24;

    /**
     * Cache key prefix: the name/phone step was set by the Premium-account (Business) flow. The bot chat and the
     * Business chat share TelegramUser.step, so each flow only takes answers for the questions it asked.
     */
    public const BUSINESS_REGISTERING = 'telegram-business-registering:';

    private const MAX_MESSAGES = 500;

    public function __construct(private TelegramApi $api) {}

    /** The Premium account connected, changed or disconnected the bot. */
    public function connection(array $connection): void
    {
        TelegramBusinessConnection::fromTelegram($connection);
    }

    public function businessMessage(array $message, bool $edited = false): void
    {
        $message = $this->clean($message);
        $connection = $this->findConnection((string) ($message['business_connection_id'] ?? ''));
        if (! $connection || ! isset($message['chat']['id'])) {
            return;
        }

        $fromOwner = $connection->user_id !== '' && (string) ($message['from']['id'] ?? '') === $connection->user_id;
        // Sent by this bot on behalf of the account (a registration question): not the owner's answer.
        // A UzQR picture or "paid" line the bot posted at the owner's command is the manager's message, not the AI's:
        // the sales assistant then waits for the manager as after any owner message.
        $role = isset($message['sender_business_bot']) ? (UzqrDesk::isOwnPost($message) ? 'owner' : 'bot') : ($fromOwner ? 'owner' : 'user');
        // The customer's one conversation (shared with the bot chat); each message keeps the account it came through.
        // An edit goes to the session holding the original (also an older one stored as channel business).
        $conversation = ($edited ? $this->sessionWith((string) $message['chat']['id'], $connection->connection_id, $message['message_id'] ?? null) : null)
            ?? $this->conversation('telegram', $message['chat'], null, $message['from'] ?? [], $edited, 'Telegram');

        // The customer side of a Premium-account chat is listed under Customers → Contacts.
        $customer = $role === 'user' && ! $edited && isset($message['from']['id']) && (string) $message['from']['id'] === (string) $message['chat']['id']
            ? TelegramUser::fromTelegram($message['from'], 'business')
            : null;

        // An admin ticked "ask for registration info": the bot asks here, on behalf of the account.
        $asking = $customer && $customer->ask_registration && ! $customer->isRegistered()
            && $connection->is_enabled && $connection->can_reply;
        // Answers to the bot's questions are bot steps, not new questions for the team.
        $answering = $asking && in_array($customer->step, [TelegramUser::STEP_NAME, TelegramUser::STEP_PHONE], true)
            && Cache::has(self::BUSINESS_REGISTERING.$customer->telegram_id);

        $sales = $customer && $connection->is_enabled && $connection->can_reply
            && SalesAssistantSetting::current()->enabledFor('business', $customer, (string) $message['chat']['id'])
            // An admin asked for the details of a contact the assistant will only greet: the registration questions run.
            && ! ($asking && SalesAssistantSetting::current()->gate($customer) !== 'talk');
        if ($sales && ($asking || Cache::has(self::BUSINESS_REGISTERING.$customer->telegram_id))) {
            // The assistant collects the contacts itself: an earlier registration request is dropped.
            $answering = false;
            Cache::forget(self::BUSINESS_REGISTERING.$customer->telegram_id);
            // An admin's "ask for registration info": the AI is told to ask, in its next replies.
            if ($asking) {
                $customer->consultant_notes = [...(array) $customer->consultant_notes, ['at' => now()->toDateString(), 'admin' => true, 'text' => 'Politely ask for their name and phone number.']];
            }
            $customer->update(['ask_registration' => false] + (in_array($customer->step, [TelegramUser::STEP_NAME, TelegramUser::STEP_PHONE], true) ? ['step' => $customer->isRegistered() ? TelegramUser::STEP_DONE : TelegramUser::STEP_GUEST] : []));
        }
        $this->store($conversation, $message, $role, $edited, $answering, $connection->connection_id);

        // "10000 sumga uzqr" written by the account's owner: a UzQR payment code is posted in this chat.
        if ($role === 'owner' && ! $edited) {
            rescue(fn () => app(UzqrDesk::class)->premiumMessage($connection, $message));
        }

        // The sales assistant prepares a reply for the consultant (not for employees and suppliers); approved, it is
        // sent on behalf of the account. It also collects the contacts.
        if ($sales) {
            // A customer's voice note is read first (TELEGRAM_VOICE_MODE=transcribe), so the assistant answers its text.
            if ($role === 'user' && ! $edited && is_array($message['voice'] ?? null)) {
                app(VoiceReader::class)->read($conversation->refresh(), $customer, $message, 'assistant', $connection->connection_id);
            }
            if (RateLimiter::attempt('telegram-business-chat:'.$conversation->id, 15, fn () => true, 60)) {
                app(SalesAssistant::class)->businessMessage($customer, $conversation->refresh());
            }

            return;
        }

        if ($asking) {
            $this->askRegistration($customer, $conversation, $connection, $message);
        }
    }

    /**
     * Registration in a Premium-account chat, by text only (business chats have no contact button):
     * name, then a typed phone number. The language comes from the admin's choice or the customer's
     * Telegram app, so it is not asked.
     */
    private function askRegistration(TelegramUser $user, ChatConversation $conversation, TelegramBusinessConnection $connection, array $message): void
    {
        $code = $message['from']['language_code'] ?? null;
        $locale = $user->locale ?? (in_array($code, ['uz', 'ru', 'en'], true) ? $code : SalesAssistantSetting::DEFAULT_LANGUAGE);
        $text = trim((string) ($message['text'] ?? ''));

        // A name/phone step the bot chat started is answered there: here the questions start over.
        $ours = Cache::has(self::BUSINESS_REGISTERING.$user->telegram_id);

        if ($ours && $user->step === TelegramUser::STEP_NAME) {
            $name = preg_replace('/\s+/u', ' ', $text);
            if (! TelegramBot::isValidName($name) || count(explode(' ', $name)) > 4) {
                $this->sendAsAccount($conversation, $connection, __('chat.tg_name_invalid', [], $locale));

                return;
            }
            $user->update(['name' => $name, 'step' => TelegramUser::STEP_PHONE, 'locale' => $locale]);
            $this->sendAsAccount($conversation, $connection, __('chat.tg_biz_ask_phone', ['name' => $name], $locale));

            return;
        }

        if ($ours && $user->step === TelegramUser::STEP_PHONE) {
            $raw = isset($message['contact']['phone_number']) && (string) ($message['contact']['user_id'] ?? '') === (string) $user->telegram_id
                ? (string) $message['contact']['phone_number']
                : $text;
            $phone = TelegramUser::normalizePhone($raw);
            if ($phone === null) {
                $this->sendAsAccount($conversation, $connection, __('chat.tg_biz_phone_invalid', [], $locale));

                return;
            }
            // Typed, not shared with the contact button: not verified (unless it is the number already verified).
            $user->update(['phone' => $phone, 'phone_verified_at' => $phone === $user->phone ? $user->phone_verified_at : null,
                'step' => TelegramUser::STEP_DONE, 'registered_at' => now(), 'ask_registration' => false]);
            Cache::forget(self::BUSINESS_REGISTERING.$user->telegram_id);
            $this->sendAsAccount($conversation, $connection, __('chat.tg_biz_registered', [], $locale));

            return;
        }

        // First message after the admin's request: start (a name typed by the admin is not asked again).
        // The step moves on only once the question was delivered.
        $sent = $this->sendAsAccount($conversation, $connection, $user->name
            ? __('chat.tg_biz_ask_phone', ['name' => $user->name], $locale)
            : __('chat.tg_biz_ask_name', [], $locale));
        if ($sent) {
            $user->update(['locale' => $locale, 'step' => $user->name ? TelegramUser::STEP_PHONE : TelegramUser::STEP_NAME]);
            Cache::put(self::BUSINESS_REGISTERING.$user->telegram_id, true, now()->addDays(30));
        }
    }

    /** Send a message in a Premium-account chat on behalf of the account, and record it as the bot's. */
    public function sendAsAccount(ChatConversation $conversation, TelegramBusinessConnection $connection, string $text, string $role = 'bot', array $extra = [], ?string $audio = null): bool
    {
        // $audio: the text read aloud, sent as a voice message instead of the text.
        $sent = $audio === null ? $this->api->call('sendMessage', [
            'business_connection_id' => $connection->connection_id,
            'chat_id' => $conversation->external_id,
            'text' => $text,
        ]) : $this->api->sendVoice($conversation->external_id, $audio, ['business_connection_id' => $connection->connection_id] + SpeechSynthesizer::caption($text));
        if ($sent === null) {
            return false;
        }

        // Re-read: a customer message may have been stored while the request ran.
        $conversation->refresh();
        $conversation->messages = [...($conversation->messages ?? []), $extra + SpeechSynthesizer::sentAs($sent, $audio) + [
            'role' => $role, 'sender' => 'BDB bot', 'content' => $text,
            'message_id' => is_numeric($sent['message_id'] ?? null) ? (int) $sent['message_id'] : null, 'at' => now()->toIso8601String(),
            'via' => 'assistant', 'connection' => $connection->connection_id,
        ]];
        $conversation->message_count = count($conversation->messages);
        $conversation->save();

        return true;
    }

    public function businessDeleted(array $deleted): void
    {
        $ids = array_map('intval', array_filter((array) ($deleted['message_ids'] ?? []), 'is_numeric'));
        $chatId = $deleted['chat']['id'] ?? null;
        $connectionId = $deleted['business_connection_id'] ?? null;
        if (! $ids || ! is_scalar($chatId) || ! is_scalar($connectionId) || (string) $connectionId === '') {
            return;
        }

        // The deleted messages may be in an earlier session of this chat (older ones: channel business).
        $conversations = ChatConversation::where('external_id', (string) $chatId)
            ->where(fn ($q) => $q->where('channel', 'telegram')
                ->orWhere(fn ($q) => $q->where('channel', 'business')->where('business_connection_id', (string) $connectionId)))
            ->latest('updated_at')->latest('id')->limit(5)->get();

        foreach ($conversations as $conversation) {
            $messages = $conversation->messages ?? [];
            $changed = false;
            foreach ($messages as $i => $m) {
                if (in_array($m['message_id'] ?? null, $ids, true) && $conversation->viaOf($m) === 'assistant'
                    && ($conversation->channel === 'business' || ($m['connection'] ?? null) === (string) $connectionId)) {
                    $messages[$i]['deleted'] = true;
                    $changed = true;
                }
                if (in_array($m['location']['message_id'] ?? null, $ids, true) && ($m['connection'] ?? null) === (string) $connectionId) {
                    $messages[$i]['location']['deleted'] = true; // only the map pin of an answer (SalesAssistant::attach)
                    $changed = true;
                }
            }
            if ($changed) {
                $conversation->messages = $messages;
                $this->saveWithoutTouching($conversation);
            }
        }
    }

    public function groupMessage(array $message, bool $edited = false): void
    {
        $message = $this->clean($message);
        $chatId = (string) ($message['chat']['id'] ?? '');
        $internal = array_filter([config('services.telegram.chat_id'), config('services.telegram.alert_chat_id')]);
        // An admin switched recording off for this group (Conversations → Telegram groups).
        if ($chatId === '' || in_array($chatId, array_map('strval', $internal), true) || TelegramChat::isMuted($chatId)) {
            return;
        }

        $conversation = $this->conversation('group', $message['chat'], null, $message['from'] ?? [], $edited);
        $this->store($conversation, $message, 'member', $edited);
        // A voice note in a recorded group is read too (TELEGRAM_VOICE_MODE=transcribe): nobody is answered, the text
        // is kept with the group and the sender.
        if (! $edited && is_array($message['voice'] ?? null)) {
            app(VoiceReader::class)->readGroup($conversation, $message);
        }
        $this->linkGroupCompanies($chatId, (string) ($message['text'] ?? $message['caption'] ?? ''));
    }

    /** "INN 301234567" written in a group: the company (ours, 1C, registry) is linked to the group (as found by the AI). */
    private function linkGroupCompanies(string $chatId, string $text): void
    {
        if (! preg_match_all(SalesAssistant::INN_PATTERN, $text, $found)) {
            return;
        }
        $lookup = app(CompanyLookup::class);
        foreach (array_slice(array_unique(array_map(fn ($i) => Client::cleanInn($i), $found[1])), 0, 3) as $inn) {
            if (CompanyLink::where('group_chat_id', $chatId)->count() >= SalesAssistant::INNS_PER_CHAT) {
                return;
            }
            rescue(fn () => $lookup->link($lookup->find($inn, byCustomer: true), null, $chatId, 'ai'), null, false);
        }
    }

    // ---------------------------------------------------------------------------

    /** $connection: a Premium-account message (via assistant), matched only against that account's messages. */
    private function store(ChatConversation $conversation, array $message, string $role, bool $edited, bool $aside = false, ?string $connection = null): void
    {
        $entry = $this->entry($message, $role) + ($aside ? ['aside' => true] : []) + ($connection !== null ? ['via' => 'assistant', 'connection' => $connection] : []);
        $messages = $conversation->messages ?? [];
        // Message IDs are numbered per chat: the bot chat and each account's chat count separately.
        $same = fn (array $m) => ($m['message_id'] ?? null) === $entry['message_id']
            && ($connection === null || ($conversation->viaOf($m) === 'assistant' && ($m['connection'] ?? $connection) === $connection));

        // Telegram echoes the bot's own business messages; they are already recorded when sent.
        if (! $edited && $entry['message_id'] !== null && $role === 'bot'
            && collect($messages)->contains(fn ($m) => is_array($m) && ($same($m)
                // the map pin of an answer is kept on the answer's entry (SalesAssistant::attach)
                || (isset($m['location']['message_id']) && $same(['message_id' => $m['location']['message_id']] + $m))))) {
            return;
        }

        if ($edited && $entry['message_id'] !== null) {
            foreach ($messages as $i => $m) {
                if (is_array($m) && $same($m)) {
                    // A bot-step answer stays a bot step when it is edited.
                    // A voice whose caption was edited keeps the text read from it (VoiceReader).
                    $messages[$i] = ['at' => $m['at'] ?? $entry['at']] + $entry + ['edited' => true] + array_intersect_key($m, ['aside' => true])
                        + (! empty($m['transcribed']) && isset($entry['type']) && ($entry['file_id'] ?? null) === ($m['file_id'] ?? null) ? array_intersect_key($m, ['content' => true, 'transcribed' => true]) : [])
                        + (isset($entry['file_id']) && $entry['file_id'] === ($m['file_id'] ?? null) ? array_intersect_key($m, ['picture' => true]) : []);
                    $conversation->messages = $messages;
                    $conversation->reopenEdited($i, $m);
                    $this->saveWithoutTouching($conversation); // an edit does not keep the session open

                    return;
                }
            }
        }
        if ($edited) {
            // The original is in an older conversation or arrived before recording: kept, but it is
            // not a new message (does not put the chat back on "Waiting for reply").
            $entry['edited'] = true;
            $entry['late_edit'] = true;
        }

        $messages[] = $entry;
        $conversation->messages = $messages;
        $conversation->message_count = count($messages);
        if ($edited && $conversation->exists) {
            $this->saveWithoutTouching($conversation); // a late edit does not reopen an old session

            return;
        }
        $conversation->save();
    }

    /** @return array<string, mixed> */
    private function entry(array $message, string $role): array
    {
        $entry = [
            'role' => $role,
            'sender' => $this->senderName($message),
            // Telegram ID of who wrote it (a linked channel / anonymous admin: the sender chat), for the admin list.
            'sender_id' => is_scalar($message['sender_chat']['id'] ?? $message['from']['id'] ?? null) ? (string) ($message['sender_chat']['id'] ?? $message['from']['id']) : null,
            'message_id' => is_numeric($message['message_id'] ?? null) ? (int) $message['message_id'] : null,
            'at' => date('c', is_numeric($message['date'] ?? null) ? (int) $message['date'] : time()),
        ];

        return $entry + self::describe($message) + self::replyTo($message);
    }

    /** The message this one replies to (its ID in the same chat): the assistant stays silent on a reply to a message it never saw. */
    public static function replyTo(array $message): array
    {
        $id = $message['reply_to_message']['message_id'] ?? null;

        return is_numeric($id) ? ['reply_to' => (int) $id] : [];
    }

    /**
     * What a message contains: {content} for text, otherwise {type, file_id, caption?}. Every kind is
     * described — files keep their Telegram file ID, anything else (contact, location, poll, a member
     * joining…) is stored by type with file_id null.
     *
     * @return array{content: string}|array{type: string, file_id: string|null, caption?: string}
     */
    public static function describe(array $message): array
    {
        if (isset($message['text']) && is_scalar($message['text'])) {
            return ['content' => mb_substr((string) $message['text'], 0, 4000)];
        }

        $caption = isset($message['caption']) && is_scalar($message['caption']) ? mb_substr((string) $message['caption'], 0, 1000) : null;
        $kinds = array_merge(TelegramBot::FILE_TYPES, TelegramBot::OTHER_TYPES, array_diff(array_map('strval', array_keys($message)), self::META));

        foreach ($kinds as $type) {
            if (! array_key_exists($type, $message) || in_array($type, self::META, true)) {
                continue;
            }
            $value = $message[$type];
            $file = $type === 'photo' && is_array($value) ? end($value) : $value; // a photo comes in sizes; keep the largest
            $fileId = is_array($file) && is_string($file['file_id'] ?? null) ? $file['file_id'] : null;

            return ['type' => mb_substr($type, 0, 40), 'file_id' => $fileId] + ($caption !== null ? ['caption' => $caption] : []);
        }

        return ['type' => 'other', 'file_id' => null];
    }

    private function senderName(array $message): string
    {
        if (isset($message['sender_chat']['title'])) {
            return (string) $message['sender_chat']['title']; // anonymous admin or linked channel
        }
        $from = $message['from'] ?? [];
        $name = trim(($from['first_name'] ?? '').' '.($from['last_name'] ?? ''));

        return $name !== '' ? $name : (isset($from['username']) ? '@'.$from['username'] : 'Unknown');
    }

    private function conversation(string $channel, array $chat, ?TelegramBusinessConnection $connection, array $from, bool $edited = false, ?string $page = null): ChatConversation
    {
        $chatId = (string) $chat['id'];
        $title = $chat['title'] ?? (trim(($chat['first_name'] ?? '').' '.($chat['last_name'] ?? '')) ?: (isset($chat['username']) ? '@'.$chat['username'] : null));

        $conversation = $this->latest($channel, $chatId, $connection?->connection_id);
        // An edit belongs to the latest conversation however old; a new message may start a new one.
        if ($conversation && ! $edited && ($conversation->message_count >= self::MAX_MESSAGES || $conversation->updated_at < now()->subHours(self::SESSION_HOURS))) {
            $conversation = null;
        }

        $conversation ??= new ChatConversation([
            'uuid' => (string) Str::uuid(),
            'channel' => $channel,
            'external_id' => $chatId,
            'business_connection_id' => $connection?->connection_id,
            'locale' => in_array($from['language_code'] ?? null, ['uz', 'ru', 'en'], true) ? $from['language_code'] : 'ru',
            'page' => $page ?? ($connection ? 'Account: '.$connection->label() : 'Group'),
            'messages' => [],
            'message_count' => 0,
        ]);

        if ($title) {
            $conversation->title = mb_substr((string) $title, 0, 255); // follows renames
        }

        return $conversation;
    }

    /** Drop malformed fields (wrong types) so a broken update is recorded partly or skipped, never an error. */
    private function clean(array $message): array
    {
        foreach (['chat', 'from', 'sender_chat'] as $key) {
            if (array_key_exists($key, $message)) {
                $message[$key] = is_array($message[$key]) ? array_filter($message[$key], 'is_scalar') : [];
            }
        }
        foreach (['text', 'caption', 'business_connection_id', 'message_id', 'date'] as $key) {
            if (isset($message[$key]) && ! is_scalar($message[$key])) {
                unset($message[$key]);
            }
        }

        return $message;
    }

    private function saveWithoutTouching(ChatConversation $conversation): void
    {
        $conversation->timestamps = false;
        $conversation->save();
        $conversation->timestamps = true;
    }

    private function latest(string $channel, string $chatId, ?string $connectionId): ?ChatConversation
    {
        return ChatConversation::where('channel', $channel)
            ->where('external_id', $chatId)
            ->when($connectionId, fn ($q) => $q->where('business_connection_id', $connectionId))
            ->latest('updated_at')
            ->latest('id')
            ->first();
    }

    /**
     * The session of this customer that holds Premium-account message $messageId; with no such session, the oldest
     * kind still in use: an older business session when the customer has no merged conversation yet (never a new one).
     */
    private function sessionWith(string $chatId, string $connectionId, mixed $messageId): ?ChatConversation
    {
        $sessions = ChatConversation::where('external_id', $chatId)
            ->where(fn ($q) => $q->where('channel', 'telegram')
                ->orWhere(fn ($q) => $q->where('channel', 'business')->where('business_connection_id', $connectionId)))
            ->latest('id')->limit(5)->get();
        $id = is_numeric($messageId) ? (int) $messageId : null;
        $holding = $id === null ? null : $sessions->first(fn (ChatConversation $c) => collect($c->messages ?? [])->contains(fn ($m) => is_array($m)
            && ($m['message_id'] ?? null) === $id && $c->viaOf($m) === 'assistant' && ($m['connection'] ?? $connectionId) === $connectionId));

        return $holding ?? ($sessions->contains('channel', 'telegram') ? null : $sessions->first());
    }

    /** Connections made before the webhook received business_connection updates are fetched from Telegram. */
    private function findConnection(string $id): ?TelegramBusinessConnection
    {
        if ($id === '') {
            return null;
        }

        $connection = TelegramBusinessConnection::firstWhere('connection_id', $id);
        // Asked at most every 10 minutes per unknown ID, so a failing lookup is not repeated for each message.
        if (! $connection && Cache::add('telegram-business-lookup:'.$id, true, now()->addMinutes(10))
            && is_array($data = $this->api->call('getBusinessConnection', ['business_connection_id' => $id])) && isset($data['id'])) {
            $connection = TelegramBusinessConnection::fromTelegram($data);
        }

        return $connection;
    }
}
