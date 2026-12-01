<?php

namespace Tests\Feature;

use App\Http\Middleware\AdminMiddleware;
use App\Models\InvoiceMessage;
use App\Models\InvoiceParserSetting;
use App\Models\TelegramChat;
use App\Models\TelegramUser;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Security probes for the invoice section of the Telegram group page (admin.telegram-groups.invoices). */
class SecurityTelegramGroupInvoicesTest extends TestCase
{
    use RefreshDatabase;

    private TelegramChat $group;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->group = TelegramChat::create(['chat_id' => '-1001', 'type' => 'supergroup', 'title' => 'Invoices in']);
        TelegramChat::create(['chat_id' => '-1003', 'type' => 'group', 'title' => 'Accountants']);
        TelegramChat::create(['chat_id' => '-1004', 'type' => 'group', 'title' => 'Gone', 'bot_status' => 'left']);
        TelegramChat::create(['chat_id' => '-1005', 'type' => 'channel', 'title' => 'News']);
        TelegramChat::create(['chat_id' => '555', 'type' => 'private', 'title' => 'Someone']);
        config(['services.telegram.chat_id' => '-2001', 'services.telegram.alert_chat_id' => '-2002']);
        InvoiceParserSetting::current()->update(['source_chat_id' => '-1001', 'json_chat_id' => '777', 'source_from_ids' => '111', 'target_chat_id' => '-1003']);
        $this->admin = User::factory()->create(['is_admin' => true]);
    }

    private function send(array $data)
    {
        return $this->actingAs($this->admin)->from(route('admin.telegram-groups.show', $this->group))
            ->put(route('admin.telegram-groups.invoices', $this->group), $data);
    }

    private function target(): ?string
    {
        return InvoiceParserSetting::current()->target_chat_id;
    }

    /** Another spelling of a forbidden chat ID (leading zeros, "-0…", whitespace) must not get through. */
    public function test_other_spellings_of_a_forbidden_target_are_refused(): void
    {
        $accepted = [];
        foreach ([
            'source' => ['-01001', "-1001\n", ' -1001', "-1001\u{00A0}"],
            'sales' => ['-02001', '-002001'],
            'alerts' => ['-02002'],
            'json recipient' => ['0777', '00777'],
            'group the bot left' => ['-01004', '-001004'],
            'channel' => ['-01005'],
            'private chat' => ['0555', '00555'],
        ] as $what => $spellings) {
            foreach ($spellings as $spelling) {
                $this->send(['senders' => 'all', 'target_chat_id' => $spelling]);
                if ($this->target() !== '-1003') {
                    $accepted[] = $what.': '.json_encode($spelling).' stored as '.json_encode($this->target());
                    InvoiceParserSetting::current()->update(['target_chat_id' => '-1003', 'source_from_ids' => '111']);
                }
            }
        }
        $this->assertSame([], $accepted);
    }

    /** A tampered or partial form never widens the senders to "everyone". */
    public function test_a_tampered_form_never_sets_everyone(): void
    {
        foreach ([
            [],
            ['target_chat_id' => '-1003'],
            ['senders' => ['all']],
            ['senders' => 'ALL'],
            ['senders' => 'all '.'x'],
            ['senders' => 'chosen'],
            ['senders' => 'chosen', 'from_ids' => []],
            ['senders' => 'chosen', 'from_ids' => ['']],
            ['senders' => 'chosen', 'from_ids' => [null]],
            ['senders' => 'chosen', 'from_ids' => 'x'],
            ['senders' => 'chosen', 'other_ids' => ' , ; '],
            ['senders' => 'chosen', 'from_ids' => ['١٢٣']],
            ['senders' => 'chosen', 'from_ids' => ['12 34']],
            ['senders' => 'chosen', 'from_ids' => ["12\n34"]],
            ['senders' => 'chosen', 'from_ids' => ['+12']],
            ['senders' => 'chosen', 'from_ids' => ['-']],
        ] as $data) {
            $this->send($data);
            $this->assertSame('111', InvoiceParserSetting::current()->source_from_ids, json_encode($data));
        }
    }

    /** Refused input of a wrong shape is flashed back; the page must still open. */
    public function test_the_page_opens_after_a_refused_form_of_a_wrong_shape(): void
    {
        $broken = [];
        foreach ([
            'from_ids nested' => ['senders' => 'chosen', 'from_ids' => [['1']]],
            'target array' => ['senders' => 'all', 'target_chat_id' => ['-1003']],
            'other_ids array' => ['senders' => 'chosen', 'other_ids' => ['1']],
            'senders array' => ['senders' => ['chosen']],
        ] as $what => $data) {
            $status = $this->followingRedirects()->actingAs($this->admin)->from(route('admin.telegram-groups.show', $this->group))
                ->put(route('admin.telegram-groups.invoices', $this->group), $data)->status();
            if ($status !== 200) {
                $broken[] = "$what: HTTP $status";
            }
        }
        $this->assertSame([], $broken);
    }

    public function test_guests_non_admins_and_missing_csrf_are_refused(): void
    {
        $url = route('admin.telegram-groups.invoices', $this->group);
        $this->put($url, ['senders' => 'all'])->assertRedirect();
        $this->actingAs(User::factory()->create())->put($url, ['senders' => 'all'])->assertRedirect();
        $this->assertSame('111', InvoiceParserSetting::current()->source_from_ids);

        $route = app('router')->getRoutes()->getByName('admin.telegram-groups.invoices');
        $this->assertContains(AdminMiddleware::class, app('router')->gatherRouteMiddleware($route));
        $this->assertContains('web', $route->gatherMiddleware());
        $this->assertSame(['PUT'], $route->methods());
    }

    /** Names from Telegram are escaped in the list, the select and Alpine attributes. */
    public function test_names_are_escaped(): void
    {
        $x = '"><img src=x onerror=alert(1)>\'}};alert(2)//';
        InvoiceMessage::create(['chat_id' => '-1001', 'message_id' => 1, 'file_id' => 'f1', 'sender' => $x, 'sender_id' => '222', 'status' => 'done']);
        TelegramUser::create(['telegram_id' => '333', 'name' => $x, 'profile_name' => $x, 'locale' => 'ru']);
        InvoiceMessage::create(['chat_id' => '-1001', 'message_id' => 2, 'file_id' => 'f2', 'sender' => 'n', 'sender_id' => '333', 'status' => 'done']);
        TelegramChat::where('chat_id', '-1003')->update(['title' => $x]);

        $html = $this->actingAs($this->admin)->get(route('admin.telegram-groups.show', $this->group))->assertOk()->getContent();
        $this->assertStringNotContainsString('<img src=x', $html);
        $this->assertStringNotContainsString('"><img', $html);
    }
}
