<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Throwable;

final class ProcessNotificationOutbox implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public const QUEUE = 'notification-outbox';

    /** A restored cache lock must not leave the outbox waiting for a lost wake-up. */
    public int $uniqueFor = 5;

    /** Only the wake-up is replayable. Real processing failures remain visible. */
    public int $tries = 0;

    public int $maxExceptions = 1;

    public static function wake(Looping $event): void
    {
        if ($event->connectionName !== 'redis' || ! in_array('notifications', explode(',', $event->queue), true)) {
            return;
        }

        if (Queue::connection('database')->pendingSize(self::QUEUE)) {
            self::dispatch()->onConnection('redis')->onQueue('notifications');
        }
    }

    public function handle(): void
    {
        $queue = Queue::connection('database');

        for ($i = 0; $i < 10; $i++) {
            // Claim, delivery and acknowledgement use the same PostgreSQL transaction.
            $processed = DB::transaction(static function () use ($queue): bool {
                $job = $queue->pop(self::QUEUE);
                if (! $job) {
                    return false;
                }

                try {
                    DB::transaction(static fn () => $job->fire());
                } catch (Throwable $error) {
                    // The savepoint rolls back partial writes before Laravel records the failure.
                    $job->fail($error);
                    report($error);
                }

                return true;
            });

            if (! $processed) {
                break;
            }
        }
    }
}
