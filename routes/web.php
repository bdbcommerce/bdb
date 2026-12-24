<?php

use App\Http\Controllers\Admin\AiEmployeeController;
use App\Http\Controllers\Admin\AiInstructionController;
use App\Http\Controllers\Admin\AiModelController;
use App\Http\Controllers\Admin\AiShadowDraftController;
use App\Http\Controllers\Admin\AiTeamController;
use App\Http\Controllers\Admin\AiTestCaseController;
use App\Http\Controllers\Admin\AiTraceController;
use App\Http\Controllers\Admin\AnalyticsController;
use App\Http\Controllers\Admin\ArticleCategoryController;
use App\Http\Controllers\Admin\ArticleController;
use App\Http\Controllers\Admin\AuthController;
use App\Http\Controllers\Admin\AwaitingReplyController;
use App\Http\Controllers\Admin\BannerController;
use App\Http\Controllers\Admin\BrandController;
use App\Http\Controllers\Admin\CatalogController;
use App\Http\Controllers\Admin\ChatConversationController;
use App\Http\Controllers\Admin\ChatLeadController;
use App\Http\Controllers\Admin\ClientController;
use App\Http\Controllers\Admin\ClientPersonController;
use App\Http\Controllers\Admin\ClientReminderController;
use App\Http\Controllers\Admin\ClientRequestController;
use App\Http\Controllers\Admin\ColorThemeController;
use App\Http\Controllers\Admin\CompanyController;
use App\Http\Controllers\Admin\CompanyInfoController;
use App\Http\Controllers\Admin\CustomerController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\ExpertQuestionController;
use App\Http\Controllers\Admin\IndustryController;
use App\Http\Controllers\Admin\InvoiceMessageController;
use App\Http\Controllers\Admin\InvoiceParserSettingController;
use App\Http\Controllers\Admin\JobApplicationController;
use App\Http\Controllers\Admin\KnowledgeEntryController;
use App\Http\Controllers\Admin\McpSettingController;
use App\Http\Controllers\Admin\OrderController;
use App\Http\Controllers\Admin\ProductController;
use App\Http\Controllers\Admin\SalesAssistantController;
use App\Http\Controllers\Admin\SalesKnowledgeController;
use App\Http\Controllers\Admin\SalesReportController;
use App\Http\Controllers\Admin\ScheduledTaskController;
use App\Http\Controllers\Admin\SeoSettingController;
use App\Http\Controllers\Admin\SettingsController;
use App\Http\Controllers\Admin\TelegramGroupController;
use App\Http\Controllers\Admin\TelegramSettingsController;
use App\Http\Controllers\Admin\TelegramUserController;
use App\Http\Controllers\Admin\UploadController;
use App\Http\Controllers\Admin\UzqrInvoiceController;
use App\Http\Controllers\Admin\UzqrSettingController;
use App\Http\Controllers\Admin\VacancyController;
use App\Http\Controllers\CatalogPushController;
use App\Http\Controllers\McpController;
use App\Http\Controllers\Site\AboutController;
use App\Http\Controllers\Site\BrandLinkController;
use App\Http\Controllers\Site\BrandsController;
use App\Http\Controllers\Site\CareersController;
use App\Http\Controllers\Site\ChatController;
use App\Http\Controllers\Site\ContactController;
use App\Http\Controllers\Site\FaqController;
use App\Http\Controllers\Site\HomeController;
use App\Http\Controllers\Site\IndustriesController;
use App\Http\Controllers\Site\NewsController;
use App\Http\Controllers\Site\SeoController;
use App\Http\Controllers\TelegramWebhookController;
use App\Http\Middleware\AdminMiddleware;
use App\Http\Middleware\CacheHomePage;
use App\Http\Middleware\SetLocale;
use App\Http\Middleware\TrackPageView;
use Illuminate\Support\Facades\Route;

// AI chat assistant
Route::post('/chat/message', [ChatController::class, 'message'])->middleware('throttle:chat-message')->name('chat.message');
Route::post('/chat/lead', [ChatController::class, 'lead'])->middleware('throttle:chat-lead')->name('chat.lead');

// Telegram bot (same assistant), secured by the X-Telegram-Bot-Api-Secret-Token header
Route::post('/telegram/webhook', TelegramWebhookController::class)->name('telegram.webhook');

