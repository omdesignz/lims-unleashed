<?php

namespace Tests\Feature;

use App\Models\ISOActivityLog;
use App\Models\ResponsibilityMatrixEntry;
use App\Models\Role;
use App\Models\UncertaintySource;
use App\Models\User;
use App\Models\VAPLab;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class QualityRegisterTest extends TestCase
{
    use DatabaseTransactions;

    private VAPLab $lab;

    private VAPLab $other;

    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->operator = User::factory()->create(['is_active' => true]);
        $this->lab = VAPLab::factory()->create();
        $this->other = VAPLab::factory()->create();
        foreach ([$this->lab, $this->other] as $lab) {
            DB::table('lab_user')->insert(['user_id' => $this->operator->id, 'lab_id' => $lab->id]);
        }
        $this->actingAs($this->operator)->withSession(['active_lab_id' => $this->lab->id]);
    }

    /** @return array<string,array{string,string,string,class-string<ResponsibilityMatrixEntry|UncertaintySource>,array<string,string>,string,string}> */
    public static function registers(): array
    {
        return [
            'responsibilities' => ['responsibility-matrix', 'view_users', 'manage_responsibilities', ResponsibilityMatrixEntry::class, ['activity' => 'Confirmar o pedido', 'process_area' => 'Recepção'], 'entries', 'QMS/Responsibilities'],
            'uncertainty' => ['uncertainty-sources', 'view_parameters', 'manage_uncertainty_sources', UncertaintySource::class, ['title' => 'Registo 1', 'source_type' => 'method'], 'sources', 'QMS/Uncertainty'],
        ];
    }

    /** @param array<string,string> $fields */
    #[DataProvider('registers')]
    public function test_access_is_scoped_to_one_register_and_the_active_lab(string $route, string $read, string $write, string $model, array $fields, string $list, string $component): void
    {
        $local = $model::create($fields + ['lab_id' => $this->lab->id]);
        $foreign = $model::create($fields + ['lab_id' => $this->other->id]);
        $this->get(route($route.'.index'))->assertForbidden();
        $this->operator->givePermissionTo(Permission::findOrCreate($read, 'web'));
        $this->get(route($route.'.index'))->assertInertia(fn (Assert $page) => $page
            ->component($component)->where('canManage', false)->has($list, 1)->where($list.'.0.id', $local->id)
            ->missing('users')->missing('inventoryItems')->missing('labs'));
        $this->post(route($route.'.store'), $fields)->assertForbidden();
        $this->put(route($route.'.update', $local), $fields)->assertForbidden();
        $this->delete(route($route.'.destroy', $local))->assertForbidden();
        $this->operator->revokePermissionTo($read);
        $this->operator->givePermissionTo($write);
        $this->get(route($route.'.index'))->assertInertia(fn (Assert $page) => $page
            ->component($component)->where('canManage', true)->has($list, 1)->where($list.'.0.id', $local->id));
        $this->put(route($route.'.update', $local), $fields, ['X-Inertia' => 'true'])
            ->assertSessionHasErrors(['revision', 'context_lab_id']);
        $this->delete(route($route.'.destroy', $local), [], ['X-Inertia' => 'true'])
            ->assertSessionHasErrors(['revision', 'context_lab_id']);
        $this->delete(route($route.'.destroy', 'invalid'))->assertNotFound();
        if ($list === 'sources') {
            $this->post(route($route.'.store'), ['source_type' => 'invalid'] + $fields)->assertSessionHasErrors('source_type');
        }
        $this->put(route($route.'.update', $foreign), $fields)->assertNotFound();
        $this->delete(route($route.'.destroy', $foreign))->assertNotFound();
        $this->post(route($route.'.store'), $fields + ['context_lab_id' => $this->other->id])->assertSessionHasErrors('context_lab_id');
        $this->assertSame(2, $model::whereIn('lab_id', [$this->lab->id, $this->other->id])->count());
        $this->assertFalse($this->operator->can('edit_users'));
        $this->assertFalse($this->operator->can('edit_parameters'));
    }

    /** @param array<string,string> $fields */
    #[DataProvider('registers')]
    public function test_mutations_retain_local_history_reject_stale_edits_and_archive_without_erasure(string $route, string $read, string $write, string $model, array $fields, string $list, string $component): void
    {
        $this->operator->assignRole(Role::findOrCreate('admin', 'web'));
        $this->post(route($route.'.store'), $fields)->assertSessionHasNoErrors()->assertRedirect();
        $record = $model::where('lab_id', $this->lab->id)->sole();
        $version = $this->get(route($route.'.index'))->viewData('page')['props'][$list][0]['revision'];
        $name = array_key_first($fields);
        $this->put(route($route.'.update', $record), [$name => 'Revisão', 'revision' => $version] + $fields)
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->put(route($route.'.update', $record), $fields + ['revision' => $version])->assertSessionHasErrors('revision');
        $this->delete(route($route.'.destroy', $record), ['revision' => $version])->assertSessionHasErrors('revision');
        $this->assertSame('Revisão', $record->refresh()->{$name});
        $this->delete(route($route.'.destroy', $record))->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSoftDeleted($record);
        $logs = ISOActivityLog::withoutGlobalScopes()->where('subject_type', $record->getMorphClass())
            ->where('subject_id', $record->id)->orderBy('id')->get();
        $this->assertSame(['created', 'updated', 'archived'], $logs->pluck('event')->all());
        $this->assertSame([$this->operator->id], $logs->pluck('causer_id')->unique()->all());
        $this->assertSame($fields[$name], $logs[1]->attribute_changes['old'][$name]);
        $this->assertSame('Revisão', $logs[1]->attribute_changes['attributes'][$name]);
        $this->assertSame($this->lab->id, $logs[1]->properties['lab_id']);
        $this->getJson(route('systemactivity.show', $logs[1]->id))->assertOk()->assertJsonPath('activity.is_retained', true);
        $this->delete(route('systemactivity.destroy', $logs[1]->id))->assertStatus(409);
        $this->withSession(['active_lab_id' => $this->other->id])->getJson(route('systemactivity.show', $logs[1]->id))->assertNotFound();
    }

    public function test_only_current_members_and_valid_date_ranges_are_accepted(): void
    {
        $this->operator->givePermissionTo('manage_responsibilities');
        $inactive = User::factory()->create(['is_active' => false]);
        $other = User::factory()->create(['is_active' => true]);
        DB::table('lab_user')->insert([
            ['user_id' => $inactive->id, 'lab_id' => $this->lab->id],
            ['user_id' => $other->id, 'lab_id' => $this->other->id],
        ]);
        $this->get(route('responsibility-matrix.index'))->assertInertia(fn (Assert $page) => $page
            ->has('users', 1)->where('users.0.id', $this->operator->id)->missing('users.0.email')->missing('labs'));
        $fields = ['process_area' => 'Revisão', 'activity' => 'Confirmar a versão'];
        $this->post(route('responsibility-matrix.store'), $fields + [
            'responsible_user_id' => $inactive->id, 'accountable_user_id' => $other->id,
            'effective_from' => '2026-01-12', 'effective_until' => '2026-01-11',
            'informed_roles' => str_repeat('x', 256), 'consulted_roles' => str_repeat('y', 256),
        ])->assertSessionHasErrors(['responsible_user_id', 'accountable_user_id', 'effective_until', 'informed_roles', 'consulted_roles']);
        $this->assertFalse(ResponsibilityMatrixEntry::where('lab_id', $this->lab->id)->exists());
        $this->post(route('responsibility-matrix.store'), $fields + [
            'responsible_user_id' => $this->operator->id, 'effective_until' => today()->toDateString(),
        ])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('responsibility_matrix_entries', $fields + ['lab_id' => $this->lab->id]);
    }

    public function test_an_expired_or_future_assignment_is_not_counted_as_in_force_today(): void
    {
        $this->operator->assignRole(Role::findOrCreate('admin', 'web'));
        $this->travelTo(now()->setTime(23, 59));
        foreach ([
            ['effective_until' => today()->subDay()],
            ['effective_from' => today()->addDay()],
            ['effective_from' => today(), 'effective_until' => today()],
            ['is_active' => false],
            [],
        ] as $values) {
            ResponsibilityMatrixEntry::query()->create($values + [
                'lab_id' => $this->lab->id, 'process_area' => 'Documentos', 'activity' => 'Rever',
            ]);
        }
        $this->get(route('qms.index'))->assertInertia(fn (Assert $page) => $page->where('summary.responsibility_assignments', 2));
        $this->get(route('users.guide'))->assertInertia(fn (Assert $page) => $page->where('coverage.responsibility_assignments', 2));
    }

    public function test_register_changes_roll_back_if_their_history_is_unavailable_or_inconsistent(): void
    {
        $this->operator->givePermissionTo('manage_responsibilities', 'manage_uncertainty_sources');
        activity()->disableLogging();
        $this->post(route('responsibility-matrix.store'), ['activity' => 'Rever', 'process_area' => 'Documentos'])
            ->assertSessionHasErrors('history');
        $this->assertDatabaseMissing('responsibility_matrix_entries', ['lab_id' => $this->lab->id]);
        activity()->enableLogging();

        $source = UncertaintySource::create(['title' => 'Fonte', 'lab_id' => $this->lab->id, 'source_type' => 'method']);
        ISOActivityLog::creating(function (ISOActivityLog $log): void {
            if ($log->log_name === UncertaintySource::LOG) {
                $log->properties = collect(['lab_id' => $this->other->id]);
            }
        });
        $this->put(route('uncertainty-sources.update', $source), ['title' => 'Outra fonte', 'source_type' => 'method'])
            ->assertSessionHasErrors('history');
        $this->delete(route('uncertainty-sources.destroy', $source))->assertSessionHasErrors('history');
        $this->assertFalse($source->refresh()->trashed());
        $this->assertSame('Fonte', $source->title);
        $this->assertDatabaseMissing('activity_log', ['subject_type' => $source->getMorphClass(), 'subject_id' => $source->id]);
    }

    public function test_an_impersonated_or_removed_operator_cannot_sign_a_quality_change(): void
    {
        $this->operator->givePermissionTo('manage_responsibilities');
        $fields = ['activity' => 'Rever', 'process_area' => 'Documentos'];
        $this->withSession(['impersonate' => $this->operator->id])->get(route('responsibility-matrix.index'))
            ->assertInertia(fn (Assert $page) => $page->where('canManage', false)->missing('users'));
        $this->post(route('responsibility-matrix.store'), $fields)->assertForbidden();
        $this->app['session']->forget('impersonate');
        DB::table('lab_user')->where('user_id', $this->operator->id)->delete();
        $this->get(route('responsibility-matrix.index'))->assertForbidden();
        $this->post(route('responsibility-matrix.store'), $fields)->assertForbidden();
        $this->assertDatabaseMissing('responsibility_matrix_entries', ['lab_id' => $this->lab->id]);
    }
}
