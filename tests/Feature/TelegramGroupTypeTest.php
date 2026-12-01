<?php

namespace Tests\Feature;

use App\Models\TelegramChat;
use App\Models\User;
use App\Models\VoiceTranscription;
use App\Services\Ai\VoiceTranscriber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Telegram groups get a type (client / partner / ours); saved transcriptions keep the chat and the sender. */
class TelegramGroupTypeTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['is_admin' => true]);
    }

    public function test_an_admin_sets_and_clears_the_group_type(): void
    {
        $group = TelegramChat::create(['chat_id' => '-1001', 'type' => 'supergroup', 'title' => 'Korzinka orders']);
        $admin = $this->admin();

        $this->actingAs($admin)->get(route('admin.telegram-groups.show', $group))->assertOk()->assertSee('Group type')->assertSee('Partner group');
        $this->actingAs($admin)->put(route('admin.telegram-groups.kind', $group), ['group_type' => 'client'])->assertSessionHas('success', 'Saved: client group.');
        $this->assertSame(['client', 'Client group'], [$group->refresh()->group_type, $group->kindLabel()]);

        $this->actingAs($admin)->put(route('admin.telegram-groups.kind', $group), ['group_type' => 'bogus'])->assertSessionHasErrors('group_type');
        $this->assertSame('client', $group->refresh()->group_type);

        $this->actingAs($admin)->put(route('admin.telegram-groups.kind', $group), ['group_type' => ''])->assertSessionHas('success');
        $this->assertNull($group->refresh()->group_type);
    }

    public function test_an_admin_marks_several_groups_at_once(): void
    {
        $a = TelegramChat::create(['chat_id' => '-1001', 'type' => 'supergroup', 'title' => 'BDB office']);
        $b = TelegramChat::create(['chat_id' => '-1002', 'type' => 'group', 'title' => 'BDB warehouse', 'group_type' => 'client']);
        $other = TelegramChat::create(['chat_id' => '-1003', 'type' => 'group', 'title' => 'Korzinka']);
        $private = TelegramChat::create(['chat_id' => '555', 'type' => 'private', 'title' => 'Someone']);
        $admin = $this->admin();

        $this->actingAs($admin)->get(route('admin.telegram-groups.index'))->assertOk()
            ->assertSee('Select all on this page')->assertSee('name="groups[]"', false)->assertSee(route('admin.telegram-groups.kinds'));

        $this->actingAs($admin)->put(route('admin.telegram-groups.kinds'), ['groups' => [$a->id, $b->id, $private->id], 'group_type' => 'internal'])
            ->assertSessionHas('success', '2 groups are now: our group.');
        $this->assertSame(['internal', 'internal', null, null], [$a->refresh()->group_type, $b->refresh()->group_type, $other->refresh()->group_type, $private->refresh()->group_type]);

        $this->actingAs($admin)->put(route('admin.telegram-groups.kinds'), ['groups' => [$a->id], 'group_type' => 'none'])
            ->assertSessionHas('success', '1 group is now: no type.');
        $this->assertNull($a->refresh()->group_type);

        // Nothing ticked, no type, an unknown type, not an admin.
        $this->actingAs($admin)->put(route('admin.telegram-groups.kinds'), ['group_type' => 'internal'])->assertSessionHasErrors('groups');
        $this->actingAs($admin)->put(route('admin.telegram-groups.kinds'), ['groups' => [$b->id]])->assertSessionHasErrors('group_type');
        $this->actingAs($admin)->put(route('admin.telegram-groups.kinds'), ['groups' => [$b->id], 'group_type' => 'bogus'])->assertSessionHasErrors('group_type');
        $this->actingAs(User::factory()->create())->put(route('admin.telegram-groups.kinds'), ['groups' => [$b->id], 'group_type' => 'client'])->assertRedirect();
        $this->assertSame('internal', $b->refresh()->group_type);
    }

    public function test_the_list_shows_and_filters_by_type(): void
    {
        TelegramChat::create(['chat_id' => '-1001', 'type' => 'supergroup', 'title' => 'Korzinka orders', 'group_type' => 'client']);
        TelegramChat::create(['chat_id' => '-1002', 'type' => 'group', 'title' => 'Dealers Samarkand', 'group_type' => 'partner']);
        TelegramChat::create(['chat_id' => '-1003', 'type' => 'group', 'title' => 'BDB sales team', 'group_type' => 'internal']);
        TelegramChat::create(['chat_id' => '-1004', 'type' => 'group', 'title' => 'Unsorted']);
        TelegramChat::create(['chat_id' => '777', 'type' => 'private', 'title' => 'A person', 'group_type' => 'client']);
        $admin = $this->admin();

        $this->actingAs($admin)->get(route('admin.telegram-groups.index'))->assertOk()
            ->assertSee('Client group')->assertSee('Partner group')->assertSee('Our group')->assertSee('No type')->assertDontSee('A person');
        $this->actingAs($admin)->get(route('admin.telegram-groups.index', ['kind' => 'partner']))->assertOk()->assertSee('Dealers Samarkand')->assertDontSee('Korzinka orders')->assertDontSee('Unsorted');
        $this->actingAs($admin)->get(route('admin.telegram-groups.index', ['kind' => 'none']))->assertOk()->assertSee('Unsorted')->assertDontSee('BDB sales team');
        $this->actingAs($admin)->get(route('admin.telegram-groups.index', ['kind' => ['x'], 'q' => ['y']]))->assertOk()->assertSee('Unsorted');
    }

    public function test_only_admins_and_only_groups(): void
    {
        $group = TelegramChat::create(['chat_id' => '-1001', 'type' => 'group', 'title' => 'G']);
        $private = TelegramChat::create(['chat_id' => '777', 'type' => 'private', 'title' => 'P']);

        $this->put(route('admin.telegram-groups.kind', $group), ['group_type' => 'client'])->assertRedirect(route('admin.login'));
        $this->actingAs(User::factory()->create(['is_admin' => false]))->put(route('admin.telegram-groups.kind', $group), ['group_type' => 'client']);
        $this->assertNull($group->refresh()->group_type);
        $this->actingAs($this->admin())->put(route('admin.telegram-groups.kind', $private), ['group_type' => 'client'])->assertNotFound();
    }

    public function test_a_transcription_keeps_the_chat_and_the_sender(): void
    {
        config(['services.neuronai.key' => 'nai_test_key_123', 'services.neuronai.url' => 'https://my.neuronai.uz/api/v1']);
        Http::fake(['my.neuronai.uz/*' => Http::response(['data' => ['text' => 'Salom', 'duration_seconds' => 2.0]])]);
        $voice = app(VoiceTranscriber::class);

        // In a group the chat and the sender differ; in a private chat the chat is the sender.
        $voice->transcribeVoice(['file_id' => 'f1', 'chat_id' => '-1001234', 'telegram_id' => 555], 'OggS');
        $voice->transcribeVoice(['file_id' => 'f2', 'telegram_id' => 556], 'OggS');

        $this->assertSame([['-1001234', '555'], ['556', '556']], VoiceTranscription::orderBy('id')->get()->map(fn ($r) => [$r->chat_id, $r->telegram_id])->all());
    }
}
