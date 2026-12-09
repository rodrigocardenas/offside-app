<?php

namespace Tests\Feature\Groups;

use App\Jobs\SendChatPushNotification;
use App\Models\ChatMessage;
use App\Models\Group;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Contrato C11 (T71): chat del grupo en JSON, membresia, no leidos y push.
 */
class GroupChatApiTest extends TestCase
{
    use RefreshDatabase;

    private User $me;

    private User $friend;

    private Group $group;

    protected function setUp(): void
    {
        parent::setUp();

        Bus::fake([SendChatPushNotification::class]);

        $this->me = User::factory()->create(['email' => 'me@example.test']);
        $this->friend = User::factory()->create(['email' => 'friend@example.test', 'google_id' => 'google-secret']);
        $this->group = Group::factory()->create(['category' => 'official', 'created_by' => $this->me->id]);
        $this->group->users()->attach([$this->me->id, $this->friend->id]);
    }

    private function say(User $user, string $text, ?Group $group = null): ChatMessage
    {
        return ChatMessage::create(['user_id' => $user->id, 'group_id' => ($group ?? $this->group)->id, 'message' => $text]);
    }

    private function messagesUrl(array $query = []): string
    {
        return route('chat.messages', $this->group).($query ? '?'.http_build_query($query) : '');
    }

    // ---- Membresia ---------------------------------------------------------------

    public function test_non_members_get_403_everywhere(): void
    {
        $outsider = User::factory()->create();
        $admin = User::factory()->create();
        $admin->forceFill(['is_admin' => true])->save();

        foreach ([$outsider, $admin] as $user) {
            $this->actingAs($user)->getJson($this->messagesUrl())->assertForbidden()->assertJsonPath('error', 'not_member');
            $this->actingAs($user)->postJson(route('chat.store', $this->group), ['message' => 'hola'])->assertForbidden();
            $this->actingAs($user)->postJson(route('chat.mark-as-read', $this->group))->assertForbidden();
            $this->actingAs($user)->getJson(route('chat.unread-count', $this->group))->assertForbidden();
        }
        $this->actingAs($outsider)->post(route('chat.store', $this->group), ['message' => 'form'])->assertForbidden();

        $this->assertSame(0, ChatMessage::count());
        Bus::assertNotDispatched(SendChatPushNotification::class);
    }

    // ---- GET messages --------------------------------------------------------------

    public function test_messages_payload_order_and_privacy(): void
    {
        $first = $this->say($this->friend, 'hola <b>todos</b>');
        $second = $this->say($this->me, 'que tal');
        $this->say($this->friend, 'otro grupo', Group::factory()->create());

        $response = $this->actingAs($this->me)->getJson($this->messagesUrl())->assertOk()
            ->assertJsonCount(2, 'messages')
            ->assertJsonPath('messages.0.id', $first->id)
            ->assertJsonPath('messages.0.text', 'hola <b>todos</b>')
            ->assertJsonPath('messages.0.user', ['user_id' => $this->friend->id, 'name' => $this->friend->name, 'avatar_url' => null])
            ->assertJsonPath('messages.0.is_mine', false)
            ->assertJsonPath('messages.1.id', $second->id)
            ->assertJsonPath('messages.1.is_mine', true)
            ->assertJsonPath('has_more', false)
            ->assertJsonStructure(['server_time', 'unread_count', 'last_read_id']);

        $body = $response->getContent();
        $this->assertStringNotContainsString('example.test', $body);
        $this->assertStringNotContainsString('google-secret', $body);
    }

    public function test_pagination_with_before_id_and_after_id(): void
    {
        $ids = collect(range(1, 7))->map(fn ($i) => $this->say($this->friend, "m{$i}")->id);

        $page1 = $this->actingAs($this->me)->getJson($this->messagesUrl(['limit' => 3]))->assertOk()
            ->assertJsonPath('has_more', true);
        $this->assertSame($ids->slice(4)->values()->all(), array_column($page1->json('messages'), 'id'));

        $page2 = $this->actingAs($this->me)->getJson($this->messagesUrl(['limit' => 3, 'before_id' => $ids[4]]))->assertOk()
            ->assertJsonPath('has_more', true);
        $this->assertSame($ids->slice(1, 3)->values()->all(), array_column($page2->json('messages'), 'id'));

        $page3 = $this->actingAs($this->me)->getJson($this->messagesUrl(['limit' => 3, 'before_id' => $ids[1]]))->assertOk()
            ->assertJsonPath('has_more', false);
        $this->assertSame([$ids[0]], array_column($page3->json('messages'), 'id'));

        $new = $this->actingAs($this->me)->getJson($this->messagesUrl(['after_id' => $ids[4]]))->assertOk()
            ->assertJsonPath('has_more', false);
        $this->assertSame([$ids[5], $ids[6]], array_column($new->json('messages'), 'id'));

        $this->actingAs($this->me)->getJson($this->messagesUrl(['after_id' => $ids[6]]))->assertOk()->assertJsonCount(0, 'messages');
        $this->actingAs($this->me)->getJson($this->messagesUrl(['before_id' => 3, 'after_id' => 1]))->assertStatus(422);
        $this->actingAs($this->me)->getJson($this->messagesUrl(['limit' => 51]))->assertStatus(422);
    }

    public function test_deleted_account_messages_have_null_user(): void
    {
        $gone = User::factory()->create();
        $this->group->users()->attach($gone->id);
        $this->say($gone, 'adios');
        $gone->delete();

        $this->actingAs($this->me)->getJson($this->messagesUrl())->assertOk()
            ->assertJsonPath('messages.0.text', 'adios')
            ->assertJsonPath('messages.0.user', null);
    }