// Files for search engines and AI assistants (generated; public/robots.txt and sitemap.xml must not exist)
Route::middleware(TrackPageView::class)->group(function () { // crawler visits count in Site analytics
    Route::get('/robots.txt', [SeoController::class, 'robots'])->name('seo.robots');
    Route::get('/sitemap.xml', [SeoController::class, 'sitemap'])->name('seo.sitemap');
    Route::get('/llms.txt', [SeoController::class, 'llms'])->name('seo.llms');
});
Route::get('/{key}.txt', [SeoController::class, 'indexNowKey'])->where('key', '[a-z0-9]{8,64}')->name('seo.indexnow-key');

// MCP server for Claude and other AI clients (Admin → AI Assistant → MCP server; CSRF-exempt, own auth)
Route::match(['get', 'post', 'delete'], '/mcp', McpController::class)->name('mcp');

// Product catalog pushed by 1C (Bearer token, push mode; CSRF-exempt). docs/1c-catalog-http-service.md
Route::post('/api/catalog', CatalogPushController::class)->middleware('throttle:catalog-push')->name('api.catalog');

// Outbound brand links (website / shop): counted for Site analytics, then redirected
Route::get('/go/brand/{brand}/{target}', BrandLinkController::class)->where('target', 'website|shop')
    ->middleware('throttle:brand-links')->name('go.brand');

// Root redirect to default locale
Route::get('/', fn () => redirect('/uz'));

// Public site
Route::prefix('{locale}')
    ->where(['locale' => 'uz|ru|en'])
    ->middleware([SetLocale::class, TrackPageView::class])
    ->name('site.')
    ->group(function () {
        Route::get('/', HomeController::class)->middleware(CacheHomePage::class)->name('home');
        Route::get('/about', AboutController::class)->name('about');
        Route::get('/brands', BrandsController::class)->name('brands');
        Route::get('/industries', IndustriesController::class)->name('industries');
        // Customer names are not public: the old Customers page sends visitors to Industries (counts only).
        Route::get('/customers', fn (string $locale) => redirect()->route('site.industries', $locale, 301))->name('customers');
        Route::get('/contact', ContactController::class)->name('contact');
        Route::get('/faq', FaqController::class)->name('faq');
        Route::get('/careers', [CareersController::class, 'index'])->name('careers');
        Route::post('/careers', [CareersController::class, 'apply'])->middleware('throttle:careers')->name('careers.apply');
        Route::get('/news', [NewsController::class, 'index'])->name('news');
        Route::get('/news/{categorySlug}', [NewsController::class, 'category'])->name('news.category');
        Route::get('/news/{categorySlug}/{slug}', [NewsController::class, 'show'])->name('news.show');
    });

