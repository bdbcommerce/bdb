<?php

namespace Tests\Feature;

use App\Http\Middleware\AdminMiddleware;
use App\Models\AiModel;
use App\Models\CatalogSetting;
use App\Models\ColorTheme;
use App\Models\InvoiceParserSetting;
use App\Models\McpSetting;
use App\Models\SalesAssistantSetting;
use App\Models\SalesReportSetting;
use App\Models\ScheduledTaskRun;
use App\Models\SeoSetting;
use App\Models\User;
use App\Models\UzqrSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** QA of System → Settings (the hub that replaced the settings items of the sidebar): access, cards, state chips, menu state, reachability. */
class AdminSettingsHubQaTest extends TestCase
{
    use RefreshDatabase;

    /** Card title => route it must open. */
    private const CARDS = [
        'Company profile' => 'admin.company-info.edit',
        'SEO & AI visibility' => 'admin.seo.edit',
        'Site colors' => 'admin.color-themes.index',
        'Telegram bot' => 'admin.telegram.edit',
        'Sales assistant' => 'admin.sales-assistant.edit',
        'AI models' => 'admin.ai-models.index',
        'MCP server' => 'admin.mcp.edit',
        'Product catalog source' => 'admin.catalog.index',
        'Invoice parser' => 'admin.invoice-parser.edit',
        'UzQR' => 'admin.uzqr-settings.edit',
        'Sales report' => 'admin.sales-report.index',
        'Scheduled tasks' => 'admin.scheduled-tasks.index',
    ];

    /** Settings pages with no sidebar item of their own: the hub is their only way in, and "Settings" is highlighted on them. */
    private const BEHIND_THE_HUB = [
        'admin.company-info.edit', 'admin.seo.edit', 'admin.color-themes.index', 'admin.telegram.edit', 'admin.sales-assistant.edit',
        'admin.ai-models.index', 'admin.uzqr-settings.edit', 'admin.mcp.edit', 'admin.invoice-parser.edit',
    ];

    /** Every item of the sidebar before the regroup (HEAD c635474), plus the two AI team mock-up pages below. */
    private const OLD_MENU = [
        'admin.dashboard', 'admin.analytics', 'admin.scheduled-tasks.index', 'admin.awaiting-replies.index',
        'admin.ai-team.shadow', 'admin.expert-questions.index', 'admin.client-requests.index', 'admin.chat-leads.index',
        'admin.chat-conversations.index', 'admin.telegram-chats.index', 'admin.telegram-groups.index', 'admin.telegram-users.index', 'admin.clients.index',
        'admin.ai-employees.index', 'admin.sales-knowledge.index', 'admin.knowledge.index', 'admin.catalog.index',
        'admin.sales-assistant.prompt', 'admin.ai-instructions.index', 'admin.ai-test-cases.index', 'admin.ai-team.sandbox',
        'admin.ai-team.traces', 'admin.sales-report.index', 'admin.uzqr.index', 'admin.invoice-messages.index', 'admin.company-info.edit',
        'admin.banners.index', 'admin.seo.edit', 'admin.color-themes.index', 'admin.brands.index', 'admin.industries.index',
        'admin.customers.index', 'admin.articles.index', 'admin.article-categories.index', 'admin.job-applications.index',
        'admin.vacancies.index', 'admin.telegram.edit', 'admin.sales-assistant.edit', 'admin.ai-models.index',
        'admin.uzqr-settings.edit', 'admin.mcp.edit',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(); // the Telegram bot page asks Telegram for the webhook status when a token is set
    }

    private function admin(): User
    {
        return User::factory()->create(['is_admin' => true]);
    }

    private function hub(?User $admin = null): string
    {
        return $this->actingAs($admin ?? $this->admin())->get(route('admin.settings.index'))->assertOk()->getContent();
    }

    private function main(string $html): string
    {
        preg_match('/<main\b.*?<\/main>/s', $html, $m);

        return $m[0] ?? '';
    }

    private function sidebar(string $html): string
    {
        preg_match('/<nav class="flex-1[^>]*aria-label="Main".*?<\/nav>/s', $html, $m);

        return $m[0] ?? '';
    }

