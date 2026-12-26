<?php

namespace Tests\Feature;

use App\Jobs\CheckLaboratoryWorkflowStaleness;
use App\Models\Customer;
use App\Models\Department;
use App\Models\Role;
use App\Models\User;
use App\Models\VAPLab;
use App\Models\VAPSampleEntry;
use App\Models\Warehouse;
use App\Notifications\OperationalNotification;
use App\Support\LaboratoryWorkflowNotifier;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class WorkflowNotificationStalenessTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
    }

    public function test_staleness_job_creates_notifications_for_pending_samples(): void
    {
        Notification::fake();

        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole(Role::findOrCreate('admin', 'web'));
        $customer = Customer::query()->create(['name' => 'Staleness test customer']);
        $department = Department::factory()->create();
        $lab = VAPLab::factory()->create();
        DB::table('lab_user')->insert(['lab_id' => $lab->id, 'user_id' => $admin->id]);
        $warehouse = Warehouse::query()->create([
            'name' => 'Staleness test site',
            'email' => fake()->unique()->safeEmail(),
            'customer_id' => $customer->id,
        ]);

        $sample = VAPSampleEntry::query()->create([
            'name' => 'Stale Notification Sample',
            'sample_type' => 'ROTINA',
            'customer_id' => $customer->id,
            'lab_id' => $lab->id,
            'department_id' => $department->id,
            'warehouse_id' => $warehouse->id,
            'status' => 'POR_INICIAR',
            'received_by_id' => $admin->id,
            'received_by_label' => $admin->name,
            'sample_year' => now()->year,
            'received_at' => now()->subDays(5),
        ]);

        $sample->generateCode();
        $sample->save();
        $sample->forceFill([
            'updated_at' => now()->subDays(5),
        ])->saveQuietly();

        app(CheckLaboratoryWorkflowStaleness::class)->handle(app(LaboratoryWorkflowNotifier::class));

        Notification::assertSentTo(
            $admin,
            OperationalNotification::class,
            fn (OperationalNotification $notification): bool => $notification->payload['key'] === 'lab.sample.stale'
                && str_contains($notification->payload['message'], 'permanece em Por iniciar')
        );
        // The customer is not told that the laboratory is running late, least of all with a link only staff can open.
        Notification::assertNotSentTo($warehouse, OperationalNotification::class);
    }
}
