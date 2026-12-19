<?php

namespace Tests\Feature;

use App\Models\ISOActivityLog;
use App\Models\Permission;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class SystemActivityArchiveTest extends TestCase
{
    use DatabaseTransactions;

    public function test_archiving_and_restoring_keep_before_and_after_values(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $manager = User::factory()->create(['is_active' => true, 'email_verified_at' => now()]);
        $manager->givePermissionTo(Permission::findOrCreate('manage_activity_log', 'web'));
        $changes = ['attributes' => ['status' => 'VALID'], 'old' => ['status' => 'DRAFT']];
        $entry = activity('archive_check')->causedBy($manager)->event('updated')
            ->withProperties(['reason' => 'Revisão anual'])->withChanges($changes)->log('Entrada antiga com valores alterados');
        DB::table('activity_log')->where('id', $entry->id)->update(['created_at' => now()->subYears(2)]);

        $this->actingAs($manager)->postJson(route('systemactivity.archive'), ['archive_older_than' => 6])->assertOk();

        $this->assertDatabaseMissing('activity_log', ['id' => $entry->id]);
        $archived = DB::table('activity_log_archive')->where('description', 'Entrada antiga com valores alterados')->sole();
        $this->assertSame($changes, json_decode($archived->attribute_changes, true));
        $this->assertSame(['reason' => 'Revisão anual'], json_decode($archived->properties, true));

        $this->actingAs($manager)->postJson(route('systemactivity.restore.archive'), ['restore_older_than' => 6])->assertOk();

        $restored = ISOActivityLog::withoutGlobalScopes()->where('description', 'Entrada antiga com valores alterados')->sole();
        $this->assertSame($changes, $restored->attribute_changes->all());
        $this->assertSame(['reason' => 'Revisão anual'], $restored->properties->all());
        $this->assertSame(0, DB::table('activity_log_archive')->where('description', 'Entrada antiga com valores alterados')->count());
    }
}