    /** @return array<string, array{url: string, state: ?string, good: ?bool}> cards of the hub by title */
    private function cards(string $html): array
    {
        preg_match_all('#<a href="([^"]+)"[^>]*>\s*<div[^>]*>\s*<div[^>]*>\s*<h3[^>]*>(.*?)</h3>\s*(?:<span class="([^"]*)">(.*?)</span>)?#s', $this->main($html), $m, PREG_SET_ORDER);
        $cards = [];
        foreach ($m as $c) {
            $cards[html_entity_decode($c[2])] = [
                'url' => html_entity_decode($c[1]),
                'state' => isset($c[4]) ? html_entity_decode(trim($c[4])) : null,
                'good' => isset($c[3]) && $c[3] !== '' ? str_contains($c[3], 'bg-slate-900') : null,
            ];
        }

        return $cards;
    }

    private function chip(string $title, ?User $admin = null): ?string
    {
        return $this->cards($this->hub($admin))[$title]['state'] ?? null;
    }

    /** @return list<string> hrefs of the sidebar items marked as the current page */
    private function current(string $html): array
    {
        preg_match_all('/<a href="([^"]+)"\s+aria-current="page"/', $this->sidebar($html), $m);

        return $m[1];
    }

    /** @return list<string> */
    private function openGroups(string $html): array
    {
        preg_match_all('/<ul id="nav-group-([a-z-]+)"([^>]*)>/', $html, $m, PREG_SET_ORDER);

        return collect($m)->reject(fn ($x) => str_contains($x[2], 'x-cloak'))->map(fn ($x) => $x[1])->values()->all();
    }

    private function breadcrumbHtml(string $html): string
    {
        preg_match('/<nav aria-label="Breadcrumb">\s*<p[^>]*>(.*?)<\/p>/s', $html, $m);

        return trim(preg_replace('/\s+/', ' ', $m[1] ?? ''));
    }

    // --- Access -------------------------------------------------------------------

    public function test_the_hub_needs_an_admin(): void
    {
        $this->get(route('admin.settings.index'))->assertRedirect(route('admin.login'));

        $user = User::factory()->create(['is_admin' => false]);
        $res = $this->actingAs($user)->get(route('admin.settings.index'));
        $this->assertNotSame(200, $res->status());
        $res->assertRedirect(route('admin.login'));
        $res->assertDontSee('Company profile');

        $route = Route::getRoutes()->getByName('admin.settings.index');
        $this->assertSame('admin/settings', $route->uri());
        $this->assertSame(['GET', 'HEAD'], $route->methods());
        $this->assertContains(AdminMiddleware::class, Route::gatherRouteMiddleware($route));
        // Nothing can be posted to the hub.
        $this->actingAs($this->admin())->post('/admin/settings')->assertStatus(405);
    }

    // --- Cards --------------------------------------------------------------------

    public function test_every_card_opens_its_page_for_an_admin(): void
    {
        $admin = $this->admin();
        $cards = $this->cards($this->hub($admin));

        $this->assertSame(array_keys(self::CARDS), array_keys($cards));
        foreach (self::CARDS as $title => $name) {
            $url = $cards[$title]['url'];
            $this->assertSame(route($name), strtok($url, '?'), $title);
            $page = $this->actingAs($admin)->get($url);
            $page->assertOk();
            $this->assertStringContainsString('aria-label="Breadcrumb"', $page->getContent(), $title);
        }
        // The catalog card opens the price list tab (source, loads), not the items from 1C.
        $this->assertSame(route('admin.catalog.index', ['list' => 'prices']), $cards['Product catalog source']['url']);
        // No other link in the page body.
        $this->assertSame(count(self::CARDS), preg_match_all('/<a\b/', $this->main($this->hub($admin))));
    }

    public function test_the_catalog_card_opens_the_price_list_even_when_items_are_loaded(): void
    {
        $admin = $this->admin();
        DB::table('onec_items')->insert(['onec_id' => 'qa-1', 'code' => 9001, 'name' => 'Xprinter XP-807', 'created_at' => now(), 'updated_at' => now()]);

        // A bare /admin/catalog now goes to the items; the card must not.
        $this->actingAs($admin)->get(route('admin.catalog.index'))->assertRedirect(route('admin.products.index'));
        $this->actingAs($admin)->get($this->cards($this->hub($admin))['Product catalog source']['url'])->assertOk();
    }

