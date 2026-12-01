<?php

namespace App\Console\Commands;

use App\Models\UzqrInvoice;
use App\Services\Uzqr\UzqrDesk;
use Illuminate\Console\Command;
use Illuminate\Support\Sleep;

/**
 * Every minute: asks UzQR whether the waiting payment codes were paid. Codes made in the last HOT_MINUTES are asked
 * every 3 seconds for the whole minute (the instruction's polling interval); older ones every few minutes until the
 * invoice's 24 hours are over.
 */
class UzqrCheck extends Command
{
    public const HOT_MINUTES = 15;

    public const COLD_EVERY_MINUTES = 5;

    protected $signature = 'uzqr:check {--once : one round only}';

    protected $description = 'UzQR: check whether the waiting payment codes were paid';

    public function handle(UzqrDesk $desk): int
    {
        $until = now()->addSeconds(50);
        $paid = 0;
        do {
            $due = UzqrInvoice::pending()->where(fn ($q) => $q->where('created_at', '>', now()->subMinutes(self::HOT_MINUTES))
                ->orWhereNull('checked_at')->orWhere('checked_at', '<', now()->subMinutes(self::COLD_EVERY_MINUTES)))
                ->orderBy('checked_at')->limit(20)->get();
            foreach ($due as $invoice) {
                $paid += rescue(fn () => $desk->check($invoice), null) === 'paid' ? 1 : 0;
            }
            $hot = UzqrInvoice::pending()->where('created_at', '>', now()->subMinutes(self::HOT_MINUTES))->exists();
            if ($this->option('once') || ! $hot || now()->addSeconds(3)->gte($until)) {
                break;
            }
            Sleep::for(3)->seconds();
        } while (true);

        $this->info("UzQR: {$paid} paid, ".UzqrInvoice::pending()->count().' still waiting.');

        return self::SUCCESS;
    }
}