// Admin auth
Route::prefix('admin')->name('admin.')->group(function () {
    Route::get('login', [AuthController::class, 'showLogin'])->name('login');
    Route::post('login', [AuthController::class, 'login'])->name('login.post');
    Route::post('logout', [AuthController::class, 'logout'])->name('logout');

    Route::middleware(AdminMiddleware::class)->group(function () {
        Route::get('/', [DashboardController::class, 'index'])->name('dashboard');

        Route::get('company-info', [CompanyInfoController::class, 'edit'])->name('company-info.edit');
        Route::put('company-info', [CompanyInfoController::class, 'update'])->name('company-info.update');
        Route::post('company-info/sitemap', [CompanyInfoController::class, 'generateSitemap'])->name('company-info.sitemap');

        Route::post('upload/image', [UploadController::class, 'image'])->name('upload.image');

        Route::resource('banners', BannerController::class)->except(['show']);

        Route::get('catalog', [CatalogController::class, 'index'])->name('catalog.index');
        Route::put('catalog', [CatalogController::class, 'update'])->name('catalog.update');
        Route::post('catalog/token', [CatalogController::class, 'token'])->middleware('throttle:10,1')->name('catalog.token');
        Route::post('catalog/pull', [CatalogController::class, 'pull'])->middleware('throttle:10,1')->name('catalog.pull');

        Route::get('mcp', [McpSettingController::class, 'edit'])->name('mcp.edit');
        Route::put('mcp', [McpSettingController::class, 'update'])->name('mcp.update');
        Route::post('mcp/token', [McpSettingController::class, 'token'])->middleware('throttle:10,1')->name('mcp.token');
        Route::get('analytics', AnalyticsController::class)->name('analytics');
        Route::get('settings', [SettingsController::class, 'index'])->name('settings.index');
        Route::get('scheduled-tasks', [ScheduledTaskController::class, 'index'])->name('scheduled-tasks.index');
        Route::post('scheduled-tasks/{task}/run', [ScheduledTaskController::class, 'run'])->middleware('throttle:10,1')->where('task', '[a-z-]+')->name('scheduled-tasks.run');
        Route::get('seo', [SeoSettingController::class, 'edit'])->name('seo.edit');
        Route::put('seo', [SeoSettingController::class, 'update'])->name('seo.update');
        Route::post('seo/indexnow', [SeoSettingController::class, 'submitAll'])->middleware('throttle:5,1')->name('seo.indexnow');
        Route::post('seo/refresh', [SeoSettingController::class, 'refresh'])->name('seo.refresh');
        Route::post('color-themes/{color_theme}/activate', [ColorThemeController::class, 'activate'])->name('color-themes.activate');
        Route::resource('color-themes', ColorThemeController::class)->except(['show']);
        Route::resource('brands', BrandController::class)->except(['show']);
        Route::resource('industries', IndustryController::class)->except(['show']);
        Route::resource('customers', CustomerController::class)->except(['show']);

        // Careers: vacancies on the public page and the CVs sent from it
        Route::resource('vacancies', VacancyController::class)->except(['show']);
        Route::get('job-applications/{jobApplication}/cv', [JobApplicationController::class, 'download'])->name('job-applications.cv');
        Route::resource('job-applications', JobApplicationController::class)->only(['index', 'show', 'update', 'destroy']);

        // Invoice parser: the bot reads invoice photos with Claude and posts a summary
        Route::get('invoice-parser/settings', [InvoiceParserSettingController::class, 'edit'])->name('invoice-parser.edit');
        Route::put('invoice-parser/settings', [InvoiceParserSettingController::class, 'update'])->name('invoice-parser.update');
        Route::post('invoice-parser/test', [InvoiceParserSettingController::class, 'test'])->middleware('throttle:5,1')->name('invoice-parser.test');
        Route::get('invoice-messages/{invoiceMessage}/image', [InvoiceMessageController::class, 'image'])->name('invoice-messages.image');
        Route::post('invoice-messages/{invoiceMessage}/retry', [InvoiceMessageController::class, 'retry'])->middleware('throttle:20,1')->name('invoice-messages.retry');
        Route::resource('invoice-messages', InvoiceMessageController::class)->only(['index', 'show', 'destroy']);

        Route::resource('knowledge', KnowledgeEntryController::class)->except(['show']);
        // AI settings: models per task, tried by priority
        Route::resource('ai-models', AiModelController::class)->except(['show']);
        Route::post('ai-models/{aiModel}/test', [AiModelController::class, 'test'])->middleware('throttle:20,1')->name('ai-models.test');
        Route::post('ai-models/{aiModel}/resume', [AiModelController::class, 'resume'])->name('ai-models.resume');

        Route::get('ai-instructions/prompt', [AiInstructionController::class, 'prompt'])->name('ai-instructions.prompt');
        Route::post('ai-instructions/main/reset', [AiInstructionController::class, 'reset'])->name('ai-instructions.reset');
        Route::resource('ai-instructions', AiInstructionController::class)->except(['show']);

        // Client requests: customer questions grouped by AI topic, answered with knowledge entries
        Route::get('client-requests', [ClientRequestController::class, 'index'])->name('client-requests.index');
        Route::get('client-requests/{clientRequest}', [ClientRequestController::class, 'show'])->name('client-requests.show');
        Route::post('client-requests/{clientRequest}/link', [ClientRequestController::class, 'link'])->name('client-requests.link');
        Route::post('client-requests/{clientRequest}/dismiss', [ClientRequestController::class, 'dismiss'])->name('client-requests.dismiss');
        Route::post('client-requests/{clientRequest}/notify', [ClientRequestController::class, 'notify'])->middleware('throttle:10,1')->name('client-requests.notify');
        Route::resource('chat-leads', ChatLeadController::class)->only(['index', 'update', 'destroy']);
        Route::resource('chat-conversations', ChatConversationController::class)->only(['index', 'show', 'destroy']);
        Route::post('chat-conversations/{chatConversation}/reply', [ChatConversationController::class, 'reply'])->middleware('throttle:30,1')->name('chat-conversations.reply');
        Route::post('chat-conversations/{chatConversation}/suggest', [ChatConversationController::class, 'suggest'])->middleware('throttle:20,1')->name('chat-conversations.suggest');

        Route::put('telegram-users/{telegram_user}/assign', [TelegramUserController::class, 'assign'])->name('telegram-users.assign');
        Route::put('telegram-users/{telegram_user}/responsibilities', [TelegramUserController::class, 'responsibilities'])->name('telegram-users.responsibilities');
        Route::post('telegram-users/{telegram_user}/conclusions', [TelegramUserController::class, 'conclusions'])->middleware('throttle:employee-conclusions')->name('telegram-users.conclusions');
        Route::resource('telegram-users', TelegramUserController::class)->only(['index', 'show', 'update']);
        Route::get('awaiting-replies', [AwaitingReplyController::class, 'index'])->name('awaiting-replies.index');
        Route::get('telegram-chats', [ChatConversationController::class, 'index'])->name('telegram-chats.index');
        Route::get('telegram-groups', [TelegramGroupController::class, 'index'])->name('telegram-groups.index');
        Route::get('telegram-groups/{telegramGroup}', [TelegramGroupController::class, 'show'])->name('telegram-groups.show');
        Route::put('telegram-groups/kind', [TelegramGroupController::class, 'kinds'])->name('telegram-groups.kinds');
        Route::put('telegram-groups/{telegramGroup}/kind', [TelegramGroupController::class, 'kind'])->name('telegram-groups.kind');
        Route::put('telegram-groups/{telegramGroup}/recording', [TelegramGroupController::class, 'recording'])->name('telegram-groups.recording');
        Route::put('telegram-groups/{telegramGroup}/invoices', [TelegramGroupController::class, 'invoices'])->name('telegram-groups.invoices');
        Route::put('telegram-groups/{telegramGroup}/role', [TelegramGroupController::class, 'role'])->name('telegram-groups.role');
        Route::post('telegram-groups/{telegramGroup}/companies', [TelegramGroupController::class, 'link'])->middleware('throttle:30,1')->name('telegram-groups.link');
        Route::post('telegram-groups/{telegramGroup}/leave', [TelegramGroupController::class, 'leave'])->middleware('throttle:5,1')->name('telegram-groups.leave');
        Route::post('chat-conversations/{chatConversation}/handled', [AwaitingReplyController::class, 'handled'])->name('chat-conversations.handled');
        // AI Sales & Support Team: AI employees (real) and the training / client pages (mock-up, sample data).
        Route::resource('ai-employees', AiEmployeeController::class)->except('show');
        Route::post('ai-employees/{aiEmployee}/draft', [AiEmployeeController::class, 'saveDraft'])->name('ai-employees.draft');
        Route::post('ai-employees/{aiEmployee}/publish', [AiEmployeeController::class, 'publish'])->name('ai-employees.publish');
        Route::post('ai-employees/{aiEmployee}/versions/{prompt}/copy', [AiEmployeeController::class, 'copyToDraft'])->name('ai-employees.copy');
        Route::put('ai-team/platform-rules', [AiEmployeeController::class, 'updateRules'])->name('ai-team.rules');
        Route::get('ai-team/sandbox', [AiTraceController::class, 'sandbox'])->name('ai-team.sandbox');
        Route::post('ai-team/sandbox', [AiTraceController::class, 'start'])->name('ai-team.sandbox.start');
        Route::post('ai-team/sandbox/{chat}/message', [AiTraceController::class, 'message'])->middleware('throttle:10,1')->name('ai-team.sandbox.message');
        Route::resource('ai-test-cases', AiTestCaseController::class)->except('show');
        // Companies: by INN (our base → 1C → registry), linked contacts / groups, usually orders and sales plan.
        Route::post('clients/lookup', [CompanyController::class, 'lookup'])->middleware('throttle:30,1')->name('companies.lookup');
        Route::post('clients/import-companies', [CompanyController::class, 'importCompanies'])->middleware('throttle:5,1')->name('companies.import');
        Route::post('clients/import-items', [CompanyController::class, 'importItems'])->middleware('throttle:5,1')->name('companies.import-items');
        // The same loads for the progress window: start = ask 1C for the list, step = save the next rows.
        Route::post('clients/import/{what}/start', [CompanyController::class, 'importStart'])->whereIn('what', ['items', 'companies'])->middleware('throttle:onec-import-start')->name('companies.import-start');
        Route::post('clients/import/{what}/step', [CompanyController::class, 'importStep'])->whereIn('what', ['items', 'companies'])->middleware('throttle:onec-import-step')->name('companies.import-step');
        Route::post('clients/{client}/create-in-1c', [CompanyController::class, 'createInOneC'])->middleware('throttle:10,1')->name('companies.create-in-1c');
        Route::post('clients/{client}/refresh', [CompanyController::class, 'refresh'])->middleware('throttle:30,1')->name('companies.refresh');
        Route::post('clients/{client}/purchases', [CompanyController::class, 'purchases'])->middleware('throttle:10,1')->name('companies.purchases');
        Route::post('clients/{client}/links', [CompanyController::class, 'link'])->name('companies.link');
        Route::post('telegram-users/{telegramUser}/companies', [CompanyController::class, 'linkContact'])->middleware('throttle:30,1')->name('companies.link-contact');
        Route::post('telegram-users/{telegramUser}/onec-client', [CompanyController::class, 'createPrivateInOneC'])->middleware('throttle:10,1')->name('companies.onec-client');
        Route::post('company-links/{link}/confirm', [CompanyController::class, 'confirmLink'])->name('companies.confirm-link');
        Route::delete('company-links/{link}', [CompanyController::class, 'unlink'])->name('companies.unlink');
        Route::post('clients/{client}/items', [CompanyController::class, 'addItem'])->name('companies.add-item');
        Route::post('company-items/{item}/move', [CompanyController::class, 'moveItem'])->name('companies.move-item');
        Route::delete('company-items/{item}', [CompanyController::class, 'removeItem'])->name('companies.remove-item');
        Route::get('orders/{order}', [OrderController::class, 'show'])->name('orders.show');
        // Products: the items loaded from 1C and what the AI team needs to know about each (typed by staff or drafted by the AI).
        Route::get('products', [ProductController::class, 'index'])->name('products.index');
        Route::post('products/ai-fill', [ProductController::class, 'aiFillBatch'])->middleware('throttle:products-ai-batch')->name('products.ai-fill-batch');
        Route::get('products/{product}/edit', [ProductController::class, 'edit'])->name('products.edit');
        Route::put('products/{product}', [ProductController::class, 'update'])->name('products.update');
        Route::post('products/{product}/ai-fill', [ProductController::class, 'aiFill'])->middleware('throttle:products-ai')->name('products.ai-fill');
        Route::resource('clients', ClientController::class);
        Route::resource('client-people', ClientPersonController::class)->except(['index', 'show'])->parameters(['client-people' => 'clientPerson']);
        Route::post('client-people/{clientPerson}/move', [ClientPersonController::class, 'move'])->name('client-people.move');
        Route::post('ai-employees/{aiEmployee}/tests/{which}', [AiTestCaseController::class, 'run'])->whereIn('which', ['draft', 'published'])->middleware('throttle:10,1')->name('ai-employees.tests');
        Route::get('ai-test-runs/{run}', [AiTestCaseController::class, 'showRun'])->name('ai-test-runs.show');
        Route::get('ai-team/shadow', [AiShadowDraftController::class, 'index'])->name('ai-team.shadow');
        Route::post('ai-team/shadow/{draft}/send', [AiShadowDraftController::class, 'send'])->middleware('throttle:30,1')->name('ai-team.shadow.send');
        Route::post('ai-team/shadow/{draft}/discard', [AiShadowDraftController::class, 'discard'])->name('ai-team.shadow.discard');
        Route::get('ai-team/reminders', [ClientReminderController::class, 'index'])->name('client-reminders.index');
        Route::post('ai-team/reminders', [ClientReminderController::class, 'store'])->name('client-reminders.store');
        Route::put('ai-team/reminders/{reminder}', [ClientReminderController::class, 'update'])->name('client-reminders.update');
        Route::post('ai-team/reminders/{reminder}/cancel', [ClientReminderController::class, 'cancel'])->name('client-reminders.cancel');
        Route::get('ai-team/expert-questions', [ExpertQuestionController::class, 'index'])->name('expert-questions.index');
        Route::put('ai-team/expert-questions/{question}/approve', [ExpertQuestionController::class, 'approve'])->name('expert-questions.approve');
        Route::post('ai-team/expert-questions/{question}/cancel', [ExpertQuestionController::class, 'cancel'])->name('expert-questions.cancel');
        Route::get('ai-team/traces', [AiTraceController::class, 'index'])->name('ai-team.traces');
        Route::put('ai-team/traces/dev-mode', [AiTraceController::class, 'devMode'])->name('ai-team.dev-mode');
        Route::get('ai-team/traces/{trace}', [AiTraceController::class, 'show'])->name('ai-team.trace');
        Route::get('ai-team/{page}', [AiTeamController::class, 'show'])->whereIn('page', AiTeamController::PAGES)->name('ai-team.show');
        Route::get('sales-assistant', [SalesAssistantController::class, 'edit'])->name('sales-assistant.edit');
        Route::put('sales-assistant', [SalesAssistantController::class, 'update'])->name('sales-assistant.update');
        Route::get('sales-assistant/prompt', [SalesAssistantController::class, 'prompt'])->name('sales-assistant.prompt');
        Route::put('sales-assistant/prompt', [SalesAssistantController::class, 'updatePrompt'])->name('sales-assistant.prompt.update');
        Route::resource('sales-knowledge', SalesKnowledgeController::class)->except('show')->parameters(['sales-knowledge' => 'salesKnowledge']);
        Route::get('uzqr/settings', [UzqrSettingController::class, 'edit'])->name('uzqr-settings.edit');
        Route::put('uzqr/settings', [UzqrSettingController::class, 'update'])->middleware('throttle:20,1')->name('uzqr-settings.update');
        Route::get('uzqr/settings/preview', [UzqrSettingController::class, 'preview'])->middleware('throttle:60,1')->name('uzqr-settings.preview');
        Route::get('uzqr/settings/icons/{icon}', [UzqrSettingController::class, 'icon'])->where('icon', '[a-z0-9]{1,20}')->name('uzqr-settings.icon');
        Route::get('uzqr', [UzqrInvoiceController::class, 'index'])->name('uzqr.index');
        Route::post('uzqr/test', [UzqrInvoiceController::class, 'test'])->middleware('throttle:6,1')->name('uzqr.test');
        Route::post('uzqr/{uzqrInvoice}/check', [UzqrInvoiceController::class, 'check'])->middleware('throttle:30,1')->name('uzqr.check');
        Route::post('uzqr/{uzqrInvoice}/cancel', [UzqrInvoiceController::class, 'cancel'])->middleware('throttle:30,1')->name('uzqr.cancel');
        Route::put('uzqr/{uzqrInvoice}/receipt', [UzqrInvoiceController::class, 'receipt'])->middleware('throttle:30,1')->name('uzqr.receipt');
        Route::get('sales-report', [SalesReportController::class, 'index'])->name('sales-report.index');
        Route::put('sales-report', [SalesReportController::class, 'update'])->name('sales-report.update');
        Route::post('sales-report/run', [SalesReportController::class, 'run'])->middleware('throttle:5,1')->name('sales-report.run');
        Route::get('sales-report/{salesReport}', [SalesReportController::class, 'show'])->name('sales-report.show');
        Route::get('telegram', [TelegramSettingsController::class, 'edit'])->name('telegram.edit');
        Route::get('telegram/media/{fileId}', [ChatConversationController::class, 'media'])->where('fileId', '[A-Za-z0-9_-]{10,255}')->name('telegram.media');
        Route::post('telegram/connect', [TelegramSettingsController::class, 'connect'])->name('telegram.connect');
        Route::post('telegram/disconnect', [TelegramSettingsController::class, 'disconnect'])->name('telegram.disconnect');
        Route::post('telegram/test', [TelegramSettingsController::class, 'test'])->name('telegram.test');

        // article-categories: store/update handled by Livewire component
        Route::resource('article-categories', ArticleCategoryController::class)->only(['index', 'create', 'edit', 'destroy']);

        // articles: store/update handled by Livewire component
        Route::resource('articles', ArticleController::class)->only(['index', 'create', 'edit', 'destroy']);
    });
});

// Local only: one-time sign-in link (routes/dev.php is not committed).
if (app()->isLocal() && is_file(__DIR__.'/dev.php')) {
    require __DIR__.'/dev.php';
}
