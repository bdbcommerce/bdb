<?php

namespace App\Services\SalesAssistant;

use App\Models\AiShadowDraft;
use App\Models\ChatConversation;
use App\Models\Client;
use App\Models\ClientReminder;
use App\Models\ClientRequest;
use App\Models\CompanyInfo;
use App\Models\CompanyLink;
use App\Models\ExpertQuestion;
use App\Models\SalesAssistantSetting;
use App\Models\TelegramUser;
use App\Services\Ai\SpeechSynthesizer;
use App\Services\Ai\VoiceTranscriber;
use App\Services\AiErrorAlerts;
use App\Services\Companies\CompanyLookup;
use App\Services\Seo\SeoFiles;
use App\Services\Telegram\TelegramApi;
use App\Services\TelegramNotifier;
use App\Services\Uzqr\UzqrDesk;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;

/**
 * The consultant (TELEGRAM_CONSULTANT_ID) decides what the AI sends to customers. Every draft (AiShadowDraft) is a
 * card in their chat with the bot: Send, Send as voice (the same words read aloud, instead of the text), Correct (by text or voice → a new card) or "I'll answer myself"; for a new
 * customer the card asks how to handle them. New facts about the customer's company come as a second message and are
 * saved only on their button. Buttons: cd:{draft id}:{action}. The same drafts can be decided in the admin.
 *
 * With TELEGRAM_GROUP_ID the cards go to that group instead: any member of it may decide (the first one wins), and
 * only a reply to one of the bot's messages about a customer is an instruction — other talk in the group is left alone.
 */
class ConsultantDesk
{
    /** Working minutes without a decision: a reminder to the consultant, then a note to the sales chat. */
    public const REMIND_MINUTES = 15;

    public const ESCALATE_MINUTES = 60;

    /** The consultant has not pressed /start: tried again after this many minutes. */
    private const UNREACHABLE_MINUTES = 10;

    private const UNREACHABLE = 'consultant-unreachable';

    /** A card Telegram keeps refusing is left to the admin page. */
    private const MAX_TRIES = 15;

    /** Instructions kept per customer. */
    private const NOTES = 10;

    /** "Correct" was pressed: the next message is for that card for this long. */
    private const AWAIT_MINUTES = 30;

    private const VOICE_MAX_SECONDS = 120;

    private const VOICE_MAX_BYTES = 1_500_000;

    private const VOICE_PER_HOUR = 30;

    /** Facts about the customer's company (Claude's `profile`) → [companies column, longest value]. */
    public const FACTS = [
        'company' => ['name', 150], 'inn' => ['inn', 20], 'city' => ['city', 80], 'address' => ['address', 250],
        'vat_status' => ['vat_status', 10], 'vat_number' => ['vat_number', 20], 'industry' => ['industry', 100],
        'produces' => ['produces', 300], 'buys' => ['buys', 300], 'offer' => ['offer_ideas', 300],
    ];

    /** Pictures of one customer posted above a card (a Telegram album has up to 10), and described on the card itself. */
    private const PICTURES = 10;

    private const PICTURES_ON_CARD = 4;

    /** Where the bot answers now: the chat a button or message came from; null = the chat the cards go to. */
    private ?string $chat = null;

    /** Name of the member who pressed or wrote (group), else null. */
    private ?string $actor = null;

    private ?string $actorId = null;

    public function __construct(private TelegramApi $api, private VoiceTranscriber $transcriber, private AiErrorAlerts $alerts, private TelegramNotifier $notifier) {}

    /** The consultant's Telegram ID, or null when it is not set (or not a personal ID). */
    public static function consultantId(): ?string
    {
        $id = trim((string) config('services.telegram.consultant_id'));

        return preg_match('/^\d{3,20}$/', $id) ? $id : null;
    }

    public static function isConsultant(mixed $telegramId): bool
    {
        return is_scalar($telegramId) && self::consultantId() !== null && (string) $telegramId === self::consultantId();
    }

    /** The group that gets the cards (TELEGRAM_GROUP_ID, or a group ID in TELEGRAM_CONSULTANT_ID), or null: then the consultant's own chat with the bot. */
    public static function groupId(): ?string
    {
        foreach (['group_id', 'consultant_id'] as $key) {
            if (preg_match('/^-\d{3,20}$/', $id = trim((string) config('services.telegram.'.$key)))) {
                return $id;
            }
        }

        return null;
    }

    /** The chat the cards go to; null = nobody can approve, so nothing is prepared. */
    public static function deskId(): ?string
    {
        return self::groupId() ?? self::consultantId();
    }

    private function here(): ?string
    {
        return $this->chat ?? self::deskId();
    }

    /** The person at work: their name goes on the decision. */
    private function actBy(array $from): void
    {
        $this->actorId = (string) $from['id'];
        $this->actor = mb_substr(TelegramUser::where('telegram_id', $this->actorId)->first()?->displayName()
            ?? (trim(implode(' ', array_filter([$from['first_name'] ?? null, $from['last_name'] ?? null], 'is_string'))) ?: $this->actorId), 0, 100);
    }

    /** " — Kamola" in the group, where the others see who decided. */
    private function signed(): string
    {
        return $this->actor !== null ? ' — '.e($this->actor) : '';
    }

    /** The language the consultant reads. */
    public static function locale(): string
    {
        $locale = TelegramUser::where('telegram_id', self::consultantId())->value('locale');

        return in_array($locale, ['uz', 'ru', 'en'], true) ? $locale : 'ru';
    }

    private static function t(string $key, array $replace = []): string
    {
        return __('consultant.'.$key, $replace, self::locale());
    }

    // --- Cards ---------------------------------------------------------------------------------------------------

