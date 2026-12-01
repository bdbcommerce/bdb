<?php

namespace App\Services\SalesAssistant;

use App\Models\ChatConversation;
use App\Models\TelegramBusinessConnection;
use App\Models\TelegramUser;
use App\Services\ChatAssistant;
use App\Services\SalesReport\SalesReporter;

/**
 * The AI's conclusions about one employee, written from that employee's own conversations with clients: the chats
 * of the Premium account they own and the groups they write in. Kept in `telegram_users.ai_conclusions`, apart
 * from `responsibilities` (the role and duties an admin writes), which the AI reads but never changes.
 */
class EmployeeReview
{
    /** Conversations updated in the last DAYS are read. */
    public const DAYS = 30;

    /** At most this many conversations, each cut to its last LINES messages and every text to TEXT characters. */
    public const MAX_CONVERSATIONS = 20;

    public const LINES = 40;

    public const TEXT = 400;

    /** All dialogues together stay under this many characters of message text (one AI call): SHARE for each. */
    public const MAX_CHARS = 60000;

    public const SHARE = 3000;

    /** Sessions looked through to find the employee's own (newest first). */
    private const SCAN = 400;

    public function __construct(private ChatAssistant $assistant, private SalesReporter $reporter) {}

    /**
     * The employee's recent dialogues. Sender names and chat titles are left out; phones, e-mails, @usernames and
     * long numbers (cards, INNs, passports) written in the messages are hidden — a name someone types stays.
     *
     * @return array{dialogues: list<array{chat: string, lines: list<array{at: string, from: string, text: string}>}>, messages: int}
     */
    public function collect(TelegramUser $employee): array
    {
        $id = (string) $employee->telegram_id;
        $accounts = TelegramBusinessConnection::where('user_id', $id)->pluck('connection_id')->filter()->map(fn ($c) => (string) $c)->all();
        $dialogues = [];
        $own = 0;

        $sessions = ChatConversation::whereIn('channel', ['telegram', 'business', 'group'])
            ->where('updated_at', '>=', now()->subDays(self::DAYS))->orderByDesc('updated_at')->limit(self::SCAN)->get();
        foreach ($sessions as $conversation) {
            if (count($dialogues) >= self::MAX_CONVERSATIONS) {
                break;
            }
            $group = $conversation->channel === 'group';
            $mine = function (array $m) use ($conversation, $group, $id, $accounts): bool {
                if ($group) {
                    return ($m['role'] ?? null) === 'member' && (string) ($m['sender_id'] ?? '') === $id;
                }

                return ($m['role'] ?? null) === 'owner' && $accounts !== []
                    && in_array((string) ($m['connection'] ?? $conversation->business_connection_id), $accounts, true);
            };
            // Only the last LINES messages are read. Every conversation has the same share of the text (SHARE), taken
            // from its newest messages back, so one long chat — or someone flooding a group — cannot push the others out.
            $messages = array_slice(array_values(array_filter((array) $conversation->messages, fn ($m) => is_array($m) && empty($m['deleted']) && empty($m['late_edit']))), -self::LINES);
            if (count(array_filter($messages, $mine)) === 0) {
                continue;
            }
            $lines = [];
            $used = 0;
            $count = 0;
            foreach (array_reverse($messages) as $m) {
                $text = isset($m['content']) && is_scalar($m['content']) ? (string) $m['content'] : '['.str_replace('_', ' ', (string) ($m['type'] ?? 'file')).']';
                if (filled($m['caption'] ?? null) && is_scalar($m['caption'])) {
                    $text .= ' '.$m['caption'];
                }
                $text = mb_strimwidth(self::withoutPersonalData($this->reporter->maskPhones($text)), 0, self::TEXT, '…');
                if ($used + mb_strlen($text) > self::SHARE && $lines !== []) {
                    break;
                }
                $used += mb_strlen($text);
                $count += $mine($m) ? 1 : 0;
                array_unshift($lines, [
                    'at' => is_string($m['at'] ?? null) && strtotime($m['at']) !== false ? date('d.m H:i', strtotime($m['at'])) : '',
                    'from' => $mine($m) ? 'Employee' : match ($m['role'] ?? '') {
                        'user' => 'Customer',
                        'member' => 'Group member',
                        'assistant', 'bot' => 'AI assistant',
                        'owner', 'admin' => 'Colleague',
                        default => 'Other',
                    },
                    'text' => $text,
                ]);
            }
            if ($count === 0) {
                continue; // the employee's lines are older than this conversation's share
            }
            $own += $count;
            $dialogues[] = ['chat' => $group ? 'group' : 'private chat with a customer', 'lines' => $lines];
        }

        return ['dialogues' => $dialogues, 'messages' => $own];
    }

    /** What people type besides phones: e-mails, @usernames and long numbers. Not sent to the AI provider. */
    public static function withoutPersonalData(string $text): string
    {
        $text = preg_replace('/[\p{L}\p{N}._%+\-]+@[\p{L}\p{N}.\-]+\.\p{L}{2,}/u', '[email]', $text) ?? $text;
        $text = preg_replace('/(?<![\p{L}\p{N}_])@[A-Za-z0-9_]{4,}/u', '[username]', $text) ?? $text;

        // Seven or more digits, with spaces, dashes or dots between them or not.
        return preg_replace('/(?<!\d)\+?\d(?:[ \-.]?\d){6,}(?!\d)/u', '[number]', $text) ?? $text;
    }

    /**
     * Writes the conclusions and saves them. Returns ok | none (no conversations to read) | failed (the AI did not answer).
     */
    public function write(TelegramUser $employee): string
    {
        $found = $this->collect($employee);
        if ($found['dialogues'] === []) {
            return 'none';
        }
        $text = $this->assistant->employeeConclusions([
            'role' => $employee->employee_role,
            'responsibilities' => filled($employee->responsibilities) ? mb_substr((string) $employee->responsibilities, 0, 4000) : null,
            'dialogues' => $found['dialogues'],
        ]);
        if ($text === null) {
            return 'failed';
        }
        $employee->forceFill([
            'ai_conclusions' => $text,
            'ai_conclusions_at' => now(),
            'ai_conclusions_basis' => count($found['dialogues']).' conversations, '.$found['messages'].' messages of the employee, last '.self::DAYS.' days (the newest; up to '.self::LINES.' messages of each)',
        ])->save();

        return 'ok';
    }
}