    public function test_no_n_plus_one(): void
    {
        $this->say($this->friend, 'uno');
        $few = $this->countQueries();

        foreach (range(1, 10) as $i) {
            $author = User::factory()->create();
            $this->group->users()->attach($author->id);
            $this->say($author, "m{$i}");
        }
        $many = $this->countQueries();

        $this->assertSame($few, $many);
    }

    private function countQueries(): int
    {
        $count = 0;
        DB::listen(function () use (&$count) {
            $count++;
        });
        $this->actingAs($this->me)->getJson($this->messagesUrl())->assertOk();

        return $count;
    }

    // ---- POST store ------------------------------------------------------------------

    public function test_json_send_returns_201_with_the_message_object(): void
    {
        $this->actingAs($this->me)->postJson(route('chat.store', $this->group), ['message' => 'hola'])
            ->assertCreated()
            ->assertJsonPath('message.text', 'hola')
            ->assertJsonPath('message.is_mine', true)
            ->assertJsonPath('message.user.user_id', $this->me->id)
            ->assertJsonMissingPath('message.user.email');

        Bus::assertDispatched(SendChatPushNotification::class);
        $this->assertSame(0, $this->actingAs($this->me)->getJson(route('chat.unread-count', $this->group))->json('unread_count'));
    }

    public function test_duplicate_within_5_seconds_is_rejected(): void
    {
        $this->actingAs($this->me)->postJson(route('chat.store', $this->group), ['message' => 'igual'])->assertCreated();
        $this->actingAs($this->me)->postJson(route('chat.store', $this->group), ['message' => 'igual'])
            ->assertStatus(429)->assertJsonPath('error', 'duplicate');

        $this->assertSame(1, ChatMessage::count());
    }

    public function test_send_is_throttled(): void
    {
        foreach (range(1, 20) as $i) {
            $this->actingAs($this->me)->postJson(route('chat.store', $this->group), ['message' => "m{$i}"])->assertCreated();
        }

        $this->actingAs($this->me)->postJson(route('chat.store', $this->group), ['message' => 'm21'])->assertStatus(429);
        $this->assertSame(20, ChatMessage::count());
    }

    public function test_legacy_form_and_ajax_flows_still_work_without_leaking(): void
    {
        $this->actingAs($this->me)->from(route('groups.show', $this->group))
            ->post(route('chat.store', $this->group), ['message' => 'formulario'])
            ->assertRedirect();

        $response = $this->actingAs($this->me)
            ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->post(route('chat.store', $this->group), ['message' => 'ajax'])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message.message', 'ajax')
            ->assertJsonPath('message.user.name', $this->me->name);

        $this->assertNotEmpty($response->json('html'));
        $this->assertStringNotContainsString('example.test', $response->getContent());
        $this->assertSame(2, ChatMessage::count());
    }

    // ---- unread / mark-as-read ------------------------------------------------------

    public function test_unread_count_and_mark_as_read_in_bulk(): void
    {
        $ids = collect(range(1, 4))->map(fn ($i) => $this->say($this->friend, "m{$i}")->id);
        $this->say($this->me, 'mio'); // los propios no cuentan

        $this->actingAs($this->me)->getJson(route('chat.unread-count', $this->group))->assertOk()->assertJsonPath('unread_count', 4);
        $this->actingAs($this->me)->getJson($this->messagesUrl())->assertJsonPath('unread_count', 4)->assertJsonPath('last_read_id', null);

        $this->actingAs($this->me)->postJson(route('chat.mark-as-read', $this->group), ['up_to_id' => $ids[1]])
            ->assertOk()->assertJsonPath('unread_count', 2);
        $this->actingAs($this->me)->getJson($this->messagesUrl())->assertJsonPath('last_read_id', $ids[1]);

        $this->actingAs($this->me)->postJson(route('chat.mark-as-read', $this->group))->assertOk()->assertJsonPath('unread_count', 0);
        // Idempotente: repetir no duplica filas ni falla.
        $this->actingAs($this->me)->postJson(route('chat.mark-as-read', $this->group))->assertOk()->assertJsonPath('unread_count', 0);

        $this->assertSame(5, DB::table('chat_message_user')->where('user_id', $this->me->id)->count());
        // Para el otro miembro solo cuenta mi mensaje.
        $this->assertSame(1, $this->actingAs($this->friend)->getJson(route('chat.unread-count', $this->group))->json('unread_count'));
    }

    public function test_mark_as_read_runs_a_fixed_number_of_queries(): void
    {
        $this->say($this->friend, 'uno');
        $count = function () {
            $n = 0;
            DB::listen(function () use (&$n) {
                $n++;
            });
            $this->actingAs($this->me)->postJson(route('chat.mark-as-read', $this->group))->assertOk();

            return $n;
        };
        $few = $count();

        foreach (range(1, 15) as $i) {
            $this->say($this->friend, "m{$i}");
        }
        $this->assertSame($few, $count());
    }

    // ---- Push --------------------------------------------------------------------------

    public function test_push_job_targets_the_group_and_excludes_the_author(): void
    {
        $message = $this->say($this->me, 'hola');

        $job = new class($message->id) extends SendChatPushNotification
        {
            public array $calls = [];

            protected function sendPushNotificationToGroupUsers($group, $title, $body, $data = [], $excludeUserId = null)
            {
                $this->calls[] = ['group_id' => $group->id, 'exclude' => $excludeUserId, 'recipients' => $group->users()->where('users.id', '!=', $excludeUserId)->pluck('users.id')->all()];
            }
        };
        $job->handle();

        $this->assertCount(1, $job->calls);
        $this->assertSame($this->group->id, $job->calls[0]['group_id']);
        $this->assertSame($this->me->id, $job->calls[0]['exclude']);
        $this->assertSame([$this->friend->id], $job->calls[0]['recipients']);
    }
}
