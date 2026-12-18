<?php

namespace Tests\Feature;

use App\Actions\IssueLaboratoryNotification;
use App\Jobs\ProcessNotificationOutbox;
use App\Models\Role;
use App\Models\User;
use App\Models\VAPLab;
use App\Notifications\GlobalNotification;
use App\Notifications\OperationalNotification;
use App\Support\LiveNotificationWindow;
use Illuminate\Broadcasting\BroadcastEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Broadcasting\Broadcaster;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\IsolatedPostgresTestCase;

class NotificationOutboxTest extends IsolatedPostgresTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Keep even the expendable wake-up queue in this test's private schema.
        config([
            'queue.default' => 'redis',
            'queue.connections.redis' => config('queue.connections.database'),
            'broadcasting.default' => 'outbox-test',
            'broadcasting.connections.outbox-test.driver' => 'outbox-test',
        ]);
        Broadcast::extend('outbox-test', fn (): Broadcaster => app(Broadcaster::class));
    }

    #[DataProvider('boundaries')]
    public function test_losing_the_worker_on_either_side_of_commit_preserves_one_delivery(bool $committed): void
    {
        $recipient = User::factory()->create(['is_active' => true]);
        $notice = new GlobalNotification('Nova tarefa', 'Verificar o registo', User::factory()->create());
        $notice->id = (string) Str::uuid();
        $recipient->notify($notice);
        $this->assertSame(1, Queue::connection('database')->pendingSize(ProcessNotificationOutbox::QUEUE));

        $process = $this->worker($committed ? 'after' : 'before');
        $this->assertSame($committed ? 82 : 81, $process->run(), $process->getErrorOutput().$process->getOutput());
        $this->assertDatabaseCount('notifications', $committed ? 1 : 0);
        $outbox = DB::table('jobs')->sole();
        $this->assertSame(ProcessNotificationOutbox::QUEUE, $outbox->queue);
        $this->assertNull($outbox->reserved_at);
        $this->assertSame(0, (int) $outbox->attempts);
        $payload = json_decode($outbox->payload, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame($committed, $payload['data']['commandName'] === BroadcastEvent::class);

        $broadcast = $this->mock(Broadcaster::class);
        $broadcast->shouldReceive('broadcast')->once()->withArgs(
            fn (array $channels, string $event, array $data): bool => $data['id'] === $notice->id
                && (string) $channels[0] === 'private-users.'.$recipient->getKey()
        );
        Event::dispatch(new Looping('redis', 'notifications,broadcasts'));
        $wake = Queue::connection('redis')->pop('notifications');
        $this->assertNotNull($wake);
        $wake->fire();
        (new ProcessNotificationOutbox)->handle();

        $this->assertSame($notice->id, $recipient->unreadNotifications()->sole()->id);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 0);
    }

    /** @return array<string, array{bool}> */
    public static function boundaries(): array
    {
        return ['during the insert' => [false], 'after commit before the wake-up is acknowledged' => [true]];
    }

    public function test_replay_preserves_read_state_and_does_not_publish_twice(): void
    {
        $recipient = User::factory()->create(['is_active' => true]);
        $notice = new GlobalNotification('Aviso', 'Conferir a amostra', User::factory()->create());
        $notice->id = (string) Str::uuid();
        $broadcast = $this->mock(Broadcaster::class);
        $broadcast->shouldReceive('broadcast')->once();

        $recipient->notify($notice);
        (new ProcessNotificationOutbox)->handle();
        $entry = $recipient->notifications()->sole();
        $entry->markAsRead();
        $recipient->notify($notice);
        (new ProcessNotificationOutbox)->handle();

        $this->assertSame($entry->id, $recipient->readNotifications()->sole()->id);
        $this->assertSame(0, $recipient->unreadNotifications()->count());
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 0);
    }

    public function test_outbox_stages_with_the_parent_transaction_but_email_waits_for_commit(): void
    {
        $recipient = User::factory()->create();
        $notice = new OperationalNotification([
            'channels' => ['mail', 'database', 'broadcast'], 'title' => 'Recepção', 'message' => 'Concluída',
        ]);
        DB::beginTransaction();
        $recipient->notify($notice);
        $this->assertSame(ProcessNotificationOutbox::QUEUE, DB::table('jobs')->sole()->queue);
        DB::rollBack();
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('notifications', 0);

        DB::transaction(fn () => $recipient->notify($notice));
        $this->assertSame(1, Queue::connection('redis')->pendingSize('notifications'));
        $this->assertSame(1, Queue::connection('database')->pendingSize(ProcessNotificationOutbox::QUEUE));
        $this->mock(Broadcaster::class)->shouldReceive('broadcast')->once();
        (new ProcessNotificationOutbox)->handle();
        $this->assertDatabaseCount('notifications', 1);
        $this->assertSame('notifications', DB::table('jobs')->sole()->queue);
    }

    public function test_announcement_and_recipient_list_are_saved_together_or_rolled_back_together(): void
    {
        $lab = VAPLab::factory()->create();
        [$sender, $first, $second] = User::factory()->count(3)->create(['is_active' => true]);
        foreach ([$sender, $first, $second] as $member) {
            DB::table('lab_user')->insert(['lab_id' => $lab->id, 'user_id' => $member->id]);
        }
        $sender->assignRole(Role::findOrCreate('admin', 'web'));
        $issue = fn (): array => app(IssueLaboratoryNotification::class)->execute($sender->id, $lab->id, [
            'title' => 'Novo procedimento', 'message' => 'Verificar o registo.', 'type' => 'info',
            'priority' => 'normal', 'recipient_type' => 'specific', 'recipients' => [$first->id, $second->id],
        ]);
        DB::beginTransaction();
        $issue();
        $this->assertDatabaseCount('broadcast_notifications', 1);
        $this->assertSame(ProcessNotificationOutbox::QUEUE, DB::table('jobs')->sole()->queue);
        DB::rollBack();
        $this->assertDatabaseCount('broadcast_notifications', 0);
        $this->assertDatabaseCount('jobs', 0);

        $this->assertFalse($issue()['dispatch_failed']);
        $this->assertDatabaseCount('jobs', 1);
        $original = DB::table('jobs')->sole();
        $this->mock(Broadcaster::class)->shouldReceive('broadcast')->twice();
        (new ProcessNotificationOutbox)->handle();
        Queue::connection('database')->pushRaw($original->payload, $original->queue);
        (new ProcessNotificationOutbox)->handle();
        $this->assertDatabaseCount('broadcast_notifications', 1);
        $this->assertDatabaseCount('notifications', 2);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertSame($lab->id, $first->notifications()->sole()->data['lab_id']);
        $this->assertSame($lab->id, $second->notifications()->sole()->data['lab_id']);
    }

    public function test_laboratory_access_is_checked_again_after_the_outage(): void
    {
        $lab = VAPLab::factory()->create();
        $recipient = User::factory()->create(['is_active' => true]);
        DB::table('lab_user')->insert(['lab_id' => $lab->id, 'user_id' => $recipient->id]);
        $notice = new GlobalNotification('Análise', 'Acesso restrito', User::factory()->create(), labId: $lab->id);
        $this->assertTrue($notice->shouldSend($recipient, 'database'));
        $recipient->notify($notice);
        $this->assertDatabaseCount('jobs', 1);
        DB::table('lab_user')->where('user_id', $recipient->id)->delete();

        $this->mock(Broadcaster::class)->shouldNotReceive('broadcast');
        (new ProcessNotificationOutbox)->handle();

        $this->assertDatabaseCount('notifications', 0);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 0);
    }

    public function test_only_notification_workers_wake_and_an_empty_wake_is_safe(): void
    {
        $recipient = User::factory()->create();
        $recipient->notify(new OperationalNotification(['channels' => ['database'], 'title' => 'Alerta', 'message' => 'Recebido']));
        $loop = new Looping('redis', 'notifications,broadcasts');
        Event::dispatch(new Looping('redis', 'default'));
        Event::dispatch(new Looping('database', 'notifications'));
        $this->assertDatabaseCount('jobs', 1);
        Event::dispatch($loop);
        Event::dispatch($loop);
        $this->assertDatabaseCount('jobs', 2);
        (new ProcessNotificationOutbox)->handle();
        $this->assertDatabaseCount('notifications', 1);

        $wake = Queue::connection('redis')->pop('notifications');
        $this->assertNotNull($wake);
        $wake->fire();
        Event::dispatch($loop);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('notifications', 1);
    }

    public function test_delivery_errors_roll_back_the_inbox_and_are_reported_as_failed_jobs(): void
    {
        $recipient = User::factory()->create();
        $recipient->notify(new GlobalNotification('Aviso', 'Falha de gravação', User::factory()->create()));
        Event::fake([JobFailed::class]);
        Exceptions::fake();
        Event::listen(NotificationSent::class, static function (): void {
            throw new RuntimeException('Failure after the insert');
        });

        (new ProcessNotificationOutbox)->handle();

        $this->assertDatabaseCount('notifications', 0);
        $this->assertDatabaseCount('jobs', 0);
        Event::assertDispatchedTimes(JobFailed::class, 1);
        Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception->getMessage() === 'Failure after the insert');
    }

    public function test_live_only_alert_survives_a_missing_wake_without_creating_an_inbox_record(): void
    {
        $this->freezeTime();
        config(['session.lifetime' => 2]);
        $recipient = User::factory()->create(['is_active' => true]);
        $this->actingAs($recipient)->get(route('notifications.index'))->assertOk();
        $notice = new OperationalNotification([
            'channels' => ['broadcast'], 'title' => 'Lembrete', 'message' => 'Exclusivo desta sessão',
        ]);
        $notice->id = (string) Str::uuid();
        $recipient->notify($notice);
        $this->assertSame(ProcessNotificationOutbox::QUEUE, DB::table('jobs')->sole()->queue);
        $this->mock(Broadcaster::class)->shouldReceive('broadcast')->once();
        (new ProcessNotificationOutbox)->handle();

        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('notifications', 0);
        $replay = DB::table('notification_replays')->sole();
        $this->assertSame($notice->id, $replay->id);
        $this->assertSame($recipient->id, $replay->user_id);
        $this->assertStringNotContainsString('Lembrete', $replay->body);
        $this->getJson(route('notifications.live'))->assertOk()
            ->assertJsonPath('unread', 0)->assertJsonCount(1, 'alerts')
            ->assertJsonPath('alerts.0.id', $notice->id)->assertJsonPath('alerts.0.stored', false);
        $prune = collect(app(Schedule::class)->events())->sole(fn ($event): bool => $event->description === 'notifications:prune-replays');
        $this->assertSame('*/5 * * * *', $prune->getExpression());
        $this->assertSame(0, $prune->run(app()));
        $this->travel(2)->minutes();
        $this->getJson(route('notifications.live'))->assertOk()->assertJsonCount(0, 'alerts');
        $this->assertSame(1, $prune->run(app()));
        $this->assertDatabaseCount('notification_replays', 0);
    }

    #[DataProvider('boundaries')]
    public function test_worker_loss_during_a_temporary_alert_never_leaves_a_partial_delivery(bool $committed): void
    {
        $recipient = User::factory()->create(['is_active' => true]);
        $this->actingAs($recipient)->get(route('notifications.index'))->assertOk();
        $notice = new OperationalNotification(['channels' => ['broadcast'], 'title' => 'Aviso', 'message' => 'Confidencial']);
        $notice->id = (string) Str::uuid();
        $recipient->notify($notice);

        $process = $this->worker($committed ? 'after' : 'before');
        $this->assertSame($committed ? 82 : 81, $process->run(), $process->getErrorOutput().$process->getOutput());
        $this->assertDatabaseCount('notification_replays', $committed ? 1 : 0);
        $this->assertDatabaseCount('jobs', 1);
        $this->assertNull(DB::table('jobs')->sole()->reserved_at);
        $this->getJson(route('notifications.live'))->assertOk()->assertJsonCount($committed ? 1 : 0, 'alerts');

        $this->mock(Broadcaster::class)->shouldReceive('broadcast')->once();
        (new ProcessNotificationOutbox)->handle();
        $this->assertDatabaseCount('notification_replays', 1);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 0);
        $this->assertDatabaseCount('notifications', 0);
        $this->getJson(route('notifications.live'))->assertOk()->assertJsonCount(1, 'alerts')
            ->assertJsonPath('alerts.0.id', $notice->id)->assertJsonPath('alerts.0.stored', false);
        $this->assertTrue($recipient->forceDelete());
        $this->assertDatabaseCount('notification_replays', 0);
    }

    public function test_open_sessions_survive_the_rollout_of_encrypted_replay_storage(): void
    {
        $this->freezeTime();
        config(['session.lifetime' => 2]);
        $this->assertSame($this->schema, DB::selectOne('select current_schema() as name')->name);
        $schema = DB::connection()->getSchemaBuilder();
        $schema->rename('notification_replays', 'pending_replays');
        $recipient = User::factory()->create(['is_active' => true]);
        $this->actingAs($recipient)->get(route('notifications.index'))->assertOk();
        $notice = new OperationalNotification(['channels' => ['broadcast'], 'title' => 'Antigo', 'message' => 'Privado']);
        $notice->id = (string) Str::uuid();
        $recipient->notify($notice);
        $delivery = DB::table('jobs')->sole();
        $this->mock(Broadcaster::class)->shouldReceive('broadcast')->twice();
        (new ProcessNotificationOutbox)->handle();
        $this->assertSame(0, LiveNotificationWindow::pruneExpired());
        $this->assertStringNotContainsString('Privado', json_encode(Cache::get("notification_replay:{$recipient->id}"), JSON_THROW_ON_ERROR));
        $this->getJson(route('notifications.live'))->assertOk()->assertJsonCount(1, 'alerts')
            ->assertJsonPath('alerts.0.id', $notice->id);

        $schema->rename('pending_replays', 'notification_replays');
        $this->travel(1)->minute();
        Queue::connection('database')->pushRaw($delivery->payload, $delivery->queue);
        $recipient->notify(new OperationalNotification(['channels' => ['broadcast'], 'title' => 'Novo', 'message' => 'Privado']));
        (new ProcessNotificationOutbox)->handle();
        $this->assertDatabaseCount('notification_replays', 1);
        $this->getJson(route('notifications.live'))->assertOk()->assertJsonCount(2, 'alerts')
            ->assertJsonFragment(['title' => 'Antigo'])->assertJsonFragment(['title' => 'Novo']);
        $this->travel(1)->minute();
        $this->getJson(route('notifications.live'))->assertOk()->assertJsonCount(1, 'alerts')
            ->assertJsonPath('alerts.0.title', 'Novo')->assertJsonPath('unread', 0);
        $this->assertDatabaseCount('notifications', 0);
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_losing_all_cache_and_replaying_a_live_delivery_preserves_the_original_expiry(): void
    {
        $this->freezeTime();
        config(['session.lifetime' => 2]);
        $recipient = User::factory()->create(['is_active' => true]);
        $this->actingAs($recipient)->get(route('notifications.index'))->assertOk();
        $notice = new OperationalNotification([
            'channels' => ['broadcast'], 'title' => 'Análise', 'message' => 'Apenas durante esta sessão',
        ]);
        $notice->id = (string) Str::uuid();
        $recipient->notify($notice);
        $delivery = DB::table('jobs')->sole();
        $this->mock(Broadcaster::class)->shouldReceive('broadcast')->once();
        (new ProcessNotificationOutbox)->handle();

        $this->assertSame('array', config('cache.default'));
        Cache::store('array')->flush();
        $this->getJson(route('notifications.live'))->assertOk()->assertJsonCount(1, 'alerts')
            ->assertJsonPath('alerts.0.id', $notice->id)->assertJsonPath('unread', 0);

        $this->travel(1)->minute();
        Queue::connection('database')->pushRaw($delivery->payload, $delivery->queue);
        (new ProcessNotificationOutbox)->handle();
        $this->getJson(route('notifications.live'))->assertOk()->assertJsonCount(1, 'alerts')
            ->assertJsonPath('alerts.0.id', $notice->id);

        $this->travel(1)->minute();
        $this->getJson(route('notifications.live'))->assertOk()->assertJsonCount(0, 'alerts');
        $this->assertDatabaseCount('notifications', 0);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 0);
    }

    public function test_concurrent_redelivery_waits_for_the_original_write_and_does_not_fail(): void
    {
        $recipient = User::factory()->create();
        $notice = new OperationalNotification(['channels' => ['database'], 'title' => 'Registo', 'message' => 'Único']);
        $notice->id = (string) Str::uuid();
        $recipient->notify($notice);
        $recipient->notify($notice);

        $barrier = sys_get_temp_dir().'/notification-race-'.bin2hex(random_bytes(8));
        mkdir($barrier, 0700);
        $process = $this->worker('concurrent', $barrier);
        try {
            DB::beginTransaction();
            Queue::connection('database')->pop(ProcessNotificationOutbox::QUEUE)->fire();
            $this->assertDatabaseCount('notifications', 1);
            $process->start();
            $deadline = microtime(true) + 15;
            while (! is_file($barrier.'/boundary') && microtime(true) < $deadline && $process->isRunning()) {
                usleep(10000);
            }

            $this->assertFileExists($barrier.'/boundary', $process->getErrorOutput());
            $this->assertWorkersBlocked([$barrier.'/boundary'], $deadline, 'The second worker must wait for the same notification ID.');
            DB::commit();

            $this->assertSame(0, $process->wait(), $process->getErrorOutput().$process->getOutput());
            $this->assertSame($notice->id, $recipient->notifications()->sole()->id);
            $this->assertDatabaseCount('jobs', 0);
            $this->assertDatabaseCount('failed_jobs', 0);
        } finally {
            $process->stop();
            if (is_file($barrier.'/boundary')) {
                unlink($barrier.'/boundary');
            }
            rmdir($barrier);
        }
    }

    private function worker(string $mode, string $barrier = ''): Process
    {
        $worker = <<<'PHP'
        require getcwd().'/vendor/autoload.php';
        $app = require getcwd().'/bootstrap/app.php';
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        $db = Illuminate\Support\Facades\DB::connection();
        if (!$app->environment('testing') || $db->getDatabaseName() !== 'lims_unleashed_test'
            || $db->getConfig('search_path') !== $argv[1] || $db->selectOne('select current_schema() as name')->name !== $argv[1]) {
            throw new RuntimeException('Worker requires an isolated schema.');
        }
        config(['queue.default'=>'redis', 'queue.connections.redis'=>config('queue.connections.database')]);
        Illuminate\Support\Facades\Queue::failing(static function (Illuminate\Queue\Events\JobFailed $failure): void {
            throw $failure->exception;
        });
        if ($argv[2] === 'concurrent') {
            $pid = $db->selectOne('select pg_backend_pid() as pid')->pid;
            $db->beforeExecuting(static function (string $query) use ($argv, $pid): void {
                if (str_contains($query, 'pg_advisory_xact_lock')) {
                    Tests\IsolatedPostgresTestCase::signalLockBoundary($argv[3].'/boundary', $pid);
                }
            });
        }
        $db->listen(static function (Illuminate\Database\Events\QueryExecuted $query) use ($db, $argv): void {
            if (str_starts_with($query->sql, 'insert into "notifications"') || str_starts_with($query->sql, 'insert into "notification_replays"')) {
                if ($argv[2] === 'before') {
                    exit(81);
                }
                $db->afterCommit(static function (): void {
                    exit(82);
                });
            }
        });
        (new App\Jobs\ProcessNotificationOutbox)->handle();
        PHP;
        $connection = DB::connection();

        return new Process([PHP_BINARY, '-r', $worker, $this->schema, $mode, $barrier], base_path(), [
            'APP_ENV' => 'testing', 'DB_CONNECTION' => 'pgsql', 'DATABASE_URL' => '',
            'DB_HOST' => $connection->getConfig('host'), 'DB_PORT' => (string) $connection->getConfig('port'),
            'DB_DATABASE' => $connection->getDatabaseName(), 'DB_USERNAME' => $connection->getConfig('username'),
            'DB_PASSWORD' => $connection->getConfig('password') ?? '', 'DB_SCHEMA' => $this->schema,
            'CACHE_STORE' => 'array', 'CACHE_DRIVER' => 'array', 'SESSION_DRIVER' => 'array',
            'QUEUE_CONNECTION' => 'sync', 'BROADCAST_DRIVER' => 'log', 'MAIL_MAILER' => 'array',
        ]);
    }
}