    /** Sends the draft's card. False when Telegram did not take it (the tick tries again). */
    public function present(AiShadowDraft $draft): bool
    {
        $this->chat = null;
        $id = self::deskId();
        if ($id === null || Cache::has(self::UNREACHABLE)) {
            return false;
        }
        // The webhook and the tick may both try: one of them sends.
        $lock = Cache::lock('consultant-card:'.$draft->id, 180);
        if (! $lock->get()) {
            return false;
        }
        try {
            $draft->refresh();
            if ($draft->status !== 'pending' || ($draft->card_sent_at && ($draft->context['to'] ?? null) === $id)) {
                return false;
            }

            return $this->sendCard($draft, $id);
        } finally {
            $lock->release();
        }
    }

    private function sendCard(AiShadowDraft $draft, string $id): bool
    {
        $this->showPictures($draft);
        [$text, $apart] = $this->card($draft);
        $before = clone $draft; // its card in another chat, when the cards moved
        $draft->card_message_id = null; // a card of an earlier consultant is not ours to reply to
        $silent = ! SalesAssistantSetting::current()->isWorkingTime();
        $sent = $apart && $this->say('<b>#'.$draft->id.' '.self::t('prepared').'</b>'."\n<blockquote>".e($draft->draft).'</blockquote>', for: $draft, silent: $silent) === null
            ? null : $this->say($text, $this->buttons($draft), $draft, $silent);
        if ($sent === null) {
            $error = (array) $this->api->lastError;
            if (($error['status'] ?? 0) === 403 || preg_match('/chat not found|upgraded to a supergroup/i', (string) ($error['description'] ?? ''))) {
                Cache::put(self::UNREACHABLE, true, now()->addMinutes(self::UNREACHABLE_MINUTES));
                self::groupId() !== null
                    ? $this->alerts->report('Sales assistant: cannot write to the approval group', 'Customers wait for approval. Add the bot to the group with TELEGRAM_GROUP_ID and check the ID in .env (it changes when Telegram turns the group into a supergroup).', 'Sales assistant')
                    : $this->alerts->report('Sales assistant: cannot write to the consultant', 'Customers wait for their approval. The person with TELEGRAM_CONSULTANT_ID must open the bot and press /start.', 'Sales assistant');
            } else { // this card only: the others go on
                $tries = (int) ($draft->context['tries'] ?? 0) + 1;
                $draft->update(['context' => ['tries' => $tries] + (array) $draft->context]);
                $tries === 3 && $this->alerts->report('Sales assistant: a card for the consultant was not delivered', "Telegram refused card #{$draft->id}. Answer it in the admin: Inbox → Replies to approve.", 'Sales assistant');
            }

            return false;
        }
        $moved = ($draft->context['to'] ?? $id) !== $id; // the facts are offered again where the card is now
        $moved && $this->removeButtons($before);
        $draft->update(['card_message_id' => is_scalar($sent['message_id'] ?? null) ? (string) $sent['message_id'] : null, 'card_sent_at' => now(),
            'context' => ['to' => $id] + array_diff_key((array) $draft->context, $moved ? ['facts_shown' => 1] : [])]);
        $this->presentFacts($draft);

        return true;
    }

    /** shown | refused (not a picture) | failed (Telegram or the download: tried again with the next card) | null = never tried. */
    private static function pictureKey(ChatConversation $conversation, string $fileId): string
    {
        return 'consultant-picture:'.self::deskId().':'.$conversation->external_id.':'.md5($fileId);
    }

    /** The customer sent a picture or file that no card has brought to the consultant yet. */
    public static function hasNewPicture(ChatConversation $conversation): bool
    {
        return collect(PictureReader::waiting($conversation))->contains(fn ($m) => ! Cache::has(self::pictureKey($conversation, $m['file_id'])));
    }

    /** The customer's pictures themselves, above the card, each once with what is on it. A reply to one means that customer. */
    private function showPictures(AiShadowDraft $draft): void
    {
        $conversation = $draft->conversation?->latestSession();
        if (! $conversation) {
            return;
        }
        $name = mb_strimwidth((string) ($conversation->telegramUser?->displayName() ?? 'Telegram '.$conversation->external_id), 0, 80, '…');
        $missing = false;
        $waiting = PictureReader::waiting($conversation);
        foreach (array_slice($waiting, -self::PICTURES, null, true) as $i => $m) {
            $key = self::pictureKey($conversation, $m['file_id']);
            $state = Cache::get($key);
            if ($state === 'shown') {
                continue;
            }
            // A photo is always one; a file only when its content is a picture or a PDF — never an unknown file.
            $picture = $m['type'] === 'photo' || filled($m['picture'] ?? null) ? true : ($state === 'refused' ? false : app(PictureReader::class)->isPicture($m['file_id']));
            if (! $picture) {
                Cache::put($key, $picture === null ? 'failed' : 'refused', now()->addDays(14));
                $missing = true;

                continue;
            }
            $sent = $this->api->call($m['type'] === 'photo' ? 'sendPhoto' : 'sendDocument', ['chat_id' => self::deskId(), $m['type'] => $m['file_id'], 'disable_notification' => true,
                'caption' => trim('🖼 #'.$draft->id.' '.$name.(count($waiting) > 1 ? ' · '.($i + 1) : '')."\n".mb_strimwidth((string) ($m['picture'] ?? ''), 0, 800, '…'))]);
            if ($sent === null) {
                $missing = true;
                if ((((array) $this->api->lastError)['status'] ?? null) === 403) {
                    break; // the consultant cannot be reached: the card finds out too
                }
                Cache::put($key, 'failed', now()->addDays(14));

                continue;
            }
            Cache::put($key, 'shown', now()->addDays(14));
            is_scalar($sent['message_id'] ?? null) && Cache::put(self::messageKey($sent['message_id'], self::deskId()), $draft->id, now()->addDays(14));
        }
        if ($missing !== ! empty($draft->context['not_shown'])) {
            $draft->update(['context' => ['not_shown' => $missing] + (array) $draft->context]);
        }
    }

