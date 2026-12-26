<?php

namespace Tests\Feature;

use App\Events\LaboratoryNotificationBroadcasted;
use App\Models\User;
use App\Models\VAPLab;
use App\Notifications\GlobalNotification;
use App\Notifications\OperationalNotification;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class NotificationInboxTest extends TestCase
{
    use DatabaseTransactions;

    private function verifiedUser(): User
    {
        return User::factory()->create(['is_active' => true]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function createNotification(User $user, array $data = [], bool $isRead = false): DatabaseNotification
    {
        return $user->notifications()->create([
            'id' => (string) Str::uuid(),
            'type' => GlobalNotification::class,
            'data' => array_merge([
                'title' => 'Atualização operacional',
                'message' => 'Existe uma tarefa do laboratório que requer atenção.',
                'type' => 'info',
            ], $data),
            'read_at' => $isRead ? now() : null,
        ]);
    }

    public function test_user_can_open_their_paginated_notification_inbox(): void
    {
        $user = $this->verifiedUser();
        $user->notifications()->delete();
        $this->createNotification($user, ['title' => 'Resultado disponível']);
        $this->createNotification($user, ['title' => 'Revisão concluída'], true);

        $response = $this->actingAs($user)->get(route('notifications.index'));

        $response->assertOk();
        $response->assertInertia(fn (Assert $page) => $page
            ->component('Notifications/Index')
            ->has('notifications', 2)
            ->where('pagination.total', 2));
    }

    public function test_live_sync_recovers_new_visible_alerts_without_replaying_old_read_or_silent_notifications(): void
    {
        $this->freezeTime();
        $user = $this->verifiedUser();
        $other = $this->verifiedUser();
        $this->createNotification($user, ['title' => 'Already in the inbox']);
        $this->actingAs($user)->get(route('notifications.index'))->assertOk();

        $new = $this->createNotification($user, ['title' => 'New delivery', 'context' => ['private' => 'not needed']]);
        $this->createNotification($user, ['title' => 'Read'], true);
        $this->createNotification($user, ['title' => 'Other lab', 'lab_id' => 99999999]);
        $this->createNotification($other, ['title' => 'Other recipient']);
        $user->notifyNow(new OperationalNotification([
            'title' => 'Quiet hours', 'message' => 'Inbox only', 'channels' => ['database'],
        ]));

        $response = $this->getJson(route('notifications.live'))
            ->assertOk()
            ->assertJsonPath('user_id', $user->id)
            ->assertJsonPath('unread', 3)
            ->assertJsonCount(1, 'alerts')
            ->assertJsonPath('alerts.0.id', $new->id)
            ->assertJsonPath('alerts.0.title', 'New delivery')
            ->assertJsonMissingPath('alerts.0.context')
            ->assertJsonMissingPath('inbox')
            ->assertJsonMissing(['title' => 'Other lab'])
            ->assertJsonMissing(['title' => 'Other recipient']);
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));

        $this->getJson(route('notifications.live', ['page' => 1]))
            ->assertOk()->assertJsonPath('inbox.total', 4)
            ->assertJsonMissing(['title' => 'Other lab'])
            ->assertJsonMissing(['title' => 'Other recipient']);
        $new->markAsRead();
        $this->getJson(route('notifications.live'))->assertJsonPath('unread', 2)->assertJsonCount(0, 'alerts');
    }

    public function test_live_sync_does_not_truncate_a_burst_or_repeat_same_second_ids_across_pages(): void
    {
        $this->freezeTime();
        $user = $this->verifiedUser();
        $this->actingAs($user)->get(route('notifications.index'))->assertOk();
        $ids = collect(range(1, 103))->map(fn (int $i): string => $this->createNotification($user, ['title' => "Aviso $i"])->id);

        $first = $this->getJson(route('notifications.live', ['page' => 1]))
            ->assertOk()->assertJsonCount(100, 'alerts')->assertJsonCount(20, 'inbox.data')
            ->assertJsonPath('unread', 103)->assertJsonPath('inbox.total', 103);
        $this->assertNotEmpty($first->json('next'));
        $second = $this->getJson(route('notifications.live', ['cursor' => $first->json('next')]))
            ->assertOk()->assertJsonCount(3, 'alerts')->assertJsonPath('next', null);
        $received = array_column([...$first->json('alerts'), ...$second->json('alerts')], 'id');
        $this->assertEqualsCanonicalizing($ids->all(), $received);
        $this->assertSame(103, count(array_unique($received)));
        $this->assertStringStartsWith(route('notifications.index'), $first->json('inbox.next_page_url'));
    }

    public function test_live_sync_requires_a_staff_session_and_valid_query_parameters(): void
    {
        $this->getJson(route('notifications.live'))->assertUnauthorized();
        $this->actingAs($this->verifiedUser())->getJson(route('notifications.live'))->assertConflict();
        $this->getJson(route('notifications.live', ['page' => 0, 'cursor' => ['bad']]))
            ->assertUnprocessable()->assertJsonValidationErrors(['page', 'cursor']);
    }

    public function test_live_only_recovery_stays_out_of_the_inbox_expires_and_excludes_prior_sessions(): void
    {
        $this->freezeTime();
        config(['session.lifetime' => 2]);
        $user = $this->verifiedUser();
        $send = static function (string $title) use ($user): void {
            $user->notifyNow(new OperationalNotification([
                'title' => $title, 'message' => 'Restricted content', 'channels' => ['broadcast'],
            ]));
        };
        $send('Prior session');
        $this->actingAs($user)->get(route('notifications.index'))->assertOk();
        $send('At disconnect');
        $this->getJson(route('notifications.live', ['page' => 1]))->assertOk()
            ->assertJsonPath('inbox.total', 0)->assertJsonPath('unread', 0)->assertJsonCount(1, 'alerts')
            ->assertJsonPath('alerts.0.stored', false)->assertJsonPath('alerts.0.title', 'At disconnect')
            ->assertJsonMissing(['title' => 'Prior session'])->assertJsonMissingPath('alerts.0.context');
        $replays = Schema::hasTable('notification_replays')
            ? DB::table('notification_replays')->where('user_id', $user->id)->pluck('body')
            : collect(Cache::get("notification_replay:{$user->id}"))->pluck('body');
        $this->assertCount(2, $replays);
        $this->assertStringNotContainsString('Restricted content', $replays->toJson());
        $this->travel(1)->minute();
        $send('Newer');
        $this->travel(1)->minute();
        $this->getJson(route('notifications.live'))->assertJsonCount(1, 'alerts')->assertJsonPath('alerts.0.title', 'Newer');
        $this->travel(1)->minute();
        $this->getJson(route('notifications.live'))->assertJsonCount(0, 'alerts');
        $this->assertSame(0, $user->notifications()->count());
    }

    public function test_live_only_recovery_rechecks_lab_membership_and_separates_accounts(): void
    {
        Event::fake([LaboratoryNotificationBroadcasted::class]);
        $user = $this->verifiedUser();
        $other = $this->verifiedUser();
        $lab = VAPLab::factory()->create();
        DB::table('lab_user')->insert(['lab_id' => $lab->id, 'user_id' => $user->id]);
        $this->actingAs($other)->get(route('notifications.index'))->assertOk();
        $this->actingAs($user)->get(route('notifications.index'))->assertOk();
        $user->notifyNow(new OperationalNotification([
            'title' => 'Aviso reservado', 'message' => 'Entrega temporária', 'channels' => ['broadcast'],
            'context' => ['lab_id' => $lab->id],
        ]));
        $this->getJson(route('notifications.live'))->assertJsonCount(1, 'alerts')
            ->assertJsonPath('alerts.0.title', 'Aviso reservado')->assertJsonMissingPath('alerts.0.context');
        $this->actingAs($other)->getJson(route('notifications.live'))->assertOk()->assertJsonCount(0, 'alerts');
        DB::table('lab_user')->where('user_id', $user->id)->where('lab_id', $lab->id)->delete();
        $this->actingAs($user)->getJson(route('notifications.live'))->assertOk()->assertJsonCount(0, 'alerts');
    }

    public function test_user_can_clear_read_notifications_without_deleting_unread_notifications(): void
    {
        $user = $this->verifiedUser();
        $readNotification = $this->createNotification($user, [], true);
        $unreadNotification = $this->createNotification($user);

        $response = $this->actingAs($user)->delete(route('notifications.clear-read'));

        $response->assertRedirect();
        $this->assertDatabaseMissing('notifications', ['id' => $readNotification->id]);
        $this->assertDatabaseHas('notifications', ['id' => $unreadNotification->id]);
    }

    public function test_user_can_clear_only_their_notification_inbox(): void
    {
        $user = $this->verifiedUser();
        $otherUser = $this->verifiedUser();
        $ownNotification = $this->createNotification($user);
        $otherNotification = $this->createNotification($otherUser);

        $response = $this->actingAs($user)->delete(route('notifications.clear-all'));

        $response->assertRedirect();
        $this->assertDatabaseMissing('notifications', ['id' => $ownNotification->id]);
        $this->assertDatabaseHas('notifications', ['id' => $otherNotification->id]);
    }

    public function test_bulk_inbox_actions_preserve_hidden_laboratory_records(): void
    {
        $user = $this->verifiedUser();
        $foreignLab = VAPLab::factory()->create();
        $visible = $this->createNotification($user);
        $unread = $this->createNotification($user, ['lab_id' => $foreignLab->id]);
        $read = $this->createNotification($user, ['context' => ['lab_id' => $foreignLab->id]], true);

        $this->actingAs($user)->post(route('notifications.read-all'))->assertRedirect();
        $this->assertNotNull($visible->refresh()->read_at);
        $this->assertNull($unread->refresh()->read_at);
        $this->delete(route('notifications.clear-read'))->assertRedirect();
        $this->assertModelMissing($visible);
        $this->assertModelExists($read);
        $this->delete(route('notifications.clear-all'))->assertRedirect();
        $this->assertModelExists($read);
        $this->assertModelExists($unread);
    }

    public function test_user_cannot_modify_another_users_notification(): void
    {
        $user = $this->verifiedUser();
        $otherUser = $this->verifiedUser();
        $notification = $this->createNotification($otherUser);

        $this->actingAs($user)
            ->post(route('notifications.read', $notification))
            ->assertForbidden();

        $this->actingAs($user)
            ->delete(route('notifications.delete', $notification))
            ->assertForbidden();

        $this->assertDatabaseHas('notifications', [
            'id' => $notification->id,
            'read_at' => null,
        ]);
    }

    public function test_a_notification_can_be_marked_as_unread_again_by_its_owner_only(): void
    {
        $user = $this->verifiedUser();
        $notification = $this->createNotification($user);
        $this->actingAs($user)->post(route('notifications.read', $notification))->assertRedirect();
        $this->assertNotNull($notification->fresh()->read_at);

        $this->actingAs($this->verifiedUser())->post(route('notifications.unread', $notification))->assertForbidden();
        $this->actingAs($user)->post(route('notifications.unread', $notification))->assertRedirect();
        $this->assertNull($notification->fresh()->read_at);
    }
}
