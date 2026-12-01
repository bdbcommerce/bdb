<?php

namespace App\Services\Uzqr;

use App\Models\SalesAssistantSetting;
use App\Models\TelegramBusinessConnection;
use App\Models\TelegramUser;
use App\Models\UzqrInvoice;
use App\Models\UzqrSetting;
use App\Services\AiErrorAlerts;
use App\Services\Telegram\TelegramApi;
use App\Services\TelegramNotifier;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * "10000 sumga uzqr" written by one of OUR people in a Telegram chat → a UzQR invoice for that amount, its QR
 * picture posted in the same chat, and a "paid" notice there and in the sales chat when the payment comes
 * (`uzqr:check`, every minute).
 *
 * Who may ask (owner, 2026-12-01: "our staff only"): a person known by their Telegram ID as an employee — a contact
 * an admin marked Employee, or a numeric ID in the sales assistant's "More employees" list (never an @username:
 * names change hands). In a Premium-account chat that person must also be the account's owner: anyone with Telegram
 * Premium can connect the bot to their own account, and that alone gives nothing. The same words from a customer
 * do nothing.
 */
class UzqrDesk
{
    /** Codes one person may ask for per hour. */
    public const PER_HOUR = 30;

    /** Explanations of a problem one chat gets per hour. */
    public const PROBLEMS_PER_HOUR = 6;

    /** A waiting invoice UzQR cannot be asked about is given up this long after it was made. */
    public const GIVE_UP_HOURS = 72;

    public function __construct(private UzqrClient $client, private TelegramApi $api, private TelegramNotifier $notifier, private UzqrQr $qr) {}

    /**
     * The amount when the whole message is the command: "10000 sumga uzqr", "uzqr 10 000", "1,5 mln so'm uzqr",
     * "25000.50 сум uzqr". Null for anything else — a sentence that merely mentions UzQR is not a command.
     */
    public static function parse(mixed $text): ?float
    {
        if (! is_string($text) || mb_strlen($text) > 60) {
            return null;
        }
        $number = '(\d{1,3}(?:[ \x{00A0}\'’]\d{3})+|\d{1,12})(?:[.,](\d{1,2}))?';
        $unit = '(?:\s*(ming|тыс\.?|минг|mln|млн|million))?(?:\s*(?:so[ʻ\'’‘`]?m|sum|сум|сўм|uzs)(?:ga|га)?)?';
        if (! preg_match('/^\s*(?:uzqr\s+'.$number.$unit.'|'.$number.$unit.'\s+uzqr)\s*[.!]?\s*$/iuD', $text, $m)) {
            return null;
        }
        [$whole, $cents, $scale] = ($m[1] ?? '') !== '' ? [$m[1], $m[2] ?? '', $m[3] ?? ''] : [$m[4] ?? '', $m[5] ?? '', $m[6] ?? ''];
        $amount = (float) (preg_replace('/\D+/u', '', $whole).($cents !== '' ? '.'.$cents : ''));
        $scale = mb_strtolower($scale);
        $amount *= match (true) {
            $scale === '' => 1,
            str_starts_with($scale, 'ming'), str_starts_with($scale, 'тыс'), $scale === 'минг' => 1000,
            default => 1_000_000,
        };
        $amount = round($amount, 2);

        return $amount > 0 ? $amount : null;
    }

    /** A Premium-account chat: only the account's owner, who is one of our employees, asks; the QR goes to the customer's chat on the account's behalf. */
    public function premiumMessage(TelegramBusinessConnection $connection, array $message): bool
    {
        $amount = self::parse($message['text'] ?? null);
        $owner = $connection->user_id !== '' && (string) ($message['from']['id'] ?? '') === $connection->user_id && ! isset($message['sender_business_bot']);
        if ($amount === null || ! $owner || ! self::typedByHand($message) || ! is_scalar($message['chat']['id'] ?? null) || ! $this->isStaff($connection->user_id)) {
            return false;
        }

        return $this->request($amount, 'premium', (string) $message['chat']['id'], $message, $connection->is_enabled && $connection->can_reply ? $connection->connection_id : false);
    }

    /** A group: only an employee asks (never a bot, a channel or an anonymous admin). */
    public function groupMessage(array $message): bool
    {
        $amount = self::parse($message['text'] ?? null);
        $from = $message['from']['id'] ?? null;
        if ($amount === null || ! is_scalar($from) || ! empty($message['from']['is_bot']) || isset($message['sender_chat']) || ! self::typedByHand($message)
            || ! is_scalar($message['chat']['id'] ?? null) || ! $this->isStaff((string) $from)) {
            return false;
        }

        return $this->request($amount, 'group', (string) $message['chat']['id'], $message);
    }

