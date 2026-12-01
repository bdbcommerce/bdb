<?php

namespace Tests\Feature;

use App\Models\InvoiceMessage;
use App\Models\InvoiceParserSetting;
use App\Models\TelegramChat;
use App\Models\TelegramUser;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The invoice source group's page: whose photos / PDFs are read, and the group the read invoices go to. */
class TelegramGroupInvoiceSettingsTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['is_admin' => true]);
    }

    private function source(): TelegramChat
    {
        $group = TelegramChat::create(['chat_id' => '-1001', 'type' => 'supergroup', 'title' => 'Invoices in']);
        InvoiceParserSetting::current()->update(['source_chat_id' => '-1001']);

        return $group;
    }

    public function test_the_section_lists_the_people_and_the_groups(): void
    {
        $group = $this->source();
        TelegramChat::create(['chat_id' => '-1002', 'type' => 'group', 'title' => 'Accountants']);
        $other = TelegramChat::create(['chat_id' => '-1003', 'type' => 'group', 'title' => 'Plain group']);
        TelegramUser::create(['telegram_id' => '111', 'name' => 'Aziz Karimov', 'locale' => 'ru']);
        InvoiceMessage::create(['chat_id' => '-1001', 'message_id' => 1, 'file_id' => 'f1', 'sender' => 'aziz', 'sender_id' => '111', 'status' => 'done']);
        InvoiceMessage::create(['chat_id' => '-1001', 'message_id' => 2, 'file_id' => 'f2', 'sender' => '<b>Vali</b>', 'sender_id' => '222', 'status' => 'done']);
        InvoiceMessage::create(['chat_id' => '-9999', 'message_id' => 3, 'file_id' => 'f3', 'sender' => 'Elsewhere', 'sender_id' => '333', 'status' => 'done']);
        InvoiceParserSetting::current()->update(['source_from_ids' => '222, 444', 'target_chat_id' => '-1002']);
        $admin = $this->admin();

        $html = $this->actingAs($admin)->get(route('admin.telegram-groups.show', $group))->assertOk()
            ->assertSee('Invoice reading')->assertSee('Everyone in the group')->assertSee('Aziz Karimov')->assertSee('&lt;b&gt;Vali&lt;/b&gt;', false)
            ->assertDontSee('Elsewhere')->assertSee('Accountants')->getContent();
        $this->assertMatchesRegularExpression('/name="from_ids\[\]" value="222"\s+checked/', $html);
        $this->assertMatchesRegularExpression('/name="from_ids\[\]" value="444"\s+checked/', $html); // allowed now, never seen
        $this->assertDoesNotMatchRegularExpression('/name="from_ids\[\]" value="111"\s+checked/', $html);
        $this->assertMatchesRegularExpression('/<option value="-1002"\s+selected/', $html);
        $this->assertStringNotContainsString('<option value="-1001"', $html); // not itself

        // A group that is not the invoice source has no such section.
        $this->actingAs($admin)->get(route('admin.telegram-groups.show', $other))->assertOk()->assertDontSee('Invoice reading');
    }

    public function test_an_admin_chooses_the_senders_and_the_invoice_group(): void
    {
        $group = $this->source();
        TelegramChat::create(['chat_id' => '-1002', 'type' => 'group', 'title' => 'Accountants']);
        $admin = $this->admin();
        $put = fn (array $data) => $this->actingAs($admin)->put(route('admin.telegram-groups.invoices', $group), $data);

        $put(['senders' => 'chosen', 'from_ids' => ['111', '222'], 'other_ids' => '333, 111', 'target_chat_id' => '-1002'])
            ->assertSessionHas('success', 'Invoices are read only from 3 people and posted to the chosen group.');
        $settings = InvoiceParserSetting::current()->refresh();
        $this->assertSame(['111, 222, 333', '-1002'], [$settings->source_from_ids, $settings->target_chat_id]);
        $this->assertTrue($settings->allowsSender(['from' => ['id' => 222]]));
        $this->assertFalse($settings->allowsSender(['from' => ['id' => 999]]));

        // "Everyone" drops the list, whatever is still ticked.
        $put(['senders' => 'all', 'from_ids' => ['111'], 'target_chat_id' => ''])->assertSessionHas('success', 'Invoices are read from everyone in the group. No invoice chat is chosen.');
        $settings->refresh();
        $this->assertSame([null, null], [$settings->source_from_ids, $settings->target_chat_id]);
        $this->assertTrue($settings->allowsSender(['from' => ['id' => 999]]));
    }

    public function test_wrong_choices_are_refused(): void
    {
        $group = $this->source();
        $plain = TelegramChat::create(['chat_id' => '-1003', 'type' => 'group', 'title' => 'Plain group']);
        TelegramChat::create(['chat_id' => '-1004', 'type' => 'group', 'title' => 'Gone', 'bot_status' => 'left']);
        TelegramChat::create(['chat_id' => '-1005', 'type' => 'channel', 'title' => 'News']);
        TelegramChat::create(['chat_id' => '555', 'type' => 'private', 'title' => 'Someone']);
        config(['services.telegram.chat_id' => '-2001', 'services.telegram.alert_chat_id' => '-2002']);
        InvoiceParserSetting::current()->update(['json_chat_id' => '777', 'source_from_ids' => '111', 'target_chat_id' => '-1003']);
        $admin = $this->admin();
        $put = fn (array $data, ?TelegramChat $g = null) => $this->actingAs($admin)->put(route('admin.telegram-groups.invoices', $g ?? $group), $data);

        $put(['senders' => 'chosen'])->assertSessionHasErrors('from_ids');
        $put(['senders' => 'chosen', 'from_ids' => ['abc']])->assertSessionHasErrors('from_ids.0');
        $put(['senders' => 'chosen', 'from_ids' => [['1']]])->assertSessionHasErrors('from_ids.0');
        $put(['senders' => 'chosen', 'other_ids' => '12; drop'])->assertSessionHasErrors('other_ids');
        $put(['senders' => 'chosen', 'from_ids' => array_map(fn ($i) => (string) (10 ** 18 + $i), range(1, 100))])->assertSessionHasErrors('from_ids');
        $put(['senders' => 'nobody'])->assertSessionHasErrors('senders');
        $put([])->assertSessionHasErrors('senders');
        foreach (['-1001', '-2001', '-2002', '777', 'abc', '-1004', '-1005', '555'] as $target) {
            $put(['senders' => 'all', 'target_chat_id' => $target])->assertSessionHasErrors('target_chat_id');
        }
        // Not the invoice source: nothing to set here.
        $put(['senders' => 'all'], $plain)->assertSessionHasErrors('invoices');
        $this->actingAs($admin)->put(route('admin.telegram-groups.invoices', TelegramChat::where('chat_id', '555')->first()), ['senders' => 'all'])->assertNotFound();
        $this->actingAs(User::factory()->create())->put(route('admin.telegram-groups.invoices', $group), ['senders' => 'all'])->assertRedirect();
        $this->put(route('admin.telegram-groups.invoices', $group), ['senders' => 'all'])->assertRedirect();

        $settings = InvoiceParserSetting::current()->refresh();
        $this->assertSame(['111', '-1003'], [$settings->source_from_ids, $settings->target_chat_id]);
    }

    public function test_review_cases(): void
    {
        $group = $this->source();
        TelegramChat::create(['chat_id' => '-1002', 'type' => 'group', 'title' => 'Accountants']);
        TelegramChat::create(['chat_id' => '-1004', 'type' => 'group', 'title' => 'Gone group', 'bot_status' => 'left']);
        TelegramChat::create(['chat_id' => '-1005', 'type' => 'channel', 'title' => 'News channel']);
        $settings = InvoiceParserSetting::current();
        $settings->update(['enabled' => true, 'target_chat_id' => '-1004', 'source_from_ids' => '111']);
        $admin = $this->admin();
        $put = fn (array $data) => $this->actingAs($admin)->put(route('admin.telegram-groups.invoices', $group), $data);

        // Groups that would be refused are not offered; the saved one is still shown.
        $html = $this->actingAs($admin)->get(route('admin.telegram-groups.show', $group))->getContent();
        $this->assertStringContainsString('Accountants', $html);
        $this->assertStringNotContainsString('News channel', $html);
        $this->assertMatchesRegularExpression('/<option value="-1004" selected/', $html);

        // A target saved earlier (the bot has left it since) does not block changing the senders.
        $put(['senders' => 'chosen', 'from_ids' => ['222'], 'target_chat_id' => '-1004'])->assertSessionHasNoErrors();
        $this->assertSame('222', $settings->refresh()->source_from_ids);

        // What is left in the hidden list is not checked for "Everyone".
        $put(['senders' => 'all', 'other_ids' => 'abc', 'from_ids' => ['x'], 'target_chat_id' => '-1002'])->assertSessionHasNoErrors()
            ->assertRedirect(route('admin.telegram-groups.show', $group).'#invoices');
        $this->assertSame([null, '-1002', true], [$settings->refresh()->source_from_ids, $settings->target_chat_id, $settings->enabled]);

        // No group left for the result: the parser goes off and says so.
        $put(['senders' => 'all', 'target_chat_id' => ''])->assertSessionHasErrors('target_chat_id');
        $this->assertSame([null, false], [$settings->refresh()->target_chat_id, $settings->enabled]);
    }

    public function test_admin_pages_use_the_full_width(): void
    {
        foreach (['ai-team/test-cases/form', 'clients/form', 'clients/person', 'orders/show', 'products/edit', 'sales-knowledge/form', 'chat-conversations/index'] as $view) {
            $this->assertDoesNotMatchRegularExpression('/^<div class="[^"]*max-w-[2-7]xl/m', file_get_contents(resource_path("views/admin/{$view}.blade.php")), $view);
        }
    }
}
