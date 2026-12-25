<?php

namespace Tests\Feature;

use App\Models\ChatConversation;
use App\Models\ChatLead;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Leads list: website leads keep the chat, sales assistant leads keep the request details — both must render. */
class ChatLeadsDetailsTest extends TestCase
{
    use RefreshDatabase;

    public function test_both_kinds_of_stored_transcript_are_shown(): void
    {
        ChatLead::create(['name' => 'Web', 'phone' => '+998901112233', 'locale' => 'ru', 'channel' => 'web',
            'transcript' => [['role' => 'user', 'content' => 'Нужен сканер'], ['content' => 'no role here'], 'junk']]);
        ChatLead::create(['name' => 'Sales', 'phone' => '', 'locale' => 'uz', 'channel' => 'telegram',
            'transcript' => ['items' => ['Zebra ZD421: 2 pcs', ['x']], 'city' => 'Tashkent', 'company' => '<b>Korzinka</b>', 'business_type' => null, 'software' => null, 'conversation_id' => 999]]);

        $this->actingAs(User::factory()->create(['is_admin' => true]))->get(route('admin.chat-leads.index'))->assertOk()
            ->assertSee('Нужен сканер')->assertSee('no role here')->assertSee('Zebra ZD421: 2 pcs')->assertSee('Tashkent')
            ->assertSee('&lt;b&gt;Korzinka&lt;/b&gt;', false)->assertDontSee('Open the conversation');
    }

    private function admin(): User
    {
        return User::factory()->create(['is_admin' => true]);
    }

    /** A row written straight to the table, so shapes the model would never write can be tried too. */
    private function rawLead(?string $transcript, array $extra = []): int
    {
        return DB::table('chat_leads')->insertGetId($extra + ['name' => 'Raw', 'phone' => '+998901112233', 'locale' => 'ru',
            'channel' => 'web', 'transcript' => $transcript, 'is_handled' => false, 'created_at' => now(), 'updated_at' => now()]);
    }

    public static function shapes(): array
    {
        return [
            'null' => [null, false],
            'empty string (old rows)' => ['', false],
            'not json' => ['{broken', false],
            'json null' => ['null', false],
            'json string' => ['"just text"', false],
            'json number' => ['42', false],
            'json true' => ['true', false],
            'empty list' => ['[]', false],
            'empty object' => ['{}', false],
            'list of scalars' => ['["a", 1, null, true]', false],
            'list of lists' => ['[[1,2],[3]]', false],
            'messages without content' => ['[{"role":"user"},{"role":"assistant","content":null}]', false],
            'content as array' => ['[{"role":"user","content":["a","b"]}]', false],
            'content as number' => ['[{"role":"user","content":5}]', false],
            'role as array' => ['[{"role":["x"],"content":"shown text"}]', true],
            'role unknown' => ['[{"role":"owner","content":"shown text"}]', true],
            'role missing' => ['[{"content":"shown text"}]', true],
            'details all null' => ['{"items":[],"city":null,"company":null,"business_type":null,"software":null,"conversation_id":5}', false],
            'details nested arrays' => ['{"items":[["a"],{"b":1},null],"city":["x"],"company":{"n":1},"business_type":[],"software":null}', false],
            'details items as string' => ['{"items":"Zebra","city":"   "}', false],
            'details items null' => ['{"items":null,"company":"Korzinka"}', true],
            'details numbers' => ['{"items":[5, 2.5, true],"city":7,"conversation_id":"abc"}', true],
            'details huge conversation id' => ['{"items":["x"],"conversation_id":"1e400"}', true],
            'details negative conversation id' => ['{"items":["x"],"conversation_id":-3}', true],
            'details conversation id as array' => ['{"items":["x"],"conversation_id":[1]}', true],
            'unknown keys only' => ['{"foo":"bar"}', false],
            'sparse list (object with number keys)' => ['{"1":{"role":"user","content":"x"},"3":"y"}', false],
        ];
    }

