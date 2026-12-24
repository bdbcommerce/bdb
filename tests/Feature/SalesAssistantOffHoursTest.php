<?php

namespace Tests\Feature;

use App\Models\InvoiceParserSetting;
use App\Models\SalesAssistantSetting;
use App\Services\SalesAssistant\SalesAssistantAi;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\ApprovesInstantly;
use Tests\TestCase;

/** Outside working hours: the working-hours note once per closed period, repeat messages ignored. */
class SalesAssistantOffHoursTest extends TestCase
{
    use ApprovesInstantly, RefreshDatabase;

    private const SECRET = 'test-secret';

    public int $claudeCalls = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.telegram.bot_token' => '123:abc', 'services.telegram.webhook_secret' => self::SECRET, 'services.telegram.chat_id' => '-100555',
            'services.telegram.replies' => false, 'services.anthropic.key' => 'sk-ant-test']);
        InvoiceParserSetting::current()->update(['source_chat_id' => '-1003333333333']);
        SalesAssistantSetting::current()->update(['bot_mode' => 'on', 'business_mode' => 'on', 'off_hours_mode' => 'note']);
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 900]])]);

        $test = $this;
        $this->app->instance(SalesAssistantAi::class, new class($test) extends SalesAssistantAi
        {
            public function __construct(private SalesAssistantOffHoursTest $test) {}

            public function turn(string $apiKey, string $model, string $system, string $data, array $images, array $schema): array
            {
                $this->test->claudeCalls++;

                return ['text' => json_encode(['reply' => 'Assalomu alaykum!', 'language' => 'uz', 'ask_phone_button' => false, 'stage' => 'need',
                    'customer' => ['first_name' => '', 'last_name' => '', 'phone' => '', 'city' => '', 'company' => ''], 'business_type' => '', 'software' => '',
                    'items' => [], 'summary' => '', 'confirmed' => false, 'unknown_question' => '', 'cancelled' => false, 'follow_up_agreed' => false]),
                    'model' => $model, 'input_tokens' => 10, 'output_tokens' => 10];
            }
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function at(string $time): void
    {
        Carbon::setTestNow(Carbon::parse($time, 'Asia/Tashkent'));
    }

    private function botUpdate(int $id, string $text, ?string $languageCode = null): void
    {
        $this->postJson('/telegram/webhook', ['update_id' => $id, 'message' => ['text' => $text, 'message_id' => $id, 'date' => now()->getTimestamp(),
            'chat' => ['id' => 7001, 'type' => 'private'], 'from' => ['id' => 7001, 'first_name' => 'Ali'] + ($languageCode ? ['language_code' => $languageCode] : [])]],
            ['X-Telegram-Bot-Api-Secret-Token' => self::SECRET])->assertOk();
    }

    private function businessUpdate(int $id, string $text, int $from = 7002): void
    {
        $this->postJson('/telegram/webhook', ['update_id' => $id, 'business_message' => ['text' => $text, 'message_id' => $id, 'date' => now()->getTimestamp(), 'business_connection_id' => 'bc1',
            'chat' => ['id' => 7002, 'type' => 'private'], 'from' => ['id' => $from, 'first_name' => $from === 7002 ? 'Vali' : 'Owner']]],
            ['X-Telegram-Bot-Api-Secret-Token' => self::SECRET])->assertOk();
    }

    /** @return list<array> sendMessage calls to the customer */
    private function toCustomer(string $chatId = '7001'): array
    {
        return Http::recorded(fn (Request $r) => str_contains($r->url(), '/sendMessage'))->map(fn ($p) => $p[0]->data())
            ->filter(fn ($m) => (string) ($m['chat_id'] ?? '') === $chatId)->values()->all();
    }

    public function test_note_in_the_customers_language_names_the_next_working_day(): void
    {
        $this->at('2026-11-27 19:30'); // Friday evening: open again on Monday
        $this->botUpdate(1, 'Здравствуйте', 'ru');

        $text = $this->toCustomer()[0]['text'] ?? '';
        $this->assertStringContainsString('Пн–Пт 09:00–18:00', $text);
        $this->assertStringContainsString('в понедельник с 09:00', $text);

        $s = SalesAssistantSetting::current();
        $this->assertStringContainsString('tomorrow from 09:00', $s->offHoursNote('en', Carbon::parse('2026-11-24 20:00', 'Asia/Tashkent')));
        $this->assertStringContainsString('today from 09:00', $s->offHoursNote('en', Carbon::parse('2026-11-24 07:00', 'Asia/Tashkent')));
        $s->update(['work_days' => [1, 2, 3, 4, 5, 6]]);
        $this->assertSame('Du–Sh 09:00–18:00', $s->fresh()->hoursText('uz'));
        $s->update(['work_days' => [1, 3]]);
        $this->assertSame('Mon, Wed 09:00–18:00', $s->fresh()->hoursText('en'));
    }
}
