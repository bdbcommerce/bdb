<?php

namespace App\Console\Commands;

use App\Models\ChatConversation;
use App\Models\SalesAssistantSetting;
use App\Services\SalesAssistant\ConsultantDesk;
use App\Services\SalesAssistant\ExpertDesk;
use App\Services\SalesAssistant\LeadDesk;
use App\Services\SalesAssistant\MorningSummary;
use App\Services\SalesAssistant\OrderBook;
use App\Services\SalesAssistant\SalesAssistant;
use App\Services\Seo\SeoFiles;
use App\Services\TelegramNotifier;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * Every minute: prepares the answers a webhook missed, sends the consultant cards not delivered yet, reminds the
 * consultant (then the sales chat) about waiting ones, turns agreed reminders whose day has come into cards, and closes
 * silent conversations as unfinished requests. Only the latest session per chat; customers get nothing from here.
 */
class SalesAssistantTick extends Command
{
    protected $signature = 'sales:assistant-tick';

    protected $description = 'Sales assistant: cards for the consultant, reminders, unfinished requests';

    public function handle(SalesAssistant $assistant, ExpertDesk $desk): int
    {
        // Questions to experts: send the next ones, remind, pass to the main admin, deliver answers.
        $experts = rescue(fn () => $desk->tick(), null);
        $experts && $this->info("Experts: sent {$experts['sent']}, reminded {$experts['reminded']}, to the main admin {$experts['escalated']}, answers delivered {$experts['delivered']}.");
        // The consultant's cards and the agreed reminders.
        ($cards = rescue(fn () => app(ConsultantDesk::class)->tick())) && $this->info("Consultant: cards sent {$cards['cards']}, reminded {$cards['reminded']}, to the sales chat {$cards['escalated']}, reminders due {$cards['due']}.");
        // Requests nobody took ("I take it") in time: the main admin is reminded.
        ($leads = rescue(fn () => app(LeadDesk::class)->tick(), 0)) && $this->info("Requests not taken, reminded: {$leads}.");
        $settings = SalesAssistantSetting::current();
        // When the office opens: who wrote while it was closed, to the sales chat (once a working day).
        ($morning = rescue(fn () => app(MorningSummary::class)->run($settings), 0)) && $this->info("Morning summary: {$morning} chats.");
        if ($settings->bot_mode !== 'on' && $settings->business_mode !== 'on') {
            return self::SUCCESS;
        }
        $drafted = $closed = 0;
        // Long enough to see a silence through to its close (the latest session per chat only).
        ChatConversation::whereIn('channel', ['telegram', 'business'])->where('updated_at', '>=', now()->subHours(max(24, $settings->close_after_hours + 24)))
            ->orderBy('id')->get()
            // One customer = one chat: older Premium-account sessions (channel business) and the bot chat together.
            ->groupBy(fn (ChatConversation $c) => $c->external_id ?? 'id:'.$c->id)
            ->each(function ($sessions) use ($assistant, $settings, &$drafted, &$closed) {
                $latest = ChatConversation::newestOf($sessions);
                if (SalesAssistant::decision($latest, $settings) === 'now') {
                    $assistant->handle($latest) === 'drafted' && $drafted++;
                } elseif (SalesAssistant::nudgeDue($latest, $settings) !== null) {
                    $assistant->nudge($latest) === 'closed' && $closed++;
                }
            });
        // Reorder hints to the sales chat, once a day in working hours.
        $hints = 0;
        if ($settings->reorder_hints && $settings->isWorkingTime() && Cache::add('reorder-hints:'.now()->toDateString(), true, now()->addDay())) {
            foreach (rescue(fn () => app(OrderBook::class)->dueReorders(), []) as $r) {
                if (Cache::add('reorder-hint:'.$r['user']->id.':'.md5($r['product'].$r['last']), true, now()->addDays(120))) {
                    app(TelegramNotifier::class)->send('🔁 <b>Reorder due?</b> '.e($r['user']->displayName() ?? 'Telegram '.$r['user']->telegram_id)
                        ."\nUsually orders <b>".e(mb_strimwidth($r['product'], 0, 100, '…')).'</b> about every '.$r['every'].' days — last order '.$r['since'].' days ago.'
                        ."\n<a href=\"".e(SeoFiles::publicUrl(route('admin.telegram-users.show', $r['user']))).'">Open the contact</a>');
                    $hints++;
                }
            }
        }
        $this->info("Prepared {$drafted}, closed {$closed} as unfinished, reorder hints {$hints}.");

        return self::SUCCESS;
    }
}