    public function test_every_settings_page_that_left_the_sidebar_is_linked_from_the_hub(): void
    {
        $admin = $this->admin();
        $hub = $this->hub($admin);
        $nav = $this->sidebar($hub);

        foreach (self::BEHIND_THE_HUB as $name) {
            $this->assertStringNotContainsString('href="'.route($name).'"', $nav, $name.' is still a sidebar item');
            $this->assertSame(1, substr_count($this->main($hub), 'href="'.route($name).'"'), $name.' has no card');
        }
        // One "Settings" item, in System, next to Scheduled tasks.
        preg_match('/<ul id="nav-group-system".*?<\/ul>/s', $hub, $system);
        preg_match_all('/<a href="([^"]+)"/', $system[0], $links);
        $this->assertSame([route('admin.settings.index'), route('admin.scheduled-tasks.index')], $links[1]);
        $this->assertSame(1, substr_count($nav, 'href="'.route('admin.settings.index').'"'));
    }

    // --- Menu state ---------------------------------------------------------------

    public function test_settings_pages_highlight_settings_and_link_back_to_the_hub(): void
    {
        $admin = $this->admin();
        $theme = ColorTheme::create(['name' => 'QA theme', 'accent' => '#1d4ed8']);
        $model = AiModel::create(['name' => 'M', 'provider' => 'gemini', 'model' => 'gemini-x', 'tasks' => ['chat']]);
        $hubUrl = route('admin.settings.index');

        $urls = array_map(fn ($name) => route($name), self::BEHIND_THE_HUB);
        array_push($urls, route('admin.color-themes.create'), route('admin.color-themes.edit', $theme), route('admin.ai-models.create'), route('admin.ai-models.edit', $model));

        foreach ($urls as $url) {
            $html = $this->actingAs($admin)->get($url)->assertOk()->getContent();
            $this->assertSame([$hubUrl], $this->current($html), $url);
            $this->assertSame(1, substr_count($html, 'aria-current="page"'), $url);
            $this->assertSame(['system'], $this->openGroups($html), $url);
            $this->assertStringContainsString("openGroup: 'system'", $html, $url);
            $this->assertMatchesRegularExpression('#^System <span[^>]*>/</span> <a href="'.preg_quote($hubUrl, '#').'"[^>]*>Settings</a>$#', $this->breadcrumbHtml($html), $url);
        }

        // The hub itself: highlighted, and its own breadcrumb item is plain text.
        $html = $this->hub($admin);
        $this->assertSame([$hubUrl], $this->current($html));
        $this->assertSame(['system'], $this->openGroups($html));
        $this->assertMatchesRegularExpression('#^System <span[^>]*>/</span> Settings$#', $this->breadcrumbHtml($html));
        $this->assertStringContainsString('<title>Settings — BDB CMS</title>', $html);
        $this->assertMatchesRegularExpression('#<h1[^>]*>Settings</h1>#', $html);
    }

    public function test_pages_that_kept_a_sidebar_item_are_not_taken_for_settings(): void
    {
        $admin = $this->admin();
        foreach ([
            'admin.sales-report.index' => ['sales', 'Sales report'],
            'admin.scheduled-tasks.index' => ['system', 'Scheduled tasks'],
            'admin.invoice-messages.index' => ['sales', 'Invoices'],
            'admin.uzqr.index' => ['sales', 'UzQR payments'],
            'admin.sales-assistant.prompt' => ['ai-team', 'Sales playbook'],
            'admin.telegram-chats.index' => ['customers', 'Conversations'],
            'admin.telegram-groups.index' => ['customers', 'Telegram groups'],
            'admin.job-applications.index' => ['inbox', 'Job applications'],
            'admin.customers.index' => ['website', 'Reference customers'],
            'admin.analytics' => ['website', 'Site analytics'],
            'admin.ai-team.traces' => ['ai-quality', 'Traces'],
        ] as $name => [$group, $label]) {
            $html = $this->actingAs($admin)->get(route($name))->assertOk()->getContent();
            $this->assertSame([$group], $this->openGroups($html), $name);
            $this->assertCount(1, $this->current($html), $name);
            $this->assertStringEndsWith('/ '.$label, preg_replace('/\s+/', ' ', strip_tags($this->breadcrumbHtml($html))), $name);
        }
        // The catalog card of the hub leads to a page of the Sales group (it has its own sidebar item).
        $html = $this->actingAs($admin)->get(route('admin.catalog.index', ['list' => 'prices']))->assertOk()->getContent();
        $this->assertSame([route('admin.catalog.index')], $this->current($html));
    }

