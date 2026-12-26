<?php

namespace Tests;

use App\Models\ChatConversation;
use App\Models\SalesAssistantSetting;
use App\Services\AiErrorAlerts;
use App\Services\SalesAssistant\IntentReader;
use App\Services\SalesAssistant\SalesAssistantAi;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Storage;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Seeders (brand logos, article images) and uploads write to the public disk:
        // never let a test touch the real storage/app/public.
        Storage::fake('public');

        // The step that reads whether a message is a greeting or a goodbye is a Claude request of its own: off here, so
        // tests count only the turns they are about. MessageIntentTest covers the real one.
        $this->app->bind(IntentReader::class, fn ($app) => new class($app->make(SalesAssistantAi::class), $app->make(AiErrorAlerts::class)) extends IntentReader
        {
            public function read(ChatConversation $conversation, SalesAssistantSetting $settings): ?array
            {
                return null;
            }
        });
    }
}
