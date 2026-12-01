<?php

namespace Tests\Feature;

use App\Models\ChatConversation;
use App\Models\TelegramBusinessConnection;
use App\Models\TelegramUser;
use App\Models\User;
use App\Services\SalesAssistant\EmployeeReview;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Employees: the responsibilities an admin writes, and — apart from them — the AI's conclusions from the
 * employee's own conversations with clients (their Premium account's chats and the groups they write in).
 */
class EmployeeReviewTest extends TestCase
{
    use RefreshDatabase;

    private TelegramUser $employee;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.gemini.key' => 'test-key', 'services.telegram.bot_token' => null]);
        $this->employee = TelegramUser::create(['telegram_id' => '9000', 'name' => 'Aziz', 'locale' => 'ru', 'contact_type' => 'employee', 'is_employee' => true, 'employee_role' => 'Sales']);
    }

    private function admin(): User
    {
        return User::factory()->create(['is_admin' => true]);
    }

    private function fakeAi(?string $conclusions = "Сильные стороны\nОтвечает быстро."): void
    {
        Http::fake(['generativelanguage.googleapis.com/*' => $conclusions === null ? Http::response('down', 500)
            : Http::response(['candidates' => [['content' => ['parts' => [['text' => json_encode(['conclusions' => $conclusions])]]]]]])]);
    }

    private function conversations(): void
    {
        TelegramBusinessConnection::create(['connection_id' => 'bc1', 'user_id' => '9000', 'user_chat_id' => '9000', 'name' => 'Aziz', 'is_enabled' => true, 'can_reply' => true]);
        $at = now()->subDay()->toIso8601String();
        // The employee's Premium account talking with a customer.
        ChatConversation::create(['uuid' => (string) Str::uuid(), 'channel' => 'telegram', 'external_id' => '7001', 'locale' => 'ru', 'messages' => [
            ['role' => 'user', 'content' => 'Нужен принтер, мой номер +998 90 123 45 67', 'via' => 'assistant', 'connection' => 'bc1', 'at' => $at],
            ['role' => 'owner', 'content' => 'Здравствуйте, какой бюджет?', 'via' => 'assistant', 'connection' => 'bc1', 'at' => $at],
            ['role' => 'user', 'type' => 'voice', 'file_id' => 'V1', 'via' => 'assistant', 'connection' => 'bc1', 'at' => $at],
            ['role' => 'owner', 'content' => 'deleted line', 'deleted' => true, 'via' => 'assistant', 'connection' => 'bc1', 'at' => $at],
        ]]);
        // A group where the employee writes.
        ChatConversation::create(['uuid' => (string) Str::uuid(), 'channel' => 'group', 'external_id' => '-1001', 'locale' => 'ru', 'messages' => [
            ['role' => 'member', 'sender_id' => '5555', 'sender' => 'Dealer', 'content' => 'Когда отгрузка?', 'at' => $at],
            ['role' => 'member', 'sender_id' => '9000', 'sender' => 'Aziz', 'content' => 'Завтра утром', 'at' => $at],
        ]]);
        // Another account's chat and a group without the employee: not read.
        ChatConversation::create(['uuid' => (string) Str::uuid(), 'channel' => 'telegram', 'external_id' => '7002', 'locale' => 'ru', 'messages' => [
            ['role' => 'owner', 'content' => 'SOMEONE ELSE ANSWERS', 'via' => 'assistant', 'connection' => 'bc2', 'at' => $at],
        ]]);
        ChatConversation::create(['uuid' => (string) Str::uuid(), 'channel' => 'group', 'external_id' => '-1002', 'locale' => 'ru', 'messages' => [
            ['role' => 'member', 'sender_id' => '5555', 'content' => 'OTHER GROUP TALK', 'at' => $at],
        ]]);
    }

    public function test_the_ai_reads_only_this_employees_conversations_with_phones_hidden(): void
    {
        $this->conversations();
        $found = app(EmployeeReview::class)->collect($this->employee);

        $this->assertCount(2, $found['dialogues']);
        $this->assertSame(2, $found['messages']);
        $json = json_encode($found, JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('Здравствуйте, какой бюджет?', $json);
        $this->assertStringContainsString('Завтра утром', $json);
        $this->assertStringContainsString('[voice]', $json);
        foreach (['123 45 67', 'SOMEONE ELSE', 'OTHER GROUP', 'deleted line', 'Dealer', 'Aziz'] as $absent) {
            $this->assertStringNotContainsString($absent, $json);
        }
        $froms = collect($found['dialogues'])->flatMap(fn ($d) => array_column($d['lines'], 'from'))->unique()->sort()->values()->all();
        $this->assertSame(['Customer', 'Employee', 'Group member'], $froms);
    }

    public function test_an_admin_writes_responsibilities_and_asks_for_conclusions(): void
    {
        $this->conversations();
        $this->fakeAi();
        $admin = $this->admin();

        $this->actingAs($admin)->put(route('admin.telegram-users.responsibilities', $this->employee), ['responsibilities' => "Отвечает дилерам за 15 минут.\r\nЦены только из прайса."])
            ->assertSessionHas('success', 'Responsibilities saved.');
        $this->assertSame("Отвечает дилерам за 15 минут.\nЦены только из прайса.", $this->employee->refresh()->responsibilities);

        $this->actingAs($admin)->post(route('admin.telegram-users.conclusions', $this->employee))->assertSessionHas('success', 'Conclusions updated.');
        $this->employee->refresh();
        $this->assertSame("Сильные стороны\nОтвечает быстро.", $this->employee->ai_conclusions);
        $this->assertSame('2 conversations, 2 messages of the employee, last 30 days (the newest; up to 40 messages of each)', $this->employee->ai_conclusions_basis);
        // The AI got the role, the responsibilities and the dialogues as data; the admin's text is untouched.
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'generateContent') && str_contains($body = json_encode($r->data(), JSON_UNESCAPED_UNICODE), 'Цены только из прайса')
            && str_contains($body, 'Завтра утром') && ! str_contains($body, '123 45 67'));
        $this->assertStringContainsString('Цены только из прайса', $this->employee->responsibilities);

        $this->actingAs($admin)->get(route('admin.telegram-users.show', $this->employee))->assertOk()
            ->assertSee('Role and responsibilities')->assertSee('AI conclusions from conversations with clients')->assertSee('Отвечает быстро.')->assertSee('Update conclusions');
    }

    public function test_nothing_to_read_and_a_failed_ai_keep_the_old_conclusions(): void
    {
        $this->fakeAi();
        $admin = $this->admin();
        $this->employee->forceFill(['ai_conclusions' => 'Old text'])->save();

        $this->actingAs($admin)->post(route('admin.telegram-users.conclusions', $this->employee))->assertSessionHasErrors('conclusions');
        Http::assertNothingSent();

        $this->conversations();
        Http::swap(new Factory);
        $this->fakeAi(null);
        $this->actingAs($admin)->post(route('admin.telegram-users.conclusions', $this->employee))->assertSessionHasErrors('conclusions');
        $this->assertSame('Old text', $this->employee->refresh()->ai_conclusions);
    }

    public function test_only_admins_and_only_employees(): void
    {
        $client = TelegramUser::create(['telegram_id' => '7001', 'name' => 'Ali', 'locale' => 'ru', 'contact_type' => 'client']);
        $admin = $this->admin();

        $this->put(route('admin.telegram-users.responsibilities', $this->employee), ['responsibilities' => 'x'])->assertRedirect(route('admin.login'));
        $this->actingAs(User::factory()->create(['is_admin' => false]))->post(route('admin.telegram-users.conclusions', $this->employee));
        $this->assertNull($this->employee->refresh()->responsibilities);

        $this->actingAs($admin)->put(route('admin.telegram-users.responsibilities', $client), ['responsibilities' => 'x'])->assertNotFound();
        $this->actingAs($admin)->post(route('admin.telegram-users.conclusions', $client))->assertNotFound();
        $this->actingAs($admin)->get(route('admin.telegram-users.show', $client))->assertOk()->assertDontSee('Role and responsibilities');
        $this->actingAs($admin)->put(route('admin.telegram-users.responsibilities', $this->employee), ['responsibilities' => str_repeat('a', 4001)])->assertSessionHasErrors('responsibilities');
        // The page escapes what is stored.
        $this->employee->forceFill(['ai_conclusions' => '<script>alert(1)</script>', 'ai_conclusions_at' => now()])->save();
        $this->actingAs($admin)->get(route('admin.telegram-users.show', $this->employee))->assertOk()->assertDontSee('<script>alert(1)</script>', false);
    }
}