    public function test_every_admin_index_page_has_exactly_one_current_sidebar_item(): void
    {
        $admin = $this->admin();
        $checked = [];

        foreach (Route::getRoutes() as $route) {
            $name = $route->getName();
            if (! $name || ! str_starts_with($name, 'admin.') || $name === 'admin.login' || ! in_array('GET', $route->methods()) || str_contains($route->uri(), '{')) {
                continue;
            }
            $res = $this->actingAs($admin)->get(route($name));
            if ($res->status() !== 200 || ! str_contains($res->getContent(), 'aria-label="Main"')) {
                continue; // a redirect, or a file / JSON endpoint
            }
            $html = $res->getContent();
            $this->assertCount(1, $this->current($html), $name);
            $this->assertSame(1, substr_count($this->sidebar($html), 'aria-current="page"'), $name); // the page body may mark its own tabs
            $open = $this->openGroups($html);
            $this->assertSame($name === 'admin.dashboard' ? [] : [true], array_map(fn ($g) => true, $open), $name.' opens '.implode(',', $open));
            $checked[] = $name;
        }
        foreach (['audit', 'gaps'] as $page) {
            $html = $this->actingAs($admin)->get(route('admin.ai-team.show', $page))->assertOk()->getContent();
            $this->assertSame([route('admin.ai-team.show', $page)], $this->current($html), $page);
            $this->assertSame(['ai-quality'], $this->openGroups($html), $page);
        }

        $this->assertGreaterThan(45, count($checked), implode(', ', $checked));
        $this->assertContains('admin.settings.index', $checked);
    }

    // --- State chips --------------------------------------------------------------

    public function test_the_hub_renders_on_a_fresh_database(): void
    {
        foreach (['seo_settings', 'mcp_settings', 'sales_assistant_settings', 'invoice_parser_settings', 'uzqr_settings', 'sales_report_settings', 'catalog_settings', 'color_themes', 'scheduled_task_runs'] as $table) {
            $this->assertTrue(Schema::hasTable($table), $table);
            DB::table($table)->delete();
        }
        AiModel::query()->delete();
        config(['services.telegram.bot_token' => null]);

        $html = $this->hub();
        $cards = $this->cards($html);
        $this->assertSame([
            'Company profile' => null,
            'SEO & AI visibility' => 'Public FAQ off',
            'Site colors' => 'Default',
            'Telegram bot' => 'No token in .env',
            'Sales assistant' => 'Off', // phpunit.xml: SALES_ASSISTANT_MODE=off
            'AI models' => 'Default model',
            'MCP server' => 'Off',
            'Product catalog source' => 'Push · not fresh',
            'Invoice parser' => 'Off',
            'UzQR' => 'Not working yet', // the switch is on by default; the connection details are missing
            'Sales report' => 'On: weekly, daily', // both switches are on by default
            'Scheduled tasks' => 'All fine',
        ], array_map(fn ($c) => $c['state'], $cards));
        foreach (['SEO & AI visibility', 'Telegram bot', 'Sales assistant', 'MCP server', 'Product catalog source', 'Invoice parser', 'UzQR'] as $off) {
            $this->assertFalse($cards[$off]['good'], $off);
        }
        foreach (['Site colors', 'AI models', 'Sales report', 'Scheduled tasks'] as $on) {
            $this->assertTrue($cards[$on]['good'], $on);
        }
        // Five sections, each with a heading the list is labelled by.
        $this->assertSame(5, preg_match_all('/<section aria-labelledby="settings-\d">/', $html));
        foreach (['Company and website', 'Messaging', 'AI', 'Sales and documents', 'System'] as $i => $title) {
            $this->assertMatchesRegularExpression('#<h2 id="settings-'.$i.'"[^>]*>'.$title.'</h2>#', $html);
        }
    }

    public function test_the_sales_assistant_chip_follows_the_env_default_on_a_fresh_database(): void
    {
        config(['services.telegram.sales_assistant' => 'on']);
        $this->assertSame('On: bot chat, Premium chats', $this->chip('Sales assistant'));
    }

    public function test_a_missing_settings_table_hides_the_chip_and_keeps_the_page(): void
    {
        Schema::drop('uzqr_settings');
        Schema::drop('ai_models');

        $cards = $this->cards($this->hub());
        $this->assertSame(array_keys(self::CARDS), array_keys($cards));
        $this->assertNull($cards['UzQR']['state']);
        $this->assertNull($cards['AI models']['state']);
        $this->assertSame('Off', $cards['MCP server']['state']);
    }

