<?php

namespace Tests\Feature;

use App\Http\Middleware\AdminMiddleware;
use App\Models\TelegramChat;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Security review of the bulk "set type of selected groups" action (admin.telegram-groups.kinds).
 * A typed group gets its voice notes transcribed by a paid service, so this is a spend switch.
 */
class SecurityGroupBulkKindTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        Http::preventStrayRequests();
    }

    private function admin(): User
    {
        return User::factory()->create(['is_admin' => true]);
    }

    private function group(string $chatId, string $type = 'supergroup', array $more = []): TelegramChat
    {
        return TelegramChat::create($more + ['chat_id' => $chatId, 'type' => $type, 'title' => 'G '.$chatId]);
    }

    public function test_the_route_is_admin_only_and_not_csrf_exempt(): void
    {
        $g = $this->group('-1001');
        $url = route('admin.telegram-groups.kinds');

        $this->put($url, ['groups' => [$g->id], 'group_type' => 'client'])->assertRedirect(route('admin.login'));
        $this->actingAs(User::factory()->create(['is_admin' => false]))->put($url, ['groups' => [$g->id], 'group_type' => 'client']);
        $this->assertNull($g->refresh()->group_type);

        $route = Route::getRoutes()->getByName('admin.telegram-groups.kinds');
        $this->assertSame(['PUT'], $route->methods());
        $this->assertContains('web', $route->gatherMiddleware());
        $this->assertContains(AdminMiddleware::class, $route->gatherMiddleware());
        // Not one of the CSRF-exempt paths (chat/*, telegram/webhook, mcp, api/catalog).
        $this->assertSame('admin/telegram-groups/kind', $route->uri());

        // A GET on the same path is the "show" route with an unknown id, never the action.
        $this->actingAs($this->admin())->get('/admin/telegram-groups/kind?groups[]='.$g->id.'&group_type=client')->assertNotFound();
        $this->assertNull($g->refresh()->group_type);
    }

    public function test_odd_shapes_are_refused_and_change_nothing(): void
    {
        $g = $this->group('-1001');
        $admin = $this->admin();
        $url = route('admin.telegram-groups.kinds');

        $bad = [
            'a string' => 'all',
            'a number' => $g->id,
            'empty list' => [],
            'nested list' => [[$g->id]],
            'nested map' => [['id' => $g->id]],
            'text id' => ['abc'],
            'sql text' => [$g->id.' OR 1=1'],
            'float' => [$g->id.'.5'],
            'exponent' => ['1e0'],
            'huge' => ['99999999999999999999999999'],
            'duplicate' => [$g->id, $g->id],
            'empty entry' => [$g->id, ''],
            'more than 50' => range(1, 51),
        ];
        foreach ($bad as $name => $groups) {
            $this->actingAs($admin)->from(route('admin.telegram-groups.index'))
                ->put($url, ['groups' => $groups, 'group_type' => 'client'])
                ->assertRedirect(route('admin.telegram-groups.index'))->assertSessionHas('errors');
            $this->assertNull($g->refresh()->group_type, $name);
            $this->app['session']->flush();
        }

        // The same as JSON (typed values): nulls, objects and nested lists type nothing.
        foreach ([[null], [['x' => 1]], [$g->id, [$g->id]]] as $groups) {
            $this->actingAs($admin)->putJson($url, ['groups' => $groups, 'group_type' => 'client'])->assertSessionHas('errors');
            $this->assertNull($g->refresh()->group_type);
            $this->app['session']->flush();
        }

        // The type itself: only the known words, never an array.
        foreach (['bogus', ['client'], '', 'CLIENT ', '<script>'] as $type) {
            $this->actingAs($admin)->put($url, ['groups' => [$g->id], 'group_type' => $type])->assertSessionHasErrors('group_type');
            $this->assertNull($g->refresh()->group_type);
        }
    }

    public function test_only_the_ticked_groups_change_and_private_chats_never(): void
    {
        $a = $this->group('-1001');
        $b = $this->group('-1002', 'group');
        $private = $this->group('555', 'private');
        $admin = $this->admin();

        $this->actingAs($admin)->put(route('admin.telegram-groups.kinds'), ['groups' => [$a->id, $private->id, 987654], 'group_type' => 'client'])
            ->assertSessionHas('success', '1 group is now: client group.');
        $this->assertSame(['client', null, null], [$a->refresh()->group_type, $b->refresh()->group_type, $private->refresh()->group_type]);
    }

    public function test_extra_fields_cannot_change_other_columns(): void
    {
        $g = $this->group('-1001', 'supergroup', ['is_recorded' => false, 'bot_status' => 'left']);

        $this->actingAs($this->admin())->put(route('admin.telegram-groups.kinds'), [
            'groups' => [$g->id], 'group_type' => 'internal',
            'is_recorded' => 1, 'bot_status' => 'administrator', 'type' => 'private', 'chat_id' => '-999', 'title' => 'Renamed',
        ])->assertSessionHas('success');

        $g->refresh();
        $this->assertSame(['internal', false, 'left', 'supergroup', '-1001', 'G -1001'], [$g->group_type, $g->is_recorded, $g->bot_status, $g->type, $g->chat_id, $g->title]);
    }

    public function test_group_titles_are_escaped_in_the_list_and_the_flash_holds_no_input(): void
    {
        $title = '"><script>alert(1)</script><img src=x onerror=alert(2)>';
        $g = $this->group('-1001', 'supergroup', ['title' => $title, 'username' => '"><b>u']);
        $admin = $this->admin();

        $html = $this->actingAs($admin)->get(route('admin.telegram-groups.index'))->assertOk()->getContent();
        $this->assertStringNotContainsString('<script>alert(1)', $html);
        $this->assertStringNotContainsString('<img src=x', $html);
        $this->assertStringNotContainsString('"><b>u', $html);
        $this->assertStringContainsString('Select '.e($title), $html);
        // The checkbox carries the row id, nothing a group member controls.
        $this->assertStringContainsString('name="groups[]" value="'.$g->id.'"', $html);

        $this->actingAs($admin)->put(route('admin.telegram-groups.kinds'), ['groups' => [$g->id], 'group_type' => 'partner'])
            ->assertSessionHas('success', '1 group is now: partner group.');
    }

    /** Informational: a channel can be typed (as with the single action), but channel posts are never recorded or transcribed. */
    public function test_a_channel_can_be_typed_by_the_bulk_action(): void
    {
        $channel = $this->group('-100777', 'channel');

        $this->actingAs($this->admin())->put(route('admin.telegram-groups.kinds'), ['groups' => [$channel->id], 'group_type' => 'client'])
            ->assertSessionHas('success', '1 group is now: client group.');
        $this->assertSame('client', $channel->refresh()->group_type);
    }
}