    #[DataProvider('shapes')]
    public function test_the_page_renders_for_any_stored_shape(?string $stored, bool $button): void
    {
        $this->rawLead($stored);
        $this->rawLead($stored, ['channel' => 'mcp']);
        $this->rawLead($stored, ['channel' => 'telegram', 'phone' => '', 'topic' => '[Unfinished] scanners']);
        $this->rawLead($stored, ['channel' => 'business', 'phone' => '']);

        $response = $this->actingAs($this->admin())->get(route('admin.chat-leads.index'))->assertOk();
        $html = $response->getContent();

        $this->assertSame($button ? 4 : 0, preg_match_all('~>(Transcript|Details)</button>~', $html), 'toggle buttons');
        $this->assertSame($button ? 4 : 0, substr_count($html, 'bg-slate-50 border border-slate-100 rounded-lg p-3'), 'panels');
        $this->assertSame(2, substr_count($html, 'no phone yet'));
    }

    public function test_an_mcp_lead_and_an_unfinished_lead_show_no_button(): void
    {
        ChatLead::create(['channel' => 'mcp', 'name' => 'Mcp client', 'phone' => '+998901112233', 'locale' => 'en', 'topic' => 'Printers']);
        ChatLead::create(['channel' => 'telegram', 'name' => 'Unfinished', 'phone' => '', 'locale' => 'uz', 'topic' => '[Unfinished] labels',
            'transcript' => ['items' => [], 'city' => null, 'company' => null, 'business_type' => null, 'software' => null, 'conversation_id' => 1]]);

        $this->actingAs($this->admin())->get(route('admin.chat-leads.index'))->assertOk()
            ->assertSee('Mcp client')->assertSee('[Unfinished] labels')->assertSee('no phone yet')
            ->assertDontSee('>Transcript<', false)->assertDontSee('>Details<', false)->assertDontSee('bg-slate-50 border border-slate-100 rounded-lg p-3', false);
    }

    /** A sales lead with nothing but a summary still links to its conversation. */
    public function test_a_lead_without_details_still_links_to_its_conversation(): void
    {
        $conversation = ChatConversation::create(['uuid' => (string) Str::uuid(), 'channel' => 'telegram', 'external_id' => '555', 'locale' => 'ru', 'messages' => []]);
        ChatLead::create(['channel' => 'telegram', 'name' => 'Summary only', 'phone' => '', 'locale' => 'uz', 'topic' => 'Wants a call',
            'transcript' => ['items' => [], 'city' => null, 'company' => null, 'business_type' => null, 'software' => null, 'conversation_id' => $conversation->id]]);

        $this->actingAs($this->admin())->get(route('admin.chat-leads.index'))->assertOk()
            ->assertSee('href="'.e(route('admin.chat-conversations.show', $conversation->id)).'"', false)->assertDontSee('>Details<', false);
    }

