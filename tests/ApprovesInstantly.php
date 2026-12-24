<?php

namespace Tests;

use App\Models\AiShadowDraft;
use App\Models\TelegramUser;
use App\Services\SalesAssistant\ConsultantDesk;
use App\Services\SalesAssistant\SalesAssistant;

/**
 * For tests about what the assistant says and records (orders, leads, voice…), not about the approval: the consultant
 * is set, has already said how to handle everyone, and approves each draft at once. ConsultantFlowTest covers the real desk.
 */
trait ApprovesInstantly
{
    protected function setUpApprovesInstantly(): void
    {
        config(['services.telegram.consultant_id' => '999000999']);
        TelegramUser::creating(function (TelegramUser $u) {
            $u->consultant_notes ??= [['at' => '2026-01-01', 'text' => 'ok']];
        });
        $this->app->bind(ConsultantDesk::class, fn ($app) => $app->build(InstantConsultantDesk::class));
    }

    /** From here on drafts wait for a decision, as in production. */
    protected function draftsWait(): void
    {
        $this->app->bind(ConsultantDesk::class, fn ($app) => $app->build(ConsultantDesk::class));
    }
}

class InstantConsultantDesk extends ConsultantDesk
{
    public function present(AiShadowDraft $draft): bool
    {
        $this->askExperts($draft);

        return $draft->draft !== '' && app(SalesAssistant::class)->sendDraft($draft, $draft->draft, 'Test consultant');
    }
}
