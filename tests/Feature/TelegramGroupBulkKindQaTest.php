<?php

namespace Tests\Feature;

use App\Models\TelegramChat;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** QA: the tick boxes on Conversations → Telegram groups and the "set type of selected" form. */
class TelegramGroupBulkKindQaTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['is_admin' => true]);
    }

    private function group(int $i, array $extra = []): TelegramChat
    {
        return TelegramChat::create($extra + ['chat_id' => '-200'.$i, 'type' => 'supergroup', 'title' => 'Korzinka '.$i, 'last_seen_at' => now()->subMinutes($i)]);
    }

    public function test_the_list_with_no_groups_and_with_one(): void
    {
        $admin = $this->admin();

        // No groups: no bulk form and no tick boxes (a box without its form would do nothing).
        $this->actingAs($admin)->get(route('admin.telegram-groups.index'))->assertOk()
            ->assertSee('No groups yet')->assertDontSee('id="bulk-kind"', false)->assertDontSee('name="groups[]"', false);
        $this->actingAs($admin)->get(route('admin.telegram-groups.index', ['q' => 'nothing', 'kind' => 'client']))->assertOk()
            ->assertSee('No groups match your search')->assertDontSee('id="bulk-kind"', false);

        $group = $this->group(1, ['title' => 'Ўзбек <b>"гуруҳ"</b>']);
        $html = $this->actingAs($admin)->get(route('admin.telegram-groups.index'))->assertOk()->getContent();

        $this->assertSame(1, substr_count($html, 'name="groups[]"'));
        $this->assertSame(1, substr_count($html, 'id="bulk-kind"'));
        $this->assertStringContainsString('<input type="checkbox" form="bulk-kind" name="groups[]" value="'.$group->id.'"', $html);
        $this->assertStringContainsString('Select Ўзбек &lt;b&gt;&quot;гуруҳ&quot;&lt;/b&gt;</span>', $html);
        $this->assertStringNotContainsString('<b>"гуруҳ"', $html);
        // The tick box is beside the row link, never inside it; the link still opens the group page.
        preg_match_all('/<a href="'.preg_quote(route('admin.telegram-groups.show', $group), '/').'".*?<\/a>/s', $html, $links);
        $this->assertCount(1, $links[0]);
        $this->assertStringNotContainsString('<input', $links[0][0]);
        $this->actingAs($admin)->get(route('admin.telegram-groups.show', $group))->assertOk();
    }

    public function test_apply_returns_to_the_same_filtered_page(): void
    {
        foreach (range(1, 60) as $i) {
            $this->group($i, ['group_type' => 'client']);
        }
        $admin = $this->admin();
        $page = route('admin.telegram-groups.index', ['kind' => 'client', 'q' => 'Korzinka', 'page' => 2]);
        $ids = TelegramChat::where('chat_id', '-20055')->pluck('id')->all();

        $this->actingAs($admin)->from($page)->put(route('admin.telegram-groups.kinds'), ['groups' => $ids, 'group_type' => 'partner'])
            ->assertRedirect($page)->assertSessionHas('success', '1 group is now: partner group.');
        $this->actingAs($admin)->from($page)->followingRedirects()->put(route('admin.telegram-groups.kinds'), ['groups' => $ids, 'group_type' => 'client'])
            ->assertOk()->assertSee('1 group is now: client group.')->assertSee('Korzinka 55')->assertDontSee('Korzinka 50<', false);
    }

    public function test_errors_are_shown_on_the_list(): void
    {
        $group = $this->group(1);
        $admin = $this->admin();
        $page = route('admin.telegram-groups.index', ['kind' => 'none']);

        $this->actingAs($admin)->from($page)->followingRedirects()->put(route('admin.telegram-groups.kinds'), ['group_type' => 'internal'])
            ->assertOk()->assertSee('Tick at least one group first.');
        $this->actingAs($admin)->from($page)->followingRedirects()->put(route('admin.telegram-groups.kinds'), ['groups' => [$group->id]])
            ->assertOk()->assertSee('Choose a type.');
        $this->assertNull($group->refresh()->group_type);
    }

    public function test_odd_input_changes_nothing(): void
    {
        $groups = collect(range(1, 51))->map(fn ($i) => $this->group($i));
        $private = TelegramChat::create(['chat_id' => '555', 'type' => 'private', 'title' => 'Someone']);
        $channel = TelegramChat::create(['chat_id' => '-100777', 'type' => 'channel', 'title' => 'News']);
        $admin = $this->admin();
        $put = fn (array $data) => $this->actingAs($admin)->put(route('admin.telegram-groups.kinds'), $data);

        $put(['groups' => $groups->pluck('id')->all(), 'group_type' => 'client'])->assertSessionHasErrors('groups');
        $put(['groups' => 'all', 'group_type' => 'client'])->assertSessionHasErrors('groups');
        $put(['groups' => [], 'group_type' => 'client'])->assertSessionHasErrors('groups');
        $put(['groups' => ['1 OR 1=1'], 'group_type' => 'client'])->assertSessionHasErrors('groups.0');
        $put(['groups' => [[$groups[0]->id]], 'group_type' => 'client'])->assertSessionHasErrors('groups.0');
        $put(['groups' => [$groups[0]->id, $groups[0]->id], 'group_type' => 'client'])->assertSessionHasErrors('groups.0');
        $put(['groups' => [$groups[0]->id], 'group_type' => ['client']])->assertSessionHasErrors('group_type');
        $put(['groups' => [$groups[0]->id], 'group_type' => 'CLIENT'])->assertSessionHasErrors('group_type');
        $this->assertSame(0, TelegramChat::whereNotNull('group_type')->count());

        // Only a private chat, or an id that does not exist: accepted, nothing changed.
        $put(['groups' => [$private->id, 999999], 'group_type' => 'client'])->assertSessionHasErrors('groups')->assertSessionMissing('success');
        $this->assertNull($private->refresh()->group_type);

        // Exactly one page (50) is accepted; a channel is a group type of chat here.
        $put(['groups' => $groups->take(49)->pluck('id')->push($channel->id)->all(), 'group_type' => 'internal'])->assertSessionHas('success', '50 groups are now: our group.');
        $this->assertSame(50, TelegramChat::where('group_type', 'internal')->count());
    }

    public function test_guests_and_other_users_are_refused(): void
    {
        $group = $this->group(1);

        $this->put(route('admin.telegram-groups.kinds'), ['groups' => [$group->id], 'group_type' => 'client'])->assertRedirect(route('admin.login'));
        $this->actingAs(User::factory()->create(['is_admin' => false]))->put(route('admin.telegram-groups.kinds'), ['groups' => [$group->id], 'group_type' => 'client'])->assertRedirect(route('admin.login'));
        $this->actingAs(User::factory()->create(['is_admin' => false]))->putJson(route('admin.telegram-groups.kinds'), ['groups' => [$group->id], 'group_type' => 'client'])->assertForbidden();
        $this->assertNull($group->refresh()->group_type);
    }

    public function test_the_bulk_route_does_not_shadow_the_group_routes(): void
    {
        $group = $this->group(1);
        $admin = $this->admin();

        $this->assertSame('admin.telegram-groups.kinds', app('router')->getRoutes()->match(request()->create('/admin/telegram-groups/kind', 'PUT'))->getName());
        $this->assertSame('admin.telegram-groups.kind', app('router')->getRoutes()->match(request()->create("/admin/telegram-groups/{$group->id}/kind", 'PUT'))->getName());
        $this->assertSame('admin.telegram-groups.show', app('router')->getRoutes()->match(request()->create("/admin/telegram-groups/{$group->id}", 'GET'))->getName());

        // "kind" is not a group: opening it as a page is a 404, never the bulk action.
        $this->actingAs($admin)->get('/admin/telegram-groups/kind')->assertNotFound();
        $this->actingAs($admin)->put(route('admin.telegram-groups.kind', $group), ['group_type' => 'partner'])->assertSessionHas('success', 'Saved: partner group.');
        $this->actingAs($admin)->put(route('admin.telegram-groups.recording', $group), ['is_recorded' => 0])->assertSessionHas('success');
        $this->assertSame(['partner', false], [$group->refresh()->group_type, (bool) $group->is_recorded]);
    }
}