    /** The bot's private chat with an employee. */
    public function botMessage(TelegramUser $user, array $message): bool
    {
        $amount = self::parse($message['text'] ?? null);
        if ($amount === null || ! self::typedByHand($message) || ! $this->isStaff((string) $user->telegram_id)) {
            return false;
        }

        return $this->request($amount, 'bot', (string) $user->telegram_id, $message);
    }

    /** The QR picture or the "paid" line this bot posted in a Premium chat, as Telegram sends it back (`sender_business_bot`). */
    public static function isOwnPost(array $message): bool
    {
        if (! isset($message['sender_business_bot']) || ! is_scalar($message['chat']['id'] ?? null)) {
            return false;
        }
        // The picture: the AI's own answers are never photos.
        if (is_array($message['photo'] ?? null) && is_string($message['caption'] ?? null) && str_starts_with($message['caption'], 'UzQR · ')) {
            return true;
        }
        // The "paid" line: word for word the one sent for an invoice of this chat paid a moment ago (an AI answer that
        // merely looks like it is not ours).
        $text = $message['text'] ?? null;

        return is_string($text) && str_ends_with($text, '(UzQR)') && UzqrInvoice::where('chat_id', (string) $message['chat']['id'])->where('status', 'paid')
            ->where('notified_at', '>', now()->subMinutes(10))->get()->contains(fn (UzqrInvoice $i) => self::paidText($i) === $text);
    }

    /** Not forwarded and not sent through an inline bot: the words are the sender's own. */
    private static function typedByHand(array $message): bool
    {
        return ! isset($message['forward_origin']) && ! isset($message['forward_from']) && ! isset($message['forward_from_chat'])
            && ! isset($message['forward_date']) && ! isset($message['via_bot']);
    }

    /** An employee by Telegram ID only: a contact marked Employee, or a numeric ID in "More employees" whose contact has no other type. */
    public function isStaff(string $telegramId): bool
    {
        if (! preg_match('/^\d{1,20}\z/', $telegramId)) {
            return false;
        }
        $user = TelegramUser::firstWhere('telegram_id', $telegramId);
        if ($user?->isEmployeeContact()) {
            return true;
        }

        return blank($user?->contact_type) && in_array($telegramId, SalesAssistantSetting::current()->employeeList(), true);
    }

