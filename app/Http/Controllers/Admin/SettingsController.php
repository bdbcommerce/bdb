<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AiModel;
use App\Models\CatalogSetting;
use App\Models\ColorTheme;
use App\Models\InvoiceParserSetting;
use App\Models\McpSetting;
use App\Models\SalesAssistantSetting;
use App\Models\SalesReportSetting;
use App\Models\SeoSetting;
use App\Models\UzqrSetting;
use App\Services\Scheduling\ScheduledTasks;
use App\Services\Uzqr\UzqrClient;
use Throwable;

/**
 * System → Settings: one page that leads to every settings screen, each with its current state.
 * No settings are changed here — the cards only read what the settings pages already store (a first visit
 * creates the empty settings rows, as those pages do).
 */
class SettingsController extends Controller
{
    public function index()
    {
        return view('admin.settings.index', ['sections' => $this->sections()]);
    }

    /** @return array<int, array{title: string, text: string, cards: array<int, array<string, mixed>>}> */
    private function sections(): array
    {
        $onOff = fn (bool $on) => $on ? ['On', true] : ['Off', false];

        return [
            ['title' => 'Company and website', 'text' => 'What visitors see about the company and how the site is found.', 'cards' => [
                $this->card('Company profile', 'Name, contacts, address, map, online shop link, the bot contact.', 'admin.company-info.edit'),
                $this->card('SEO & AI visibility', 'robots.txt, sitemap, llms.txt, AI crawlers, public FAQ, IndexNow.', 'admin.seo.edit',
                    fn () => [SeoSetting::current()->faq_enabled ? 'Public FAQ on' : 'Public FAQ off', (bool) SeoSetting::current()->faq_enabled]),
                $this->card('Site colors', 'Accent colour, greys and the colours of the header, buttons and footer.', 'admin.color-themes.index',
                    fn () => [ColorTheme::active()?->name ?? 'Default', true]),
            ]],
            ['title' => 'Messaging', 'text' => 'The Telegram bot and who answers customers.', 'cards' => [
                $this->card('Telegram bot', 'Connection of the bot to this site: connect, test, disconnect.', 'admin.telegram.edit',
                    fn () => filled(config('services.telegram.bot_token')) ? ['Token set', true] : ['No token in .env', false]),
                $this->card('Sales assistant', 'Where the AI answers, working hours and holidays, reminders, data sent to Claude.', 'admin.sales-assistant.edit',
                    function () {
                        $s = SalesAssistantSetting::current();
                        $on = array_keys(array_filter(['bot chat' => $s->bot_mode === 'on', 'Premium chats' => $s->business_mode === 'on']));

                        return $on === [] ? ['Off', false] : ['On: '.implode(', ', $on), true];
                    }),
            ]],
            ['title' => 'AI', 'text' => 'Which AI models are used and who may connect to the CMS.', 'cards' => [
                $this->card('AI models', 'Models and keys for the website chat, the bot and admin tools; backups when one fails.', 'admin.ai-models.index',
                    function () {
                        $active = AiModel::where('is_active', true)->count();

                        return [$active > 0 ? $active.' active' : 'Default model', true];
                    }),
                $this->card('MCP server', 'Lets Claude read the CMS: access token, tools, rate limit.', 'admin.mcp.edit',
                    fn () => $onOff((bool) McpSetting::current()->enabled)),
            ]],
            ['title' => 'Sales and documents', 'text' => 'Prices from 1C, invoices, payments and reports.', 'cards' => [
                $this->card('Product catalog source', 'How prices and stock arrive from 1C (push or pull) and how fresh they are.', 'admin.catalog.index', function () {
                    $s = CatalogSetting::current();

                    return [ucfirst((string) ($s->source ?: 'push')).($s->isFresh() ? ' · fresh' : ' · not fresh'), $s->isFresh()];
                }, ['list' => 'prices']),
                $this->card('Invoice parser', 'Which group is read, who may send invoices, where the results go, daily limit.', 'admin.invoice-parser.edit',
                    fn () => $onOff((bool) InvoiceParserSetting::current()->enabled)),
                $this->card('UzQR', 'Connection to UzQR, the comment under the code, icons, amount limits.', 'admin.uzqr-settings.edit',
                    function () {
                        if (! UzqrSetting::current()->enabled) {
                            return ['Off', false];
                        }

                        return app(UzqrClient::class)->missing() === [] ? ['On', true] : ['Not working yet', false];
                    }),
                $this->card('Sales report', 'Weekly and daily reports: switches, language, chats counted, notes for the AI.', 'admin.sales-report.index',
                    function () {
                        $s = SalesReportSetting::current();
                        $on = array_keys(array_filter(['weekly' => $s->enabled, 'daily' => $s->daily_enabled]));

                        return $on === [] ? ['Off', false] : ['On: '.implode(', ', $on), true];
                    }),
            ]],
            ['title' => 'System', 'text' => 'Background work.', 'cards' => [
                $this->card('Scheduled tasks', 'Every background task, its last run and "Run now".', 'admin.scheduled-tasks.index',
                    function () {
                        $failed = ScheduledTasks::failedCount();

                        return $failed > 0 ? [$failed.' failed', false] : ['All fine', true];
                    }),
            ]],
        ];
    }

    /** A card never breaks the page: a state that cannot be read (a table not migrated yet) is simply not shown. */
    private function card(string $title, string $text, string $route, ?callable $state = null, array $params = []): array
    {
        $label = null;
        $good = true;
        try {
            if ($state !== null) {
                [$label, $good] = $state();
            }
        } catch (Throwable) {
            $label = null;
        }

        return ['title' => $title, 'text' => $text, 'url' => route($route, $params), 'state' => $label, 'good' => $good];
    }
}