    /** The waiting "how should I handle them?" card after the customer wrote more: changed in place. */
    public function refreshCard(AiShadowDraft $draft): void
    {
        if (! $draft->card_message_id || ($draft->context['to'] ?? null) !== self::deskId()) {
            return; // not delivered yet: the tick sends it with the new text
        }
        $this->showPictures($draft);
        $this->api->call('editMessageText', ['chat_id' => self::deskId(), 'message_id' => (int) $draft->card_message_id, 'text' => $this->card($draft)[0],
            'parse_mode' => 'HTML', 'link_preview_options' => ['is_disabled' => true], 'reply_markup' => ['inline_keyboard' => $this->buttons($draft)]]);
    }

    /** @return array{0: string, 1: bool} the card, and whether the prepared text needs a message of its own (Telegram: 4096) */
    private function card(AiShadowDraft $draft): array
    {
        $user = $draft->conversation?->telegramUser;
        $context = (array) $draft->context;
        $e = fn ($v, int $max) => e(mb_strimwidth((string) $v, 0, $max, '…'));
        $build = function (int $room, bool $apart) use ($draft, $user, $context, $e) {
            $lines = ['<b>'.self::t('title_'.$draft->kind, ['id' => $draft->id]).'</b>',
                '👤 '.$e($user?->displayName() ?? 'Telegram '.$draft->conversation?->external_id, 80)
                    .($user?->username ? ' (@'.$e($user->username, 40).')' : '').' · '.self::t($draft->conversation?->via() === 'assistant' ? 'chat_premium' : 'chat_bot')];
            $links = $user?->companyLinks()->with('client')->limit(3)->get()->filter(fn ($l) => $l->client) ?? collect();
            $links->isNotEmpty() && $lines[] = '🏢 '.$links->map(fn ($l) => $e($l->client->name, 60).($l->byManager() ? '' : ' <i>('.self::t('unconfirmed').')</i>'))->implode(', ');
            // The end is the newest part.
            $asked = (string) ($context['asked'] ?? '');
            $asked !== '' && array_push($lines, '', '<b>'.self::t('wrote').'</b> «'.(mb_strlen($asked) > $room ? '…' : '').e(mb_substr($asked, -$room)).'»');
            // The latest ones; each posted picture has its own words under it as well.
            $all = array_filter((array) ($context['pictures'] ?? []), 'is_string');
            $pictures = array_slice($all, -self::PICTURES_ON_CARD, null, true);
            $several = $pictures && (array_key_last($all) > 1 || ($draft->conversation && count(PictureReader::waiting($draft->conversation->latestSession())) > 1));
            foreach ($pictures as $number => $picture) {
                array_push($lines, '', '🖼 <b>'.self::t('on_picture').($several ? ' '.$number : '').':</b> '.$e($picture, max(100, intdiv(min(1200, $room), count($pictures)))));
            }
            count($all) > count($pictures) && $lines[] = '<i>'.self::t('more_pictures', ['count' => count($all) - count($pictures)]).'</i>';
            ! empty($context['not_shown']) && array_push($lines, '', '📎 '.self::t('file_not_shown'));
            filled($context['note'] ?? null) && array_push($lines, '', '🔎 '.$e($context['note'], min(600, $room)));
            ! empty($context['failed']) && array_push($lines, '', '⚠️ '.self::t($draft->draft === '' ? 'ai_failed' : 'ai_failed_old'));
            filled($context['question'] ?? null) && array_push($lines, '', '❓ <b>'.self::t('unsure').'</b> '.$e($context['question'], min(300, $room)));
            if (isset($context['reminder']['at'])) {
                array_push($lines, '', '⏰ '.self::t('reminder_set', ['at' => Carbon::parse($context['reminder']['at'])->setTimezone(SalesAssistantSetting::TZ)->format('d.m.Y H:i')]));
            }
            // The whole text: "Send" sends exactly this.
            $draft->draft !== '' && array_push($lines, '', '<b>'.self::t('prepared').'</b>'.($apart ? ' '.self::t('above') : ''), ...($apart ? [] : ['<blockquote>'.e($draft->draft).'</blockquote>']));
            ! empty($context['phone_button']) && $draft->draft !== '' && $draft->conversation?->via() !== 'assistant' && $lines[] = '📱 '.self::t('phone_button');
            $draft->draft !== '' && $this->askedByVoice($draft) && app(SpeechSynthesizer::class)->canSpeak($draft->draft) && array_push($lines, '', '🎙 '.self::t('offer_voice'));
            if (! empty($context['location']) && $draft->draft !== '' && $point = CompanyInfo::instance()->officePoint()) {
                $lines[] = '📍 '.self::t('with_location', ['url' => "https://yandex.uz/maps/?pt={$point[1]},{$point[0]}&amp;z=17"]);
            }
            ! empty($context['location_unknown']) && $lines[] = '📍 '.self::t('location_unknown');
            array_push($lines, '', '<i>'.self::t($draft->draft === '' ? 'how_instruction' : 'how_answer').'</i>');

            return implode("\n", $lines);
        };
        $length = fn (string $html) => strlen(mb_convert_encoding(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'), 'UTF-16LE', 'UTF-8')) / 2;
        foreach ([[1200, false], [500, false], [200, false], [800, true], [200, true]] as [$room, $apart]) {
            if ($length($text = $build($room, $apart)) <= 4000) {
                break;
            }
        }

        return [$text, $apart];
    }

    /** The message this draft answers was a voice message (a reminder answers none). */
    private function askedByVoice(AiShadowDraft $draft): bool
    {
        $last = collect($draft->conversation?->messages ?? [])->last(fn ($m) => is_array($m) && ($m['role'] ?? null) === 'user' && empty($m['deleted']) && empty($m['late_edit']));

        return $draft->kind !== 'reminder' && ($last['type'] ?? null) === 'voice';
    }

    private function buttons(AiShadowDraft $draft): array
    {
        $context = (array) $draft->context;
        $user = $draft->conversation?->telegramUser;
        $b = fn (string $key, string $action) => ['text' => self::t($key), 'callback_data' => "cd:{$draft->id}:{$action}"];
        $rows = $draft->draft === ''
            ? [[$b('btn_auto', 'auto')], [$b('btn_own', 'own')]]
            : [[$b('btn_send', 'send'), $b('btn_fix', 'fix')], [$b($draft->kind === 'reminder' ? 'btn_skip' : 'btn_own', 'own')]];
        if ($draft->draft !== '' && app(SpeechSynthesizer::class)->canSpeak($draft->draft)) {
            // A voice message is best answered by voice: that button comes first then.
            array_splice($rows, $this->askedByVoice($draft) ? 0 : 1, 0, [[$b('btn_voice', 'voice')]]);
        }
        // The AI could not answer: the consultant may pass the question to the experts (ExpertDesk).
        if (filled($context['question'] ?? null) && empty($context['expert_asked']) && ExpertDesk::available()) {
            $rows[] = [$b('btn_expert', 'expert')];
        }
        if ($user && $user->contact_type === null) {
            $rows[] = [$b('btn_client', 'client'), $b('btn_supplier', 'supplier'), $b('btn_employee', 'employee')];
        }
        isset($context['reminder']['id']) && $rows[] = [$b('btn_noremind', 'noremind')];

        return $rows;
    }

    /** New facts about the company, with a button to save them. Not repeated while they stay the same. */
    private function presentFacts(AiShadowDraft $draft): void
    {
        $context = (array) $draft->context;
        $facts = (array) ($context['facts'] ?? []);
        if (! $facts || ($context['facts_shown'] ?? null) === md5(json_encode($facts))) {
            return;
        }
        $user = $draft->conversation?->telegramUser;
        $link = self::companyLink($user);
        $label = fn ($k, $v) => e($k === 'vat_status' ? self::t('vat_'.$v) : (string) $v);
        $lines = [];
        if ($link) {
            $lines[] = '🏢 '.e($link->client->name).($link->client->inn ? ' · '.self::t('fact_inn').' '.e($link->client->inn) : '');
            $link->byManager() || $lines[] = '⚠️ '.self::t('facts_confirm_link');
        }
        foreach ($facts as $k => $v) {
            $was = $link?->byManager() && ! in_array($k, ['company', 'inn'], true) ? $link->client->{self::FACTS[$k][0]} : null;
            $lines[] = '• <b>'.self::t('fact_'.$k).':</b> '.$label($k, $v).(filled($was) ? ' <i>('.self::t('fact_was').' '.$label($k, mb_strimwidth((string) $was, 0, 100, '…')).')</i>' : '');
        }
        $this->say('📇 <b>'.self::t('facts_title', ['id' => $draft->id]).'</b> '.e($user?->displayName())."\n\n".implode("\n", $lines),
            [[['text' => self::t('btn_facts'), 'callback_data' => "cd:{$draft->id}:facts"]]], $draft, true);
        $draft->update(['context' => ['facts_shown' => md5(json_encode($facts))] + (array) $draft->context]);
    }

    /** An agreed reminder the AI cannot prepare (no chat left, or it is off there). False = not told, try again. */
    public function remindByHand(ClientReminder $reminder): bool
    {
        $user = $reminder->telegramUser;

        return $this->say(self::t('remind_by_hand', ['name' => e($user->displayName() ?? 'Telegram '.$user->telegram_id), 'reason' => e((string) $reminder->reason),
            'url' => e(SeoFiles::publicUrl(route('admin.telegram-users.show', $user)))])) !== null;
    }

    /** Only to know, nothing to decide: the customer greeted, or ended the conversation. False = not delivered. */
    public function inform(ChatConversation $conversation, string $key, string $wrote, string $answer = ''): bool
    {
        if (self::deskId() === null || Cache::has(self::UNREACHABLE)) {
            return false;
        }
        $user = $conversation->telegramUser;

        return $this->say('👤 '.e(mb_strimwidth((string) ($user?->displayName() ?? 'Telegram '.$conversation->external_id), 0, 80, '…')).' · '.self::t($conversation->via() === 'assistant' ? 'chat_premium' : 'chat_bot')
            ."\n<b>".self::t('wrote').'</b> «'.e(mb_substr($wrote, -500))."»\n\n".self::t($key, ['text' => e($answer)])
            ."\n<a href=\"".e(SeoFiles::publicUrl(route('admin.chat-conversations.show', $conversation))).'">'.self::t('open_chat').'</a>', silent: true) !== null;
    }

    /** An edited message changes nothing: say so. */
    public function edited(): void
    {
        $this->say(self::t('edited'));
    }

    /** $for: the draft the message is about — shown as a reply to its card, and a reply to it means that customer. */
    private function say(string $text, array $buttons = [], ?AiShadowDraft $for = null, bool $silent = false): ?array
    {
        $chat = $this->here();
        // A reply only to a card of the same chat: IDs are numbered per chat.
        $card = ($for?->context['to'] ?? $chat) === $chat ? $for?->card_message_id : null;
        $result = $this->api->call('sendMessage', ['chat_id' => $chat, 'text' => $text, 'parse_mode' => 'HTML', 'link_preview_options' => ['is_disabled' => true]]
            + ($silent ? ['disable_notification' => true] : [])
            + ($card ? ['reply_parameters' => ['message_id' => (int) $card, 'allow_sending_without_reply' => true]] : [])
            + ($buttons ? ['reply_markup' => ['inline_keyboard' => $buttons]] : []));
        if ($for && is_array($result) && is_scalar($result['message_id'] ?? null)) {
            Cache::put(self::messageKey($result['message_id'], $chat), $for->id, now()->addDays(14));
        }

        return is_array($result) ? $result : null;
    }

    private static function messageKey(mixed $messageId, ?string $chat): string
    {
        return 'consultant-message:'.$chat.':'.$messageId;
    }

    public function removeButtons(AiShadowDraft $draft): void
    {
        $draft->card_message_id && in_array($to = $draft->context['to'] ?? null, array_filter([self::groupId(), self::consultantId()]), true)
            && $this->api->call('editMessageReplyMarkup', ['chat_id' => $to, 'message_id' => (int) $draft->card_message_id, 'reply_markup' => ['inline_keyboard' => []]]);
    }

    // --- The consultant's buttons and messages -------------------------------------------------------------------

    /** Returns true when the button is one of ours (also when somebody else pressed it: then nothing happens). */
    public function callback(array $query): bool
    {
        if (! preg_match('/^cd:(\d{1,18}):([a-z]+)$/', is_string($query['data'] ?? null) ? $query['data'] : '', $m)) {
            return false;
        }
        $from = $query['from']['id'] ?? null;
        $chat = is_scalar($query['message']['chat']['id'] ?? null) ? (string) $query['message']['chat']['id'] : null;
        if (self::groupId() !== null && $chat === self::groupId()) {
            // Only members see the group's messages: whoever presses there may decide.
            if (! is_scalar($from)) {
                return true;
            }
            $this->actBy($query['from']);
        } elseif (! self::isConsultant($from)) {
            return true;
        } else { // their own chat, also for a card sent there before the group was set
            $this->chat = self::consultantId();
        }
        is_scalar($query['id'] ?? null) && $this->api->call('answerCallbackQuery', ['callback_query_id' => (string) $query['id']]);
        $draft = AiShadowDraft::with('conversation')->find((int) $m[1]);
        if (! $draft) {
            return true;
        }
        // These stay useful after the reply itself was decided.
        if ($m[2] === 'facts') {
            $this->saveFacts($draft);

            return true;
        }
        if ($m[2] === 'noremind') {
            $done = ClientReminder::whereKey($draft->context['reminder']['id'] ?? 0)->where('status', 'planned')->update(['status' => 'cancelled']);
            $this->say(self::t($done ? 'reminder_cancelled' : 'reminder_gone'));

            return true;
        }
        if ($draft->status !== 'pending') {
            $this->say(self::t('outdated', ['id' => $draft->id]));

            return true;
        }
        match ($m[2]) {
            'send' => $this->approve($draft),
            'voice' => $this->approveVoice($draft),
            'fix' => $this->await($draft),
            'own' => $this->drop($draft),
            'expert' => $this->say(self::t($this->askExperts($draft) ? 'expert_asked' : 'expert_not_asked'), for: $draft),
            'auto' => $draft->draft === '' ? $this->correct($draft, 'Prepare the answers yourself from our knowledge and catalog; I check them.') : null,
            'client', 'supplier', 'employee' => $this->setType($draft, $m[2]),
            default => null,
        };

        return true;
    }

    /**
     * A private message to the bot. Every message of the consultant is handled here (they are never a customer);
     * false only for others, and when an expert question waits for the same person's answer.
     */
    public function message(TelegramUser $user, array $message): bool
    {
        if (! self::isConsultant($user->telegram_id)) {
            return false;
        }
        $this->chat = self::consultantId();
        self::groupId() === null && Cache::forget(self::UNREACHABLE); // they wrote: the bot can reach them
        $text = is_string($message['text'] ?? null) ? trim($message['text']) : '';
        if (str_starts_with($text, '/start')) {
            $this->say(self::t('start'));
            $this->tick();

            return true;
        }
        if (! empty($message['forward_origin']) || ! empty($message['forward_date'])) { // somebody else's words are no instruction
            $this->say(self::t('no_forward'));

            return true;
        }
        $holdsQuestion = $user->isExpert() && ExpertQuestion::where('status', 'asked')->where('expert_id', $user->id)->exists();
        $repliedTo = $message['reply_to_message']['message_id'] ?? null;
        $draft = null;
        if (is_scalar($repliedTo)) {
            $draft = $this->draftOf($repliedTo);
            if (! $draft) { // never guess the customer: the expert's question, or ask
                $holdsQuestion || $this->say(self::t('which_card'));

                return ! $holdsQuestion;
            }
        }
        $draft = $draft ? $this->current($draft) : null;
        if ($draft && $draft->status !== 'pending') {
            $this->say(self::t('outdated', ['id' => $draft->id]));

            return true;
        }
        // Without a reply only the cards of this chat are meant, never one that waits in the group.
        $mine = fn () => AiShadowDraft::waiting()->whereNotNull('card_message_id')->where('context->to', self::consultantId());
        $draft ??= $mine()->where('awaiting_at', '>=', now()->subMinutes(self::AWAIT_MINUTES))->latest('awaiting_at')->first();
        if (! $draft && $holdsQuestion) {
            if (! $mine()->exists()) {
                return false;
            }
            $this->say(self::t('which_one')); // a card and an expert question wait: which one is meant?

            return true;
        }
        if (! $draft) {
            // No card chosen: clear only when exactly one waits.
            $waiting = $mine()->limit(2)->get();
            if ($waiting->count() !== 1) {
                $this->say(self::t($waiting->isEmpty() ? 'nothing_waits' : 'which_card'));

                return true;
            }
            $draft = $waiting->first();
        }
        $this->instruct($draft, $message, $text);

        return true;
    }

    /**
     * A message in the approval group. Ours only when it is a reply to a card (or to another message about a customer);
     * everything else there goes its usual way. Returns true when it was handled.
     */
    public function groupMessage(array $message, bool $edited = false): bool
    {
        $chat = $message['chat']['id'] ?? null;
        $repliedTo = $message['reply_to_message']['message_id'] ?? null;
        if (self::groupId() === null || ! is_scalar($chat) || (string) $chat !== self::groupId() || ! is_scalar($repliedTo) || ! ($draft = $this->draftOf($repliedTo))) {
            return false;
        }
        $from = $message['from'] ?? null;
        // Only words are an instruction: an invoice photo or "10000 sumga uzqr" sent as a reply goes its usual way.
        $words = is_string($message['text'] ?? null) ? trim($message['text']) : '';
        if (($words === '' && ! is_array($message['voice'] ?? null)) || UzqrDesk::parse($words) !== null) {
            return false;
        }
        if (is_array($sender = $message['sender_chat'] ?? null)) {
            // An anonymous admin writes as the group itself; another chat (a linked channel) is not a member.
            if ((string) (is_scalar($sender['id'] ?? null) ? $sender['id'] : '') !== self::groupId()) {
                return false;
            }
            $from = ['id' => self::groupId(), 'first_name' => is_string($sender['title'] ?? null) ? $sender['title'] : 'Group admin'];
        } elseif (! is_array($from) || ! is_scalar($from['id'] ?? null) || ! empty($from['is_bot'])) {
            return false;
        }
        $this->actBy($from);
        if ($edited) {
            $this->edited();

            return true;
        }
        if (! empty($message['forward_origin']) || ! empty($message['forward_date'])) {
            $this->say(self::t('no_forward'), for: $draft);

            return true;
        }
        $draft = $this->current($draft);
        if ($draft->status !== 'pending') {
            $this->say(self::t('outdated', ['id' => $draft->id]));

            return true;
        }
        $this->instruct($draft, $message, $words);

        return true;
    }

    /** The draft a message of ours in this chat was about. */
    private function draftOf(mixed $messageId): ?AiShadowDraft
    {
        return AiShadowDraft::find(Cache::get(self::messageKey($messageId, $this->here())) ?? 0)
            ?? AiShadowDraft::where('card_message_id', (string) $messageId)->where('context->to', $this->here())->latest('id')->first();
    }

    /** The customer wrote more meanwhile: the words are for the version that waits now. */
    private function current(AiShadowDraft $draft): AiShadowDraft
    {
        return $draft->status !== 'stale' ? $draft
            : (AiShadowDraft::waiting()->whereIn('chat_conversation_id', ChatConversation::query()->sameChatAs($draft->conversation)->select('id'))->latest('id')->first() ?? $draft);
    }

    /** The words (or the voice) for a chosen draft. */
    private function instruct(AiShadowDraft $draft, array $message, string $text): void
    {
        if (is_array($message['voice'] ?? null)) {
            $text = $this->transcribe($message['voice']);
            if ($text === null) {
                $this->say(self::t('voice_failed'));

                return;
            }
        }
        if ($text === '' || str_starts_with($text, '/')) {
            $this->say(self::t('text_or_voice'));

            return;
        }
        $this->correct($draft, mb_substr($text, 0, 3000));
    }

    /** The question the AI could not answer goes to the experts; their answer comes back as a new card. */
    protected function askExperts(AiShadowDraft $draft): bool
    {
        $c = (array) $draft->context;
        if (blank($c['question'] ?? null) || ! empty($c['expert_asked']) || ! ExpertDesk::available()) {
            return false;
        }
        $asked = app(ExpertDesk::class)->ask($draft->conversation, $draft->conversation->telegramUser, $c['question'], (string) ($c['expert_draft'] ?? ''), (string) ($c['topic'] ?? ''),
            (string) ($c['knowledge_kind'] ?? ''), (string) ($c['department'] ?? ''), mb_substr((string) ($c['asked'] ?? ''), -1000), ClientRequest::find($c['client_request_id'] ?? 0), (string) ($c['language'] ?? SalesAssistantSetting::DEFAULT_LANGUAGE));
        $asked && $draft->update(['context' => ['expert_asked' => true] + $c]);

        return (bool) $asked;
    }

    private function await(AiShadowDraft $draft): void
    {
        AiShadowDraft::whereNotNull('awaiting_at')->update(['awaiting_at' => null]); // one at a time
        $draft->update(['awaiting_at' => now()]);
        $this->say(self::t($this->here() === self::groupId() ? 'fix_prompt_group' : 'fix_prompt', ['id' => $draft->id]), for: $draft);
    }

    /** "Send as voice": the same words as a voice message, without the text. No voice made = nothing is sent. */
    private function approveVoice(AiShadowDraft $draft): void
    {
        if (trim($draft->draft) === '' || $this->customerWroteMore($draft)) {
            return;
        }
        $lock = Cache::lock('consultant-voice:'.$draft->id, 120);
        if (! $lock->get()) {
            return; // pressed twice: the first press is at work
        }
        try {
            $awaiting = $draft->awaiting_at;
            $this->api->call('sendChatAction', ['chat_id' => $this->here(), 'action' => 'record_voice']);
            $language = (string) ($draft->context['language'] ?? ($draft->conversation->latestSession()->sales_state ?? [])['language'] ?? SalesAssistantSetting::DEFAULT_LANGUAGE);
            $audio = app(SpeechSynthesizer::class)->synthesize($draft->draft, $language, 'draft-'.$draft->id);
            if ($audio === null) {
                $this->say(self::t('voice_not_made'), for: $draft);

                return;
            }
            $draft->refresh()->unsetRelation('conversation'); // making the voice took seconds: decided or replaced meanwhile?
            if ($draft->status !== 'pending') {
                $this->say(self::t('outdated', ['id' => $draft->id]));

                return;
            }
            if ($draft->awaiting_at && $draft->awaiting_at->getTimestamp() !== $awaiting?->getTimestamp()) {
                return; // "Correct" was pressed: they are asked what to change
            }
            $this->approve($draft, $audio);
        } finally {
            $lock->release();
        }
    }

    /** The customer wrote again (or changed a message) after this draft: shown once before an outdated answer goes out. */
    private function customerWroteMore(AiShadowDraft $draft): bool
    {
        $context = (array) $draft->context;
        $latest = SalesAssistant::unanswered($draft->conversation->latestSession());
        if ($draft->context !== null && $latest !== (string) ($context['asked'] ?? '') && ($context['warned'] ?? null) !== md5($latest)) {
            $draft->update(['context' => ['warned' => md5($latest)] + $context]);
            $this->say(self::t('newer', ['text' => e(mb_substr($latest, -500))]), for: $draft);

            return true;
        }

        return false;
    }

    /** $audio: the draft read aloud, sent instead of the text. */
    private function approve(AiShadowDraft $draft, ?string $audio = null): void
    {
        if (trim($draft->draft) === '' || $this->customerWroteMore($draft)) {
            return;
        }
        $name = $this->actor ?? TelegramUser::where('telegram_id', self::consultantId())->first()?->displayName() ?? 'Consultant';
        if (! app(SalesAssistant::class)->sendDraft($draft, $draft->draft, $name, $audio)) {
            $this->say(self::t($audio !== null && $draft->fresh()?->status === 'pending' ? 'voice_refused' : 'not_sent'), for: $draft);

            return;
        }
        $this->removeButtons($draft);
        $this->say(self::t($audio === null ? 'sent' : 'sent_voice').$this->signed()
            .(empty($draft->context['location_failed']) ? '' : "\n".self::t('no_location')), for: $draft);
    }

    /** False when it was sent or replaced a moment ago. */
    private function discard(AiShadowDraft $draft): bool
    {
        $done = AiShadowDraft::whereKey($draft->id)->where('status', 'pending')->update(['status' => 'discarded', 'awaiting_at' => null, 'decided_by' => $this->actor ?? 'Consultant', 'decided_at' => now()]);
        $done && $this->removeButtons($draft);

        return (bool) $done;
    }

    private function drop(AiShadowDraft $draft): void
    {
        if (! $this->discard($draft)) {
            $this->say(self::t('outdated', ['id' => $draft->id]));

            return;
        }
        $this->say(self::t($draft->kind === 'reminder' ? 'skipped' : 'own_done',
            ['url' => e(SeoFiles::publicUrl(route('admin.chat-conversations.show', $draft->conversation)))]).$this->signed(), for: $draft);
    }

    /** An instruction or correction: kept for this customer, and the AI prepares a new version to approve. */
    private function correct(AiShadowDraft $draft, string $text): void
    {
        $this->api->call('sendChatAction', ['chat_id' => $this->here(), 'action' => 'typing']);
        // Kept first: a customer message arriving during the turn must not lose it.
        if ($user = $draft->conversation?->telegramUser) {
            $notes = array_filter((array) $user->consultant_notes, fn ($n) => ($n['text'] ?? '') !== mb_substr($text, 0, 1000)); // repeated after "busy"
            $user->update(['consultant_notes' => array_slice([...$notes, array_filter(['at' => now()->setTimezone(SalesAssistantSetting::TZ)->toDateString(), 'text' => mb_substr($text, 0, 1000),
                'about' => $draft->draft === '' ? null : mb_strimwidth((string) ($draft->context['asked'] ?? ''), 0, 150, '…')])], -self::NOTES)]);
        }
        $result = app(SalesAssistant::class)->rework($draft, $text);
        $result === 'ok' || $this->say(self::t($result === 'busy' ? 'busy' : 'failed'), for: $draft);
    }

    private function setType(AiShadowDraft $draft, string $type): void
    {
        $user = $draft->conversation?->telegramUser;
        if (! $user || $user->contact_type !== null) {
            return;
        }
        $user->update(['contact_type' => $type, 'assigned_at' => now()]);
        if ($type !== TelegramUser::TYPE_CLIENT) { // the AI does not talk with them
            $this->discard($draft);
        }
        $this->say(self::t('type_'.$type), for: $draft);
    }

    private function transcribe(array $voice): ?string
    {
        if (! is_string($voice['file_id'] ?? null) || (int) (is_numeric($voice['duration'] ?? null) ? $voice['duration'] : 0) > self::VOICE_MAX_SECONDS
            || ! RateLimiter::attempt('consultant-voice', self::VOICE_PER_HOUR, fn () => true, 3600)) {
            return null;
        }
        $file = $this->api->downloadFile($voice['file_id'], self::VOICE_MAX_BYTES);
        $real = $file ? VoiceTranscriber::oggSeconds($file['body']) : null;
        // A paid transcriber gets nothing whose real length cannot be measured.
        if (! $file || ($real !== null && $real > self::VOICE_MAX_SECONDS + 1) || ($real === null && $this->transcriber->paid())) {
            return null;
        }
        $result = $this->transcriber->transcribeVoice(['file_id' => $voice['file_id'], 'file_unique_id' => $voice['file_unique_id'] ?? null,
            'telegram_id' => $this->actorId ?? self::consultantId(), 'source' => 'expert'], $file['body'], 'voice.ogg');
        $text = is_array($result) ? trim((string) ($result['text'] ?? '')) : '';

        return $text === '' || VoiceTranscriber::isHallucination($text) ? null : $text;
    }

    // --- The customer's company ----------------------------------------------------------------------------------

    /** The company the facts belong to: the one a manager linked, else the newest link. */
    private static function companyLink(?TelegramUser $user): ?CompanyLink
    {
        return $user?->exists ? $user->companyLinks()->with('client')->get()->filter(fn ($l) => $l->client)->sortByDesc(fn ($l) => [$l->byManager(), $l->id])->first() : null;
    }

    /** Claude's `profile`, cleaned, without what the company card already says. @return array<string, string> */
    public static function newFacts(?TelegramUser $user, array $profile): array
    {
        $company = self::companyLink($user)?->client;
        $facts = [];
        foreach (self::FACTS as $key => [$column, $max]) {
            $value = is_scalar($profile[$key] ?? null) ? mb_substr(CompanyLookup::oneLine((string) $profile[$key]), 0, $max) : '';
            $value = match ($key) {
                'inn' => Client::isInn($inn = Client::cleanInn($value)) ? $inn : '',
                'vat_number' => (string) Client::cleanInn($value),
                'vat_status' => isset(Client::VAT[$value]) ? $value : '',
                default => $value,
            };
            if ($value !== '' && mb_strtolower($value) !== mb_strtolower((string) $company?->{$column})) {
                $facts[$key] = $value;
            }
        }

        return $facts;
    }

    /** The consultant confirmed the facts: they go to the company card (created and linked when there is none). */
    private function saveFacts(AiShadowDraft $draft): void
    {
        $context = (array) $draft->context;
        $facts = array_intersect_key((array) ($context['facts'] ?? []), self::FACTS);
        $user = $draft->conversation?->telegramUser;
        if (! $facts || ! $user || ! empty($context['facts_saved'])) {
            $this->say(self::t('facts_already'));

            return;
        }
        $lookup = app(CompanyLookup::class);
        $link = self::companyLink($user);
        $company = $link?->client;
        // Another INN is another company: ours, from 1C / the registry, or a new one.
        if (isset($facts['inn']) && $company?->inn !== $facts['inn'] && ($company === null || filled($company->inn))) {
            $company = Client::where('inn', $facts['inn'])->first() ?? rescue(fn () => $lookup->find($facts['inn'], byCustomer: true), null, false);
        } elseif (isset($facts['inn']) && ($other = Client::where('inn', $facts['inn'])->first())) {
            $company = $other;
        }
        $company ??= new Client(['name' => mb_substr($facts['company'] ?? $user->company ?? $user->displayName() ?? 'Telegram '.$user->telegram_id, 0, 150), 'status' => 'prospect', 'source' => 'local']);
        // Only a company we already know is theirs is corrected from the chat; elsewhere empty fields are filled.
        $theirs = ! $company->exists || ($link?->byManager() && $link->client_id === $company->id);
        foreach ($facts as $key => $value) {
            $column = self::FACTS[$key][0];
            // The official name and INN of a known company are never replaced from a chat.
            if ($company->exists && filled($company->{$column}) && (! $theirs || in_array($column, ['name', 'inn'], true))) {
                continue;
            }
            $company->{$column} = $value;
        }
        $company->save();
        // A manager's link gives the company's price type: dealer / partner prices are confirmed only in the admin.
        $special = in_array($company->price_type, ['dealer', 'partner'], true);
        // A link an admin made keeps their name (and its prices).
        $link?->byManager() && $link->client_id === $company->id || $lookup->link($company, $user, null, $special ? 'ai' : 'manager', $special ? null : CompanyLink::CONSULTANT);
        $draft->update(['context' => ['facts_saved' => true] + $context]);
        $this->say(self::t('facts_saved', ['name' => e($company->name), 'url' => e(SeoFiles::publicUrl(route('admin.clients.show', $company)))])
            .($special ? "\n".self::t('facts_special') : ''));
    }

    // --- Every minute --------------------------------------------------------------------------------------------

    /**
     * Cards not delivered yet, a reminder to the consultant, the note to the sales chat, and agreed reminders whose
     * day has come. Nothing is ever sent to a customer here.
     *
     * @return array{cards: int, reminded: int, escalated: int, due: int}
     */
    public function tick(): array
    {
        $out = ['cards' => 0, 'reminded' => 0, 'escalated' => 0, 'due' => 0];
        $this->chat = null;
        if (self::deskId() === null) {
            return $out;
        }
        foreach (AiShadowDraft::waiting()->with('conversation')->where('created_at', '>=', now()->subDays(3))->orderBy('id')->get()
            ->filter(fn ($d) => (! $d->card_sent_at || ($d->context['to'] ?? null) !== self::deskId()) && ($d->context['tries'] ?? 0) < self::MAX_TRIES)->take(10) as $draft) {
            $this->present($draft) && $out['cards']++;
        }
        $settings = SalesAssistantSetting::current();
        if (! $settings->isWorkingTime()) {
            return $out;
        }
        foreach (AiShadowDraft::waiting()->whereNull('escalated_at')->where('created_at', '>=', now()->subDays(7))->with('conversation')->orderBy('id')->get() as $draft) {
            $minutes = $settings->workingMinutesBetween(isset($draft->context['since']) ? Carbon::parse($draft->context['since']) : $draft->created_at, now());
            if ($minutes >= self::ESCALATE_MINUTES) {
                $draft->update(['escalated_at' => now(), 'reminded_at' => $draft->reminded_at ?? now()]);
                $this->notifier->send('⏳ <b>A customer waits: the consultant has not decided on the AI\'s reply</b>'
                    ."\n<b>Customer:</b> ".e($draft->conversation?->telegramUser?->displayName() ?? 'Telegram '.$draft->conversation?->external_id)
                    ."\n<a href=\"".e(SeoFiles::publicUrl(route('admin.chat-conversations.show', $draft->conversation))).'">Open the conversation</a>');
                $out['escalated']++;
            } elseif ($minutes >= self::REMIND_MINUTES && ! $draft->reminded_at && $draft->card_message_id) {
                $draft->update(['reminded_at' => now()]);
                $this->say(self::t('waits', ['id' => $draft->id]), for: $draft);
                $out['reminded']++;
            }
        }
        foreach (ClientReminder::where('status', 'planned')->where('due_at', '<=', now())->with('telegramUser')->orderBy('due_at')->get() as $reminder) {
            if ($out['due'] >= 5) { // the rest in the next minute; one that has to wait does not hold up the others
                break;
            }
            rescue(fn () => app(SalesAssistant::class)->remind($reminder), false) && $out['due']++;
        }

        return $out;
    }
}