    /**
     * @param  string|false|null  $connection  Premium connection ID; false = the account does not let the bot write
     * @return bool true = the message was a UzQR command (whatever came of it)
     */
    private function request(float $amount, string $source, string $chatId, array $message, string|false|null $connection = null): bool
    {
        $from = is_array($message['from'] ?? null) ? $message['from'] : [];
        $requester = is_scalar($from['id'] ?? null) ? (string) $from['id'] : null;
        $messageId = is_int($message['message_id'] ?? null) ? $message['message_id'] : null;
        $context = ['source' => $source, 'chat_id' => $chatId, 'connection_id' => is_string($connection) ? $connection : null, 'request_message_id' => $messageId];

        // One message, one invoice: Telegram delivers an update again when the webhook was slow.
        if ($messageId !== null && (! Cache::add('uzqr-request:'.sha1($chatId.'|'.$context['connection_id'].'|'.$messageId), true, now()->addDay())
            || UzqrInvoice::where('chat_id', $chatId)->where('request_message_id', $messageId)->where('connection_id', $context['connection_id'])->where('created_at', '>', now()->subDays(2))->exists())) {
            return true;
        }

        $day = 'uzqr-day:'.now('Asia/Tashkent')->toDateString();
        Cache::add($day, 0, now()->addDay());
        $problem = match (true) {
            ! $this->client->configured() => 'UzQR is not set up yet ('.implode(', ', $this->client->missing()).' — Settings → UzQR).',
            $connection === false => 'The bot may not write in this Premium account (Telegram Business → Chatbots → allow replies).',
            $amount < $this->min() || $amount > $this->max() => 'The amount must be from '.UzqrInvoice::formatAmount($this->min()).' to '.UzqrInvoice::formatAmount($this->max()).' so\'m.',
            ! RateLimiter::attempt('uzqr:'.($requester ?? $chatId), self::PER_HOUR, fn () => true, 3600) => 'Too many UzQR codes in an hour — try later.',
            Cache::increment($day) > $this->dailyLimit() => 'Today\'s limit of UzQR codes ('.$this->dailyLimit().') is reached.',
            default => null,
        };
        if ($problem !== null) {
            $this->problem($context, $problem, fault: ! str_starts_with($problem, 'The amount must be') && ! str_starts_with($problem, 'Too many UzQR codes'));

            return true;
        }

        $invoice = UzqrInvoice::create($context + [
            'external_id' => strtoupper(Str::random(20)),
            'amount' => $amount, 'status' => 'pending',
            'requested_by' => $requester,
            'requested_by_name' => mb_substr(trim(implode(' ', array_filter([$from['first_name'] ?? null, $from['last_name'] ?? null], 'is_string'))), 0, 100) ?: null,
        ]);
        $answer = $this->client->createInvoice($invoice->external_id, $amount);
        $invoiceId = $answer['data']['invoice_id'] ?? null;
        $qrText = $answer['data']['qr_text'] ?? null;
        if (! $answer['ok'] || ! is_string($invoiceId) || ! preg_match('/^[A-Za-z0-9_-]{1,25}\z/', $invoiceId) || ! is_string($qrText) || $qrText === '' || strlen($qrText) > 2000) {
            $invoice->update(['status' => 'failed', 'error' => $answer['message'] ?? 'UzQR returned no QR code.']);
            $this->problem($context, 'UzQR did not create the code: '.$invoice->error);

            return true;
        }
        $invoice->update(['invoice_id' => $invoiceId, 'qr_text' => $qrText]);

        $settings = UzqrSetting::current();
        $png = $this->qr->render($qrText, $settings);
        // The first line is fixed (isOwnPost reads it); under it the admin's comment, else the standard two lines.
        $caption = "UzQR · {$invoice->amountText()} so'm\n".(filled($settings->comment) ? $settings->comment : "To'lov uchun QR kodni skanerlang.\nОтсканируйте QR-код для оплаты.");
        $sent = $png === null ? null : $this->api->sendPhoto($chatId, $png, 'uzqr.png', $this->extra($invoice) + ['caption' => $caption]);
        if ($sent === null) {
            // Nobody should pay a code nobody saw: the invoice is withdrawn. When UzQR does not confirm that, it stays
            // waiting and is still checked — a picture can arrive although Telegram's answer was lost.
            $withdrawn = $this->client->cancel($invoiceId)['ok'];
            $invoice->update(['status' => $withdrawn ? 'failed' : 'pending', 'error' => 'The QR picture could not be sent to the chat.']);
            $this->problem($context, 'The QR picture could not be sent to the chat'.($withdrawn ? '; the invoice was withdrawn.' : ', and UzQR did not confirm withdrawing the invoice — see UzQR payments.'));

            return true;
        }
        $invoice->update(['qr_message_id' => is_numeric($sent['message_id'] ?? null) ? (int) $sent['message_id'] : null]);

        return true;
    }

    /** Asks UzQR about a waiting invoice; on payment the chat and the sales chat are told once. */
    public function check(UzqrInvoice $invoice): string
    {
        if ($invoice->status !== 'pending' || blank($invoice->invoice_id)) {
            return $invoice->status;
        }
        $answer = $this->client->status($invoice->invoice_id);
        $data = $answer['data'];
        // The answer must be about this invoice.
        $ours = $answer['ok'] && (! isset($data['invoice_id']) || $data['invoice_id'] === $invoice->invoice_id);
        $status = $ours && is_numeric($data['status'] ?? null) ? (int) $data['status'] : null;
        $payId = $data['pay_id'] ?? null;
        $cardNo = $data['card_no'] ?? null;
        $cardType = $data['card_type'] ?? null;

        $change = match (true) {
            $status === 2 && is_string($payId) && preg_match('/^[A-Za-z0-9]{1,20}\z/', $payId) === 1 => [
                'status' => 'paid', 'pay_id' => $payId, 'paid_at' => now(),
                'card_type' => is_scalar($cardType) && in_array((string) $cardType, ['1', '2', '3'], true) ? (string) $cardType : null,
                // Only the masked form UzQR promises; the payer's phone is not kept.
                'card_no' => is_string($cardNo) && preg_match('/^\d{4}\*{8}\d{4}\z/', $cardNo) ? $cardNo : null,
            ],
            $status === 3 => ['status' => 'rejected'],
            $answer['code'] === UzqrClient::NOT_FOUND => ['status' => 'rejected', 'error' => 'UzQR does not know this invoice any more.'],
            // Still not paid when its 24 hours are over — said by UzQR. While UzQR cannot be asked the invoice keeps
            // waiting (a payment made meanwhile must still be noticed), up to GIVE_UP_HOURS.
            $status === 1 && $invoice->created_at->lt(now()->subHours(UzqrInvoice::LIFE_HOURS)) => ['status' => 'expired'],
            $invoice->created_at->lt(now()->subHours(self::GIVE_UP_HOURS)) => ['status' => 'expired', 'error' => 'UzQR could not be asked about this invoice — check it in the UzQR cabinet.'],
            default => [],
        };
        // Claimed in the database: two checks at once (the task and "Check now") change and announce it once.
        $claimed = UzqrInvoice::whereKey($invoice->id)->where('status', 'pending')->update($change + ['checked_at' => now()]);
        $invoice->refresh();
        if ($claimed === 1 && ($change['status'] ?? null) === 'paid') {
            $this->paid($invoice);
        }
        // A code that ended with an error (UzQR lost it, or could not be asked for days) is told to the admins once.
        if ($claimed === 1 && isset($change['error'])) {
            $this->toAdmins('code of '.e($invoice->amountText()).' so\'m, chat <code>'.e($invoice->chat_id).'</code>', $change['error'], 'uzqr-alert:codes'); // all codes together: a UzQR outage ends many at once
        }

        return $invoice->status;
    }