    public function test_everything_is_escaped(): void
    {
        $x = '<script>alert(1)</script>';
        $q = '"><img src=x onerror=alert(2)>';
        ChatLead::create(['name' => 'Web'.$x, 'phone' => '+998901112233', 'locale' => 'ru', 'topic' => $x, 'page_url' => 'javascript:alert(3)'.$q,
            'transcript' => [['role' => $x, 'content' => $x.$q], ['role' => 'user', 'content' => '{{ 7*7 }} @php echo 1; @endphp']]]);
        ChatLead::create(['name' => 'Sales', 'phone' => '', 'locale' => 'uz', 'channel' => 'telegram',
            'transcript' => ['items' => [$x, $q], 'city' => $x, 'company' => $q, 'business_type' => $x, 'software' => $q, 'conversation_id' => '1'.$q]]);

        $html = $this->actingAs($this->admin())->get(route('admin.chat-leads.index'))->assertOk()->getContent();

        $this->assertStringNotContainsString('<script>alert(1)', $html);
        $this->assertStringNotContainsString('<img src=x', $html);
        $this->assertStringNotContainsString('onerror=alert(2)>', $html);
        $this->assertStringNotContainsString('href="javascript:', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        $this->assertStringContainsString('{{ 7*7 }}', $html); // shown as text, not run
        $this->assertStringNotContainsString('Open the conversation', $html);
    }

    public function test_labels_and_roles(): void
    {
        ChatLead::create(['name' => 'Web', 'phone' => '+998901112233', 'locale' => 'ru',
            'transcript' => [['role' => 'user', 'content' => 'c1'], ['role' => 'assistant', 'content' => 'c2'], ['role' => 'admin', 'content' => 'c3'], ['content' => 'c4']]]);

        $this->actingAs($this->admin())->get(route('admin.chat-leads.index'))->assertOk()
            ->assertSeeInOrder(['>Transcript<', 'Visitor:', 'c1', 'Rustam:', 'c2', 'BDB team:', 'c3', 'Visitor:', 'c4'], false)
            ->assertDontSee('>Details<', false);
    }

    public function test_details_rows_cyrillic_and_long_values(): void
    {
        $long = str_repeat('Оченьдлинноеслово', 60);
        ChatLead::create(['name' => 'Sales', 'phone' => '+998901112233', 'locale' => 'uz', 'channel' => 'business',
            'transcript' => ['items' => ['Термопринтер Zebra ZD421: 2 шт', "Yorliq 58×40 — o'ram", $long], 'city' => 'Toshkent', 'company' => 'ООО «Корзинка»',
                'business_type' => 'Do‘kon', 'software' => '1C', 'conversation_id' => null]]);

        $this->actingAs($this->admin())->get(route('admin.chat-leads.index'))->assertOk()
            ->assertSeeInOrder(['>Details<', 'Термопринтер Zebra ZD421: 2 шт', $long, 'Company', 'ООО «Корзинка»', 'City', 'Toshkent', 'Business', 'Do‘kon', 'Software', '1C'], false)
            ->assertSee("Yorliq 58×40 — o'ram")->assertDontSee('>Transcript<', false)->assertDontSee('Open the conversation');
    }

    public function test_the_conversation_link_only_for_an_existing_conversation(): void
    {
        $conversation = ChatConversation::create(['uuid' => (string) Str::uuid(), 'channel' => 'telegram', 'external_id' => '555', 'locale' => 'ru', 'messages' => []]);
        ChatLead::create(['name' => 'Has chat', 'phone' => '', 'locale' => 'uz', 'channel' => 'telegram',
            'transcript' => ['items' => ['Scanner'], 'conversation_id' => $conversation->id]]);

        $url = route('admin.chat-conversations.show', $conversation->id);
        $response = $this->actingAs($admin = $this->admin())->get(route('admin.chat-leads.index'))->assertOk();
        $response->assertSee('href="'.e($url).'"', false)->assertSee('Open the conversation');
        $this->actingAs($admin)->get($url)->assertOk();

        $conversation->delete();
        $this->actingAs($admin)->get(route('admin.chat-leads.index'))->assertOk()
            ->assertSee('Scanner')->assertDontSee('Open the conversation');
    }

    public function test_guests_and_non_admins_cannot_open_the_list(): void
    {
        $this->get(route('admin.chat-leads.index'))->assertRedirect(route('admin.login'));
        $response = $this->actingAs(User::factory()->create(['is_admin' => false]))->get(route('admin.chat-leads.index'));
        $this->assertNotSame(200, $response->getStatusCode());
    }

    /** How many queries a full page of sales leads makes (update the numbers if the link is loaded in one query). */
    public function test_query_count_for_a_full_page_of_sales_leads(): void
    {
        $conversation = ChatConversation::create(['uuid' => (string) Str::uuid(), 'channel' => 'telegram', 'external_id' => '555', 'locale' => 'ru', 'messages' => []]);
        $admin = $this->admin();
        $count = function () use ($admin) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($admin)->get(route('admin.chat-leads.index'))->assertOk();
            $log = DB::getQueryLog();
            DB::disableQueryLog();

            return [count($log), count(array_filter($log, fn ($q) => str_contains($q['query'], 'exists') && str_contains($q['query'], 'chat_conversations')))];
        };

        [$base, $baseExists] = $count();
        foreach (range(1, 50) as $i) {
            ChatLead::create(['name' => 'Sales '.$i, 'phone' => '', 'locale' => 'uz', 'channel' => 'telegram',
                'transcript' => ['items' => ['Scanner'], 'conversation_id' => $conversation->id]]);
        }
        [$full, $exists] = $count();
        // The conversations of a page are looked up in one query, not one per lead; the only other new query is the
        // page's own select (the paginator skips it while the table is empty).
        $this->assertSame(0, $exists - $baseExists);
        $this->assertSame(2, $full - $base);
    }
}
