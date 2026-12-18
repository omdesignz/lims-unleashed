<?php

namespace App\Support;

use App\Models\User;
use App\Notifications\GlobalNotification;
use App\Notifications\MaintenanceOverdue;
use App\Notifications\MaintenanceReminder;
use App\Notifications\MessageReceivedNotification;
use App\Notifications\OperationalNotification;
use App\Services\LaboratoryWorkflowOwnership;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class LiveNotificationWindow
{
    private const FIELDS = ['title', 'message', 'type', 'priority', 'action_url', 'action_label'];

    public function __construct(private readonly LaboratoryWorkflowOwnership $ownership) {}

    /** @return array{unread_notification_count: int, notification_session: string} */
    public function state(Request $request, User $user): array
    {
        $visible = $this->ownership->scopeStoredNotifications($user->notifications()->getQuery(), $user);
        $window = $request->session()->remember("notification_window.{$user->id}", function () use ($visible, $user): array {
            // Whole-second timestamps cannot distinguish an existing row from a new arrival in that second.
            $start = now()->startOfSecond();

            return [
                'key' => (string) Str::uuid(),
                'start' => $start->toDateTimeString(),
                'existing' => (clone $visible)->where('created_at', '>=', $start)->pluck('id')->all(),
                'temporary' => array_keys($this->temporary($user)),
            ];
        });

        return [
            'unread_notification_count' => $visible->whereNull('read_at')->count(),
            'notification_session' => $window['key'],
        ];
    }

    /** Long-running workers must see a migration applied between deliveries. */
    private static function migrated(): bool
    {
        return Schema::hasTable('notification_replays');
    }

    public static function pruneExpired(): int
    {
        return self::migrated() ? DB::table('notification_replays')->where('expires_at', '<=', now())->delete() : 0;
    }

    /** @return array<string, string> Encrypted bodies keyed by notification UUID. */
    private function temporary(User $user): array
    {
        // Include unexpired cache entries from sessions already open at migration time.
        $entries = collect(Cache::get("notification_replay:{$user->id}", []))
            ->filter(fn (array $row): bool => $row['expires'] > now()->timestamp)
            ->map(fn (array $row): string => $row['body'])->all();
        if (! self::migrated()) {
            return $entries;
        }

        return DB::table('notification_replays')->where('user_id', $user->id)
            ->where('expires_at', '>', now())->pluck('body', 'id')->all() + $entries;
    }

    public function hasTemporary(User $user, string $id): bool
    {
        if (self::migrated() && DB::table('notification_replays')->where('id', $id)->exists()) {
            return true;
        }

        return isset(Cache::get("notification_replay:{$user->id}", [])[$id]);
    }

    /** Keep broadcast-only messages recoverable for at most one session lifetime, outside the inbox. */
    public function remember(User $user, OperationalNotification $notification): void
    {
        $data = Arr::only($notification->payload, [...self::FIELDS, 'key', 'context', 'category']);
        $body = Crypt::encryptString(json_encode($data, JSON_THROW_ON_ERROR));
        $expires = now()->addMinutes((int) config('session.lifetime'));
        if (self::migrated()) {
            DB::table('notification_replays')->insertOrIgnore([
                'id' => $notification->id, 'user_id' => $user->id, 'body' => $body, 'expires_at' => $expires,
            ]);

            return;
        }

        $key = "notification_replay:{$user->id}";
        Cache::lock($key.':lock', 5)->block(2, function () use ($key, $notification, $expires, $body): void {
            $now = now()->timestamp;
            $entries = array_filter(Cache::get($key, []), fn (array $row): bool => $row['expires'] > $now);
            $entries[$notification->id] ??= ['expires' => $expires->timestamp, 'body' => $body];
            Cache::put($key, $entries, $expires);
        });
    }

    /**
     * @param  Builder<DatabaseNotification>  $unread
     * @return array{user_id: int, session: string, unread: int, alerts: list<array<string, mixed>>, next: ?string}
     */
    public function recover(Request $request, Builder $unread): array
    {
        $user = $request->user();
        $window = $request->session()->get("notification_window.{$user->id}");
        abort_unless($window, 409);

        $rows = (clone $unread)
            ->where('created_at', '>=', $window['start'])
            ->whereNotIn('id', $window['existing'])
            ->whereIn('type', [GlobalNotification::class, OperationalNotification::class, MaintenanceReminder::class, MaintenanceOverdue::class, MessageReceivedNotification::class])
            ->whereRaw("COALESCE(data::jsonb ->> 'realtime', 'true') = 'true'")
            ->when($request->filled('cursor'), fn (Builder $query) => $query->where('id', '>', $request->input('cursor')))
            ->orderBy('id')->limit(101)->get(['id', 'data']);

        $alerts = $rows->take(100)->map(fn (DatabaseNotification $row): array => [
            'id' => $row->id, ...Arr::only($row->data, self::FIELDS),
        ])->all();

        if (! $request->filled('cursor')) {
            $temporary = array_diff_key($this->temporary($user), array_flip($window['temporary'] ?? []));
            foreach ($temporary as $id => $body) {
                $data = json_decode(Crypt::decryptString($body), true, flags: JSON_THROW_ON_ERROR);
                if ((new OperationalNotification($data))->shouldSend($user, 'broadcast')) {
                    $alerts[] = ['id' => $id, 'stored' => false, ...Arr::only($data, self::FIELDS)];
                }
            }
        }

        return [
            'user_id' => $user->id,
            'session' => $window['key'],
            'unread' => $unread->count(),
            'alerts' => $alerts,
            'next' => $rows->count() > 100 ? $rows[99]->id : null,
        ];
    }
}