    /** Withdraws a waiting invoice. Already paid → it is handled as paid. Null = done, else the reason it was not. */
    public function cancel(UzqrInvoice $invoice): ?string
    {
        if ($invoice->status !== 'pending' || blank($invoice->invoice_id)) {
            return 'This invoice is not waiting for payment.';
        }
        $answer = $this->client->cancel($invoice->invoice_id);
        if ($answer['ok']) {
            if (UzqrInvoice::whereKey($invoice->id)->where('status', 'pending')->update(['status' => 'cancelled']) !== 1) {
                return 'Its status changed meanwhile: '.mb_strtolower($invoice->refresh()->statusLabel()).'.';
            }
            // The picture can no longer be paid: taken away where Telegram lets the bot (not in Premium chats).
            if ($invoice->qr_message_id && ! $invoice->connection_id) {
                $this->api->call('deleteMessage', ['chat_id' => $invoice->chat_id, 'message_id' => $invoice->qr_message_id]);
            }

            return null;
        }
        if ($answer['code'] === UzqrClient::ALREADY_PAID) {
            return $this->check($invoice) === 'paid' ? 'It was already paid — marked as paid.' : 'UzQR says it is already paid; the status will follow.';
        }

        // Any other error changes nothing.
        return 'UzQR did not cancel it: '.($answer['message'] ?? 'no answer').'.';
    }

    /** The fiscal receipt link for a paid invoice. Null = accepted, else the reason. */
    public function receipt(UzqrInvoice $invoice, string $url): ?string
    {
        if ($invoice->status !== 'paid' || blank($invoice->pay_id)) {
            return 'Only a paid invoice has a receipt.';
        }
        $answer = $this->client->sendReceipt($invoice->pay_id, $url);
        if (! $answer['ok']) {
            return 'UzQR did not accept the link: '.($answer['message'] ?? 'no answer').'.';
        }
        $invoice->update(['receipt_url' => $url, 'receipt_sent_at' => now()]);

        return null;
    }

    public static function paidText(UzqrInvoice $invoice): string
    {
        return "✅ To'landi / Оплачено: {$invoice->amountText()} so'm (UzQR)";
    }

    private function paid(UzqrInvoice $invoice): void
    {
        if (UzqrInvoice::whereKey($invoice->id)->whereNull('notified_at')->update(['notified_at' => now()]) !== 1) {
            return;
        }
        $text = self::paidText($invoice);
        rescue(fn () => $this->api->call('sendMessage', ['chat_id' => $invoice->chat_id, 'text' => $text] + $this->extra($invoice, $invoice->qr_message_id)), report: false);
        $where = ['premium' => 'a Premium-account chat', 'group' => 'a group', 'bot' => 'the bot chat'][$invoice->source] ?? 'a chat';
        rescue(fn () => $this->notifier->send('✅ <b>UzQR: paid '.e($invoice->amountText()).' so\'m</b>'
            ."\nChat: <code>".e($invoice->chat_id).'</code> ('.$where.')'
            .($invoice->requested_by_name ? "\nAsked by: ".e($invoice->requested_by_name) : '')
            ."\nPayment ID: <code>".e($invoice->pay_id).'</code>'
            ."\n".e(route('admin.uzqr.index'))), report: false);
    }

