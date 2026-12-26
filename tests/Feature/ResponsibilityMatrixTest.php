<?php

namespace Tests\Feature;

use App\Models\ISOActivityLog;
use App\Models\ResponsibilityMatrixEntry;
use App\Models\User;
use App\Models\VAPLab;
use App\Support\ResponsibilityCoverage;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class ResponsibilityMatrixTest extends TestCase
{
    use DatabaseTransactions;

    private VAPLab $lab;

    private User $manager;

    private User $colleague;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lab = VAPLab::factory()->create();
        [$this->manager, $this->colleague] = User::factory()->count(2)->create(['is_active' => true])->all();
        foreach ([$this->manager, $this->colleague] as $user) {
            DB::table('lab_user')->insert(['user_id' => $user->id, 'lab_id' => $this->lab->id]);
        }
        $this->manager->givePermissionTo(Permission::findOrCreate('manage_responsibilities', 'web'));
        $this->actingAs($this->manager)->withSession(['active_lab_id' => $this->lab->id]);
    }

    public function test_each_activity_says_what_is_missing_from_it(): void
    {
        $gone = User::factory()->create(['is_active' => false]);
        $both = ['responsible_user_id' => $this->manager->id, 'accountable_user_id' => $this->colleague->id];
        $cases = [
            'empty' => [[], ['no_responsible', 'no_accountable']],
            'no deputy' => [$both, ['no_deputy']],
            'complete' => [$both + ['deputy_user_id' => $this->colleague->id], []],
            'left' => [['responsible_user_id' => $gone->id, 'accountable_user_id' => $this->manager->id, 'deputy_user_id' => $this->colleague->id], ['gone']],
            'expired' => [['effective_until' => today()->subDay()], ['expired']],
            'scheduled' => [['effective_from' => today()->addDay()], []],
            'inactive' => [['is_active' => false], []],
        ];
        foreach ($cases as $activity => [$values]) {
            ResponsibilityMatrixEntry::factory()->create($values + ['lab_id' => $this->lab->id, 'activity' => $activity]);
        }

        $entries = collect($this->get(route('responsibility-matrix.index'))->assertOk()->viewData('page')['props']['entries'])->keyBy('activity');

        foreach ($cases as $activity => [, $issues]) {
            $this->assertSame($issues, $entries[$activity]['issues'], $activity);
        }
    }

    public function test_people_named_in_the_matrix_are_listed_even_after_they_leave(): void
    {
        $gone = User::factory()->create(['name' => 'Pessoa que saiu', 'is_active' => false]);
        ResponsibilityMatrixEntry::factory()->create(['lab_id' => $this->lab->id, 'responsible_user_id' => $this->manager->id, 'informed_user_ids' => [$gone->id]]);

        $this->get(route('responsibility-matrix.index'))->assertInertia(fn (Assert $page) => $page
            ->has('people', 2)
            ->where('people', fn ($people): bool => collect($people)->firstWhere('id', $gone->id) === ['id' => $gone->id, 'name' => 'Pessoa que saiu', 'member' => false]));
    }

    public function test_the_activities_the_standard_expects_are_added_once(): void
    {
        ResponsibilityMatrixEntry::factory()->create(['lab_id' => $this->lab->id, 'clause' => '7.8']);
        $payload = ['context_lab_id' => $this->lab->id, 'clauses' => ['7.8', '7.10', '8.8']];

        $this->post(route('responsibility-matrix.starter'), $payload)->assertSessionHasNoErrors();
        $this->post(route('responsibility-matrix.starter'), $payload)->assertSessionHasNoErrors();

        $entries = ResponsibilityMatrixEntry::query()->where('lab_id', $this->lab->id)->get();
        $this->assertEqualsCanonicalizing(['7.8', '7.10', '8.8'], $entries->pluck('clause')->all());
        $this->assertSame(ResponsibilityCoverage::CATALOGUE['7.10'][1], $entries->firstWhere('clause', '===', '7.10')->activity);
        $this->assertSame(2, ISOActivityLog::withoutGlobalScopes()->where('log_name', ResponsibilityMatrixEntry::LOG)->whereIn('subject_id', $entries->modelKeys())->count());
        $this->assertCount(count(ResponsibilityCoverage::CATALOGUE) - 3, ResponsibilityCoverage::missing($entries));

        $this->post(route('responsibility-matrix.starter'), ['clauses' => ['9.9']] + $payload)->assertSessionHasErrors('clauses.0');
        $this->actingAs($this->colleague)->post(route('responsibility-matrix.starter'), $payload)->assertForbidden();
    }

    public function test_a_deputy_is_someone_else_and_everyone_named_belongs_to_the_laboratory(): void
    {
        $outsider = User::factory()->create(['is_active' => true]);
        $fields = ['process_area' => 'Ensaios', 'activity' => 'Operar'];

        $this->post(route('responsibility-matrix.store'), $fields + [
            'responsible_user_id' => $this->manager->id, 'deputy_user_id' => $this->manager->id,
            'consulted_user_ids' => [$outsider->id], 'informed_user_ids' => [$this->colleague->id], 'clause' => 'sete',
        ])->assertSessionHasErrors(['deputy_user_id', 'consulted_user_ids.0', 'clause'])->assertSessionDoesntHaveErrors('informed_user_ids.0');

        $this->post(route('responsibility-matrix.store'), $fields + [
            'responsible_user_id' => $this->manager->id, 'deputy_user_id' => $this->colleague->id, 'informed_user_ids' => [$this->colleague->id], 'clause' => '6.4',
        ])->assertSessionHasNoErrors();
        $this->assertSame([$this->colleague->id], ResponsibilityMatrixEntry::query()->where('lab_id', $this->lab->id)->sole()->informed_user_ids);
    }

    public function test_the_matrix_is_issued_as_a_controlled_document(): void
    {
        ResponsibilityMatrixEntry::factory()->create(['lab_id' => $this->lab->id, 'clause' => '7.8', 'responsible_user_id' => $this->manager->id]);

        $response = $this->get(route('responsibility-matrix.pdf'))->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $response->getContent());
        $this->actingAs($this->colleague)->get(route('responsibility-matrix.pdf'))->assertForbidden();
    }

    public function test_an_activity_is_corrected_and_archived_from_its_current_version(): void
    {
        $entry = ResponsibilityMatrixEntry::factory()->create(['lab_id' => $this->lab->id, 'activity' => 'Emitir relatórios'])->refresh();
        $opened = $entry->revision();
        $change = ['context_lab_id' => $this->lab->id, 'revision' => $opened, 'process_area' => 'Ensaios', 'activity' => 'Aprovar relatórios', 'responsible_user_id' => $this->manager->id];

        $this->put(route('responsibility-matrix.update', $entry), $change)->assertSessionHasNoErrors();
        $this->assertSame('Aprovar relatórios', $entry->refresh()->activity);
        $this->put(route('responsibility-matrix.update', $entry), [...$change, 'activity' => 'Outra'])->assertSessionHasErrors('revision');
        $this->actingAs($this->colleague)->delete(route('responsibility-matrix.destroy', $entry), ['context_lab_id' => $this->lab->id, 'revision' => $entry->revision()])->assertForbidden();

        $this->actingAs($this->manager)->delete(route('responsibility-matrix.destroy', $entry), ['context_lab_id' => $this->lab->id, 'revision' => $entry->revision()])->assertSessionHasNoErrors();
        $this->assertSoftDeleted($entry);
    }
}