    public function test_chips_reflect_the_saved_settings(): void
    {
        $admin = $this->admin();
        $this->hub($admin); // creates the singleton rows with their defaults

        // SEO: the public FAQ switch.
        SeoSetting::current()->update(['faq_enabled' => true]);
        $this->assertSame('Public FAQ on', $this->chip('SEO & AI visibility', $admin));
        SeoSetting::current()->update(['faq_enabled' => false]);
        $this->assertSame('Public FAQ off', $this->chip('SEO & AI visibility', $admin));

        // Site colors: the active theme's name.
        $theme = ColorTheme::create(['name' => 'Ocean', 'accent' => '#1d4ed8', 'is_active' => true]);
        $this->assertSame('Ocean', $this->chip('Site colors', $admin));
        $theme->update(['is_active' => false]);
        $this->assertSame('Default', $this->chip('Site colors', $admin));

        // Telegram bot: only whether the token is in .env.
        config(['services.telegram.bot_token' => '123456:QA-SECRET-TOKEN']);
        $html = $this->hub($admin);
        $this->assertSame('Token set', $this->cards($html)['Telegram bot']['state']);
        $this->assertStringNotContainsString('QA-SECRET-TOKEN', $html);
        config(['services.telegram.bot_token' => '']);
        $this->assertSame('No token in .env', $this->chip('Telegram bot', $admin));

        // Sales assistant: which chats it answers in.
        SalesAssistantSetting::current()->update(['bot_mode' => 'on', 'business_mode' => 'off']);
        $this->assertSame('On: bot chat', $this->chip('Sales assistant', $admin));
        SalesAssistantSetting::current()->update(['bot_mode' => 'off', 'business_mode' => 'on']);
        $this->assertSame('On: Premium chats', $this->chip('Sales assistant', $admin));
        SalesAssistantSetting::current()->update(['bot_mode' => 'on']);
        $this->assertSame('On: bot chat, Premium chats', $this->chip('Sales assistant', $admin));
        SalesAssistantSetting::current()->update(['bot_mode' => 'off', 'business_mode' => 'off']);
        $this->assertSame('Off', $this->chip('Sales assistant', $admin));

        // AI models: the number switched on.
        $model = AiModel::create(['name' => 'M1', 'provider' => 'gemini', 'model' => 'gemini-x', 'api_key' => 'QA-AI-KEY-123', 'tasks' => ['chat'], 'is_active' => true]);
        AiModel::create(['name' => 'M2', 'provider' => 'openai', 'model' => 'x', 'tasks' => ['chat'], 'is_active' => false]);
        $html = $this->hub($admin);
        $this->assertSame('1 active', $this->cards($html)['AI models']['state']);
        $this->assertStringNotContainsString('QA-AI-KEY-123', $html);
        $model->update(['is_active' => false]);
        $this->assertSame('Default model', $this->chip('AI models', $admin));

        // MCP server and the invoice parser: on / off.
        McpSetting::current()->update(['enabled' => true]);
        InvoiceParserSetting::current()->update(['enabled' => true]);
        $cards = $this->cards($this->hub($admin));
        $this->assertSame(['On', true], [$cards['MCP server']['state'], $cards['MCP server']['good']]);
        $this->assertSame(['On', true], [$cards['Invoice parser']['state'], $cards['Invoice parser']['good']]);
        McpSetting::current()->update(['enabled' => false]);
        InvoiceParserSetting::current()->update(['enabled' => false]);
        $this->assertSame('Off', $this->chip('MCP server', $admin));
        $this->assertSame('Off', $this->chip('Invoice parser', $admin));

        // Product catalog: source and freshness.
        CatalogSetting::current()->forceFill(['last_success_at' => now()->subHour()])->save();
        $cards = $this->cards($this->hub($admin));
        $this->assertSame(['Push · fresh', true], [$cards['Product catalog source']['state'], $cards['Product catalog source']['good']]);
        CatalogSetting::current()->forceFill(['source' => 'pull', 'last_success_at' => now()->subDays(3)])->save();
        $cards = $this->cards($this->hub($admin));
        $this->assertSame(['Pull · not fresh', false], [$cards['Product catalog source']['state'], $cards['Product catalog source']['good']]);

        // Sales report: weekly / daily.
        SalesReportSetting::current()->forceFill(['enabled' => true, 'daily_enabled' => false])->save();
        $this->assertSame('On: weekly', $this->chip('Sales report', $admin));
        SalesReportSetting::current()->forceFill(['daily_enabled' => true])->save();
        $this->assertSame('On: weekly, daily', $this->chip('Sales report', $admin));
        SalesReportSetting::current()->forceFill(['enabled' => false])->save();
        $this->assertSame('On: daily', $this->chip('Sales report', $admin));
        SalesReportSetting::current()->forceFill(['daily_enabled' => false])->save();
        $cards = $this->cards($this->hub($admin));
        $this->assertSame(['Off', false], [$cards['Sales report']['state'], $cards['Sales report']['good']]);

        // Scheduled tasks: tasks whose latest run failed.
        ScheduledTaskRun::create(['task' => 'sitemap', 'trigger' => 'schedule', 'status' => 'failed', 'exit_code' => 1, 'started_at' => now()->subMinutes(5), 'finished_at' => now()->subMinutes(5)]);
        $cards = $this->cards($this->hub($admin));
        $this->assertSame(['1 failed', false], [$cards['Scheduled tasks']['state'], $cards['Scheduled tasks']['good']]);
        ScheduledTaskRun::create(['task' => 'sitemap', 'trigger' => 'schedule', 'status' => 'ok', 'exit_code' => 0, 'started_at' => now(), 'finished_at' => now()]);
        $this->assertSame('All fine', $this->chip('Scheduled tasks', $admin));
    }

