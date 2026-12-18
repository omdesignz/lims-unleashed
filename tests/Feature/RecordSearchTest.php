<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\User;
use App\Models\VAPLab;
use App\Models\VAPNonConformity;
use App\Models\VAPSampleEntry;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class RecordSearchTest extends TestCase
{
    use DatabaseTransactions;

    private VAPLab $lab;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lab = VAPLab::factory()->create();
    }

    /** @param list<string> $permissions */
    private function member(array $permissions): User
    {
        $user = User::factory()->create(['is_active' => true, 'email_verified_at' => now()]);
        foreach ($permissions as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        DB::table('lab_user')->insert(['user_id' => $user->id, 'lab_id' => $this->lab->id]);

        return $user;
    }

    public function test_guests_cannot_search_records(): void
    {
        $this->getJson(route('search.records', ['q' => 'SMP']))->assertUnauthorized();
    }

    public function test_a_scanned_code_finds_the_sample_of_the_active_laboratory_first(): void
    {
        $exact = VAPSampleEntry::factory()->create(['lab_id' => $this->lab->id, 'code' => 'RS-2026-00012', 'name' => 'Água tratada']);
        VAPSampleEntry::factory()->create(['lab_id' => $this->lab->id, 'code' => 'RS-2026-000123', 'name' => 'Água bruta']);
        VAPSampleEntry::factory()->create(['code' => 'RS-2026-00012-X', 'name' => 'Outro laboratório']);

        $groups = $this->actingAs($this->member(['view_samples']))
            ->getJson(route('search.records', ['q' => 'rs-2026-00012']))->assertOk()->json('groups');

        $this->assertSame(['Amostras'], array_column($groups, 'label'));
        $this->assertSame(['RS-2026-00012', 'RS-2026-000123'], array_column($groups[0]['items'], 'label'));
        $this->assertSame(route('vap_samples.show', $exact->id), $groups[0]['items'][0]['href']);
        $this->assertSame('Água tratada', $groups[0]['items'][0]['detail']);
    }

    public function test_groups_follow_permissions_and_wildcards_are_literal(): void
    {
        VAPSampleEntry::factory()->create(['lab_id' => $this->lab->id, 'code' => 'RSX-1', 'name' => 'Record search sample']);
        $customer = Customer::query()->first();
        $nonConformity = VAPNonConformity::query()->where('lab_id', $this->lab->id)->first();

        $viewer = $this->member([]);
        $this->actingAs($viewer)->getJson(route('search.records', ['q' => 'Record search']))->assertOk()->assertExactJson(['groups' => []]);

        $analyst = $this->member(['view_samples']);
        $this->actingAs($analyst)->getJson(route('search.records', ['q' => 'Record search']))
            ->assertOk()->assertJsonPath('groups.0.label', 'Amostras')->assertJsonCount(1, 'groups');
        $this->getJson(route('search.records', ['q' => '%%']))->assertOk()->assertExactJson(['groups' => []]);
        $this->getJson(route('search.records', ['q' => 'a']))->assertUnprocessable();

        if ($customer) {
            $labels = array_column($this->actingAs($this->member(['view_customers']))
                ->getJson(route('search.records', ['q' => mb_substr($customer->name, 0, 4)]))->assertOk()->json('groups'), 'label');
            $this->assertSame(['Clientes'], $labels);
        }

        $this->assertNull($nonConformity, 'A fresh laboratory has no nonconformities to leak.');
    }
}
