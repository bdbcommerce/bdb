<?php

namespace Tests\Feature;

use App\Models\ChatConversation;
use App\Models\InvoiceMessage;
use App\Models\InvoiceParserSetting;
use App\Models\TelegramChat;
use App\Models\TelegramUser;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/** QA: the "Invoice reading" section of the invoice source group's page. */
class TelegramGroupInvoiceSettingsQaTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private TelegramChat $group;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['is_admin' => true]);
        $this->group = TelegramChat::create(['chat_id' => '-1001', 'type' => 'supergroup', 'title' => 'Invoices in']);
        InvoiceParserSetting::current()->update(['source_chat_id' => '-1001']);
    }

    private function page(): string
    {
        return $this->actingAs($this->admin)->get(route('admin.telegram-groups.show', $this->group))->assertOk()->getContent();
    }

    private function save(array $data)
    {
        return $this->actingAs($this->admin)->from(route('admin.telegram-groups.show', $this->group))
            ->put(route('admin.telegram-groups.invoices', $this->group), $data);
    }

    public function test_renders_with_nobody_known_and_the_parser_off(): void
    {
        $this->assertFalse((bool) InvoiceParserSetting::current()->enabled);
        $html = $this->page();
        $this->assertStringContainsString('Nobody is known here yet', $html);
        $this->assertStringContainsString('The invoice parser is switched off', $html);
        $this->assertStringNotContainsString('name="from_ids[]"', $html);
        $this->assertMatchesRegularExpression('/name="senders" value="all"\s+checked/', $html);
        $this->assertStringContainsString('x-data="{ chosen: false }"', $html);
        // Labels: the two radios sit in a fieldset with a legend, the text field and the select have a label for=.
        $this->assertStringContainsString('<legend', $html);
        $this->assertStringContainsString('<label for="other-ids"', $html);
        $this->assertStringContainsString('<label for="invoice-target"', $html);
    }

    public function test_renders_with_many_people_and_odd_names(): void
    {
        foreach (range(1, 150) as $i) {
            InvoiceMessage::create(['chat_id' => '-1001', 'message_id' => $i, 'file_id' => 'f'.$i, 'sender' => 'Ўткир Ғуломов '.str_repeat('ж', 200), 'sender_id' => (string) (5000 + $i), 'status' => 'done']);
        }
        // An anonymous admin posts as the group itself.
        InvoiceMessage::create(['chat_id' => '-1001', 'message_id' => 900, 'file_id' => 'g', 'sender' => 'Invoices in', 'sender_id' => '-1001', 'status' => 'done']);
        ChatConversation::create(['uuid' => (string) Str::uuid(), 'session_id' => 's1', 'channel' => 'group', 'external_id' => '-1001', 'locale' => 'ru', 'messages' => [
            ['role' => 'member', 'sender_id' => 777, 'sender' => 'Member <i>only</i>', 'content' => 'hi', 'at' => now()->toIso8601String()],
        ]]);
        TelegramUser::create(['telegram_id' => '777', 'name' => "O'tkir Sa'dullayev", 'locale' => 'uz']);

        $html = $this->page();
        $this->assertSame(152, substr_count($html, 'name="from_ids[]"'));
        $this->assertStringContainsString('max-h-80 overflow-y-auto', $html);
        $this->assertStringContainsString('O&#039;tkir Sa&#039;dullayev', $html);
        $this->assertStringContainsString('value="-1001"', $html);
        $this->assertStringNotContainsString(str_repeat('ж', 101), $html); // names are cut
        $this->assertStringNotContainsString('<i>only</i>', $html);
    }

    public function test_hidden_ticks_and_other_ids_are_ignored_for_everyone(): void
    {
        InvoiceParserSetting::current()->update(['source_from_ids' => '111']);
        $this->save(['senders' => 'all', 'from_ids' => ['111', '222'], 'other_ids' => '333'])->assertSessionHasNoErrors();
        $this->assertNull(InvoiceParserSetting::current()->source_from_ids);
    }

    public function test_old_input_is_kept_after_an_error(): void
    {
        InvoiceMessage::create(['chat_id' => '-1001', 'message_id' => 1, 'file_id' => 'f1', 'sender' => 'A', 'sender_id' => '111', 'status' => 'done']);
        InvoiceMessage::create(['chat_id' => '-1001', 'message_id' => 2, 'file_id' => 'f2', 'sender' => 'B', 'sender_id' => '222', 'status' => 'done']);
        TelegramChat::create(['chat_id' => '-1002', 'type' => 'group', 'title' => 'Accountants']);
        InvoiceParserSetting::current()->update(['source_from_ids' => '111', 'target_chat_id' => '-1002']);

        // Ticked 222 instead of 111, bad other IDs.
        $html = $this->followingRedirects()->save(['senders' => 'chosen', 'from_ids' => ['222'], 'other_ids' => '12x', 'target_chat_id' => '-1002'])->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, 'IDs are numbers separated by commas'));
        $this->assertMatchesRegularExpression('/name="from_ids\[\]" value="222"\s+checked/', $html);
        $this->assertDoesNotMatchRegularExpression('/name="from_ids\[\]" value="111"\s+checked/', $html);
        $this->assertStringContainsString('value="12x"', $html);
        $this->assertStringContainsString('x-data="{ chosen: true }"', $html);
    }

    public function test_a_crafted_request_does_not_break_the_page(): void
    {
        $this->save(['senders' => 'chosen', 'from_ids' => [['1']]]);
        $this->get(route('admin.telegram-groups.show', $this->group))->assertOk();
    }

    public function test_crafted_arrays_in_the_text_fields_do_not_break_the_page(): void
    {
        $this->followingRedirects()->save(['senders' => ['x'], 'other_ids' => ['1'], 'target_chat_id' => ['2']])->assertOk();
    }

    public function test_settings_page_shows_what_was_saved_here(): void
    {
        TelegramChat::create(['chat_id' => '-1002', 'type' => 'group', 'title' => 'Accountants']);
        $this->save(['senders' => 'chosen', 'other_ids' => '42; 43', 'target_chat_id' => '-1002'])->assertSessionHasNoErrors();
        $html = $this->actingAs($this->admin)->get(route('admin.invoice-parser.edit'))->assertOk()->getContent();
        $this->assertStringContainsString('42, 43', $html);
        $this->assertStringContainsString('-1002', $html);

    }

    public function test_guests_and_non_admins_are_refused(): void
    {
        $url = route('admin.telegram-groups.invoices', $this->group);
        $this->put($url, ['senders' => 'chosen', 'other_ids' => '42'])->assertRedirect(route('admin.login'));
        $r = $this->actingAs(User::factory()->create())->put($url, ['senders' => 'chosen', 'other_ids' => '42']);
        $this->assertContains($r->status(), [302, 403]);
        $this->assertNull(InvoiceParserSetting::current()->source_from_ids);
        $this->post($url, ['senders' => 'all'])->assertStatus(405);
    }
}