    public function test_the_uzqr_chip_tells_switched_on_from_working(): void
    {
        $admin = $this->admin();
        UzqrSetting::current()->update(['enabled' => false]);
        $this->assertSame('Off', $this->chip('UzQR', $admin));

        UzqrSetting::current()->update(['enabled' => true]);
        $cards = $this->cards($this->hub($admin));
        $this->assertSame(['Not working yet', false], [$cards['UzQR']['state'], $cards['UzQR']['good']]);

        config(['services.uzqr.base_url' => 'https://uzqr.example.uz', 'services.uzqr.inn' => '123456789',
            'services.uzqr.key' => 'QA-UZQR-KEY-987', 'services.uzqr.fiscal_module' => 'AB123456789012']);
        $html = $this->hub($admin);
        $this->assertSame(['On', true], [$this->cards($html)['UzQR']['state'], $this->cards($html)['UzQR']['good']]);
        $this->assertStringNotContainsString('QA-UZQR-KEY-987', $html);

        // Complete details but switched off is still "Off".
        UzqrSetting::current()->update(['enabled' => false]);
        $this->assertSame('Off', $this->chip('UzQR', $admin));
        Http::assertNothingSent(); // the chip never calls UzQR
    }

    public function test_a_theme_name_is_escaped_and_long_names_do_not_break_the_card(): void
    {
        ColorTheme::create(['name' => '<script>alert(1)</script> Тёмная мавзу oʻzgartirildi '.str_repeat('x', 150), 'accent' => '#1d4ed8', 'is_active' => true]);

        $html = $this->hub();
        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt; Тёмная мавзу oʻzgartirildi', $html);
        // The title row wraps, so a long chip goes under the title instead of widening the card.
        $this->assertMatchesRegularExpression('#<div class="flex flex-wrap items-center[^"]*">\s*<h3#', $html);
        $this->assertMatchesRegularExpression('#<div class="min-w-0 flex-1">#', $this->main($html));
    }

    public function test_opening_the_hub_changes_no_setting(): void
    {
        $admin = $this->admin();
        $this->hub($admin);
        $before = [];
        foreach (['seo_settings', 'mcp_settings', 'sales_assistant_settings', 'invoice_parser_settings', 'uzqr_settings', 'sales_report_settings', 'catalog_settings'] as $table) {
            $before[$table] = DB::table($table)->get()->toJson();
        }
        $this->hub($admin);
        foreach ($before as $table => $json) {
            $this->assertSame($json, DB::table($table)->get()->toJson(), $table);
            $this->assertSame(1, DB::table($table)->count(), $table);
        }
        Http::assertNothingSent();
    }

    // --- UI conventions -----------------------------------------------------------