    /**
     * Something went wrong. The details (setting names, UzQR's own words) go only to the employee's private chat with
     * the bot, and to the admins' chat (adminChat); a group — clients may be in it — gets one plain line, and a
     * customer's Premium chat nothing. What the chat sees and what the admins get are counted apart, and faults apart
     * from a person's own slips, so six wrong amounts never mute the alert about a real fault.
     */
    private function problem(array $context, string $text, bool $fault = true): void
    {
        Log::warning('UzQR: '.$text, ['chat' => $context['chat_id'], 'source' => $context['source']]);
        $isAdminChat = self::adminChat() === (string) $context['chat_id'];
        $alertKey = 'uzqr-alert:'.($fault ? 'fault' : 'slip').':'.$context['chat_id'];
        $show = RateLimiter::attempt('uzqr-problem:'.($fault ? 'fault:' : '').$context['chat_id'], self::PROBLEMS_PER_HOUR, fn () => true, 3600);
        $reply = $context['request_message_id'] ? ['reply_parameters' => ['message_id' => $context['request_message_id'], 'allow_sending_without_reply' => true]] : [];
        if ($context['source'] === 'bot') {
            if ($show) {
                rescue(fn () => $this->api->call('sendMessage', ['chat_id' => $context['chat_id'], 'text' => 'UzQR: '.$text] + $reply), report: false);
            }
            // The person's own slip (amount, too many codes) is theirs to fix; a fault goes to the admins too.
            if ($fault && ! $isAdminChat) {
                $this->toAdmins('asked in the bot chat <code>'.e($context['chat_id']).'</code>', $text, $alertKey);
            }

            return;
        }
        // A group that is the admins' chat gets the details below, not both messages.
        if ($context['source'] === 'group' && $show && ! $isAdminChat) {
            rescue(fn () => $this->api->call('sendMessage', ['chat_id' => $context['chat_id'], 'text' => 'UzQR: kod yaratilmadi / код не создан.'] + $reply), report: false);
        }
        $where = $context['source'] === 'premium' ? 'the Premium-account chat' : 'the group';
        $this->toAdmins('asked in '.$where.' <code>'.e($context['chat_id']).'</code>', $text, $alertKey);
    }

    /** The admins' chat: TELEGRAM_ALERT_CHAT_ID, else the sales chat. */
    public static function adminChat(): ?string
    {
        $chat = config('services.telegram.alert_chat_id') ?: config('services.telegram.chat_id');

        return filled($chat) ? (string) $chat : null;
    }

    /**
     * @param  string  $where  HTML, already escaped
     * @param  string  $limit  the allowance it is counted on: at most PROBLEMS_PER_HOUR an hour
     */
    private function toAdmins(string $where, string $text, string $limit = 'uzqr-alert:other'): void
    {
        if (($chat = self::adminChat()) === null || ! RateLimiter::attempt($limit, self::PROBLEMS_PER_HOUR, fn () => true, 3600)) {
            return;
        }
        $text = AiErrorAlerts::withoutSecrets($text, UzqrSetting::current()->credential('key'), config('services.uzqr.key'), UzqrSetting::current()->storedKey());
        rescue(fn () => $this->api->sendMessage($chat, '⚠️ <b>UzQR</b> ('.$where.'): '.e(mb_strimwidth($text, 0, 600, '…'))."\n".e(route('admin.uzqr.index')),
            ['parse_mode' => 'HTML', 'disable_web_page_preview' => true]), report: false);
    }

    private function extra(UzqrInvoice $invoice, ?int $replyTo = null): array
    {
        $replyTo ??= $invoice->request_message_id;

        return ($invoice->connection_id ? ['business_connection_id' => $invoice->connection_id] : [])
            + ($replyTo ? ['reply_parameters' => ['message_id' => $replyTo, 'allow_sending_without_reply' => true]] : []);
    }

    public function min(): float
    {
        return max(0.01, (float) (UzqrSetting::current()->min_amount ?? config('services.uzqr.min_amount', 1000)));
    }

    public function max(): float
    {
        return max($this->min(), (float) (UzqrSetting::current()->max_amount ?? config('services.uzqr.max_amount', 100_000_000)));
    }

    /** Codes a day, everyone together. */
    public function dailyLimit(): int
    {
        return max(1, (int) (UzqrSetting::current()->daily_limit ?? config('services.uzqr.daily_limit', 300)));
    }
}