    public function test_the_hub_follows_the_ui_conventions(): void
    {
        $main = $this->main($this->hub());

        // Monochrome outline icons only.
        $this->assertSame(count(self::CARDS), preg_match_all('/<svg\b[^>]*>/', $main, $svgs));
        foreach ($svgs[0] as $svg) {
            $this->assertStringContainsString('fill="none"', $svg);
            $this->assertStringContainsString('stroke="currentColor"', $svg);
            $this->assertStringContainsString('aria-hidden="true"', $svg);
        }
        $this->assertDoesNotMatchRegularExpression('/\b(?:bg|text|border)-(?:red|green|blue|amber|yellow|emerald|indigo|brand)-\d/', $main);
        // One column on a phone, no fixed widths, no page-wide max-width wrapper.
        $this->assertSame(5, substr_count($main, 'grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-3'));
        $this->assertDoesNotMatchRegularExpression('/\b(?:min-)?w-\[\d+px\]|\bw-(?:64|72|80|96)\b|\bmax-w-/', $main);
        // Cards are focusable links with a visible focus ring.
        $this->assertSame(count(self::CARDS), substr_count($main, 'focus-visible:ring-2'));
    }

    // --- Reachability -------------------------------------------------------------

    public function test_nothing_from_the_old_menu_became_unreachable(): void
    {
        $admin = $this->admin();
        $hub = $this->hub($admin);
        preg_match_all('/<a href="([^"?]+)[^"]*"/', $this->sidebar($hub).$this->main($hub), $m);
        $linked = array_unique($m[1]);

        $lost = [];
        foreach (self::OLD_MENU as $name) {
            if (! in_array(route($name), $linked, true)) {
                $lost[] = $name;
            }
        }
        // Telegram chats is the only old item with no link: the same list is the "Telegram" type filter of Conversations.
        $this->assertSame(['admin.telegram-chats.index'], $lost);
        $conversations = $this->actingAs($admin)->get(route('admin.chat-conversations.index'))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#<a href="'.preg_quote(route('admin.chat-conversations.index', ['channel' => 'telegram']), '#').'"[^>]*>Telegram</a>#', $conversations);
        $this->actingAs($admin)->get(route('admin.telegram-chats.index'))->assertOk();

        foreach (['audit', 'gaps'] as $page) {
            $this->assertContains(route('admin.ai-team.show', $page), $linked);
        }
        $this->assertContains(route('admin.invoice-parser.edit'), $linked); // was linked only from Invoices
    }

    public function test_every_admin_page_without_parameters_is_reachable_by_links_from_the_menu_or_the_hub(): void
    {
        $admin = $this->admin();
        DB::table('clients')->insert(['name' => 'Acme', 'created_at' => now(), 'updated_at' => now()]); // "Add a person" is on a company's page
        $base = url('/admin');
        $queue = [route('admin.dashboard')];
        $seen = [];
        $names = [];

        while ($queue && count($seen) < 400) {
            $url = array_shift($queue);
            $path = strtok($url, '?#');
            if (isset($seen[$path])) {
                continue;
            }
            $seen[$path] = true;
            $res = $this->actingAs($admin)->get($url);
            if ($res->isRedirect()) {
                $queue[] = $res->headers->get('Location');

                continue;
            }
            if ($res->status() !== 200 || ! str_contains((string) $res->getContent(), 'aria-label="Main"')) {
                continue;
            }
            $names[] = Route::getRoutes()->match(request()->create($path, 'GET'))->getName();
            preg_match_all('/<a\b[^>]*\bhref="([^"]+)"/', $res->getContent(), $m);
            foreach ($m[1] as $href) {
                $href = html_entity_decode($href);
                if ($href === $base || str_starts_with($href, $base.'/')) {
                    $queue[] = $href;
                }
            }
        }

        $unreached = [];
        foreach (Route::getRoutes() as $route) {
            $name = $route->getName();
            if (! $name || ! str_starts_with($name, 'admin.') || $name === 'admin.login' || ! in_array('GET', $route->methods()) || str_contains($route->uri(), '{')) {
                continue;
            }
            $res = $this->actingAs($admin)->get(route($name));
            if ($res->status() === 200 && str_contains((string) $res->getContent(), 'aria-label="Main"') && ! in_array($name, $names, true)) {
                $unreached[] = $name;
            }
        }

        // Telegram chats: no link leads to this route any more (its list is a filter of Conversations, see the test above).
        $this->assertSame(['admin.telegram-chats.index'], $unreached);
        foreach (self::BEHIND_THE_HUB as $name) {
            $this->assertContains($name, $names);
        }
    }
}
