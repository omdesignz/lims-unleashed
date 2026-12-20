<?php

namespace Tests\Feature;

use App\Models\EnvironmentalCondition;
use App\Models\InventoryItem;
use App\Models\ISOActivityLog;
use App\Models\ItemCategory;
use App\Models\Role;
use App\Models\User;
use App\Models\VAPLab;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class EnvironmentalConditionsTest extends TestCase
{
    use DatabaseTransactions;

    private function verifiedAdmin(): User
    {
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole(Role::findOrCreate('admin', 'web'));
        $lab = VAPLab::factory()->create();
        DB::table('lab_user')->insert(['lab_id' => $lab->id, 'user_id' => $admin->id]);
        $this->withSession(['active_lab_id' => $lab->id]);

        return $admin;
    }

    public function test_admin_can_open_environmental_conditions_page(): void
    {
        $this->actingAs($this->verifiedAdmin())
            ->get(route('environmental-conditions.index'))
            ->assertOk();
    }

    public function test_admin_can_store_environmental_condition_record(): void
    {
        $user = $this->verifiedAdmin();

        $this->actingAs($user)
            ->post(route('environmental-conditions.store'), [
                'area' => 'Sala de preparação',
                'location' => 'Laboratório A',
                'recorded_at' => now()->format('Y-m-d H:i:s'),
                'temperature_c' => 22.5,
                'humidity_percent' => 44.3,
                'temperature_min_c' => 18,
                'temperature_max_c' => 25,
                'humidity_min_percent' => 35,
                'humidity_max_percent' => 60,
                'notes' => 'Condição estável durante o turno da manhã.',
            ])
            ->assertRedirect(route('environmental-conditions.index'))
            ->assertSessionHasNoErrors();

        $record = EnvironmentalCondition::query()
            ->where('area', 'Sala de preparação')
            ->latest('id')
            ->first();

        $this->assertNotNull($record);
        $this->assertSame('within_limits', $record->status);
        $this->assertSame($user->id, $record->recorded_by_id);
    }

    public function test_missing_limits_are_not_approvals_and_an_excursion_takes_precedence(): void
    {
        $this->actingAs($this->verifiedAdmin());
        $labId = session('active_lab_id');
        $values = [
            ['temperature_c' => '0'],
            ['pressure_kpa' => 0, 'co2_ppm' => 0],
            ['temperature_c' => '20,5', 'temperature_min_c' => 20, 'humidity_percent' => 0],
            ['temperature_c' => -1, 'temperature_min_c' => 0, 'humidity_percent' => 50],
            ['humidity_percent' => 0, 'humidity_min_percent' => 0, 'humidity_max_percent' => 0],
        ];
        foreach ($values as $index => $fields) {
            $this->post(route('environmental-conditions.store'), $fields + [
                'area' => 'Sala '.$index,
                'recorded_at' => now()->subMinute()->format('Y-m-d\TH:i'),
            ])->assertRedirect(route('environmental-conditions.index'))->assertSessionHasNoErrors();
        }
        $this->assertSame(['pending', 'pending', 'pending', 'critical', 'within_limits'],
            EnvironmentalCondition::where('lab_id', $labId)->orderBy('id')->pluck('status')->all());
        $this->get(route('environmental-conditions.index', ['status' => 'pending', 'search' => 'sala', 'per_page' => 2]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('stats.total', 5)->where('stats.critical', 1)->where('stats.pending', 3)
                ->where('stats.within_limits', 1)->where('conditions.total', 3)->has('conditions.data', 2)
                ->where('conditions.data.0.temperature_c', '20.50')->where('conditions.data.0.area', 'Sala 2')->where('conditions.data.0.history.0.event', 'created'));
    }

    public function test_environmental_validation_rejects_incomplete_contradictory_or_lossy_readings(): void
    {
        $this->actingAs($this->verifiedAdmin());
        $url = route('environmental-conditions.store');
        $reading = ['area' => 'Sala A', 'recorded_at' => now()->format('Y-m-d\TH:i')];

        $this->postJson($url, $reading)->assertUnprocessable()->assertJsonValidationErrors('temperature_c');
        $this->postJson($url, $reading + ['temperature_min_c' => 1, 'humidity_max_percent' => 100, 'pressure_kpa' => 3])
            ->assertJsonValidationErrors(['temperature_c', 'humidity_percent']);
        $this->postJson($url, $reading + [
            'temperature_c' => 7, 'temperature_min_c' => -5, 'temperature_max_c' => -6,
            'humidity_percent' => 50, 'humidity_min_percent' => 60, 'humidity_max_percent' => 30,
        ])->assertJsonValidationErrors(['temperature_max_c', 'humidity_max_percent']);
        $this->postJson($url, [
            'temperature_c' => '10000.00', 'humidity_percent' => 101, 'pressure_kpa' => '1.001', 'co2_ppm' => '-1',
            'recorded_at' => now()->addDay()->format('Y-m-d\TH:i'), 'context_lab_id' => -1,
        ] + $reading)->assertJsonValidationErrors(['temperature_c', 'humidity_percent', 'pressure_kpa', 'co2_ppm', 'recorded_at', 'context_lab_id']);
        $this->postJson($url, $reading + ['temperature_c' => 0], ['X-Inertia' => 'true'])->assertJsonValidationErrors('context_lab_id');
        $this->getJson(route('environmental-conditions.index', ['per_page' => 0, 'status' => 'other', 'search' => ['q']]))
            ->assertJsonValidationErrors(['per_page', 'status', 'search']);
        $this->assertDatabaseMissing('environmental_conditions', ['lab_id' => session('active_lab_id')]);
    }

    public function test_corrections_retain_original_author_precision_and_reason_even_after_archiving(): void
    {
        $operator = $this->verifiedAdmin();
        $this->actingAs($operator);
        $labId = session('active_lab_id');
        $reading = ['area' => 'Sala B', 'recorded_at' => '2023-01-01T00:04:43', 'temperature_c' => '2.45', 'temperature_max_c' => 3];
        $this->post(route('environmental-conditions.store'), $reading)->assertRedirect()->assertSessionHasNoErrors();
        $condition = EnvironmentalCondition::where('lab_id', $labId)->sole();

        $editor = User::factory()->create(['is_active' => true]);
        $editor->assignRole('admin');
        DB::table('lab_user')->insert(['user_id' => $editor->id, 'lab_id' => $labId]);
        $this->actingAs($editor);

        $update = route('environmental-conditions.update', $condition);
        $archive = route('environmental-conditions.destroy', $condition);
        $this->putJson($update, [
            'area' => 'Sala B', 'recorded_at' => '2023-01-01T00:04', 'temperature_min_c' => '5,00',
            'reason' => 'Verificação', 'revision' => $condition->revision(),
        ])->assertJsonValidationErrors('temperature_max_c');
        $this->putJson($update, $reading)->assertJsonValidationErrors(['reason', 'revision']);
        $this->deleteJson($archive)->assertJsonValidationErrors(['reason', 'revision']);
        $fields = [
            'reason' => 'Transcrição incorrecta', 'revision' => $condition->revision(), 'temperature_c' => '3.45',
            'recorded_at' => '2023-01-01T00:04', 'recorded_by_id' => $editor->id, 'status' => 'within_limits',
        ] + $reading;
        $this->put($update, $fields)->assertRedirect()->assertSessionHasNoErrors();
        $condition->refresh();
        $this->assertSame('2023-01-01 00:04:43', $condition->recorded_at->toDateTimeString());
        $this->assertSame('critical', $condition->status);
        $this->assertSame($operator->id, $condition->recorded_by_id);
        $this->putJson($update, $fields)->assertJsonValidationErrors('revision');
        $this->deleteJson($archive, $fields)->assertJsonValidationErrors('revision');
        $this->putJson($update, ['revision' => $condition->revision()] + $fields)->assertJsonValidationErrors('reason');
        $this->delete($archive, ['reason' => 'Duplicação da leitura', 'revision' => $condition->revision()])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSoftDeleted($condition);
        $this->putJson($update, $fields)->assertNotFound();
        $this->get(route('environmental-conditions.index'))->assertInertia(fn (Assert $page) => $page
            ->has('conditions.data', 0)->where('stats.total', 0)->where('stats.critical', 0));
        $this->get(route('environmental-conditions.index', ['status' => 'archived']))
            ->assertInertia(fn (Assert $page) => $page
                ->has('conditions.data', 1)->has('conditions.data.0.history', 3)
                ->where('conditions.data.0.recorded_by', $operator->name)
                ->where('conditions.data.0.history.0.reason', 'Duplicação da leitura')
                ->where('conditions.data.0.history.1.by', $editor->name)
                ->where('conditions.data.0.history.1.reason', 'Transcrição incorrecta')
                ->where('conditions.data.0.history.1.changes.temperature_c', ['2.45', '3.45'])
                ->where('conditions.data.0.history.2.by', $operator->name));
        $this->assertContains(EnvironmentalCondition::LOG, ISOActivityLog::RETAINED_LOGS);
        $correction = $condition->history()->withoutGlobalScopes()->where('event', 'updated')->sole();
        $this->getJson(route('systemactivity.show', $correction->id))->assertOk()->assertJsonPath('activity.is_retained', true);
        $this->delete(route('systemactivity.destroy', $correction->id))->assertStatus(409);
        $peer = VAPLab::factory()->create();
        DB::table('lab_user')->insert(['user_id' => $editor->id, 'lab_id' => $peer->id]);
        $this->withSession(['active_lab_id' => $peer->id])->get(route('environmental-conditions.index', ['status' => 'archived']))
            ->assertInertia(fn (Assert $page) => $page->has('conditions.data', 0));
        $this->getJson(route('systemactivity.show', $correction->id))->assertNotFound();
    }

    public function test_missing_audit_evidence_or_authority_blocks_the_entire_change(): void
    {
        $operator = $this->verifiedAdmin();
        $this->actingAs($operator);
        $labId = session('active_lab_id');
        $reading = ['area' => 'Sala C', 'recorded_at' => now()->toDateTimeString(), 'co2_ppm' => '0'];
        $url = route('environmental-conditions.store');
        activity()->disableLogging();
        $this->post($url, $reading)->assertSessionHasErrors('history');
        $this->assertDatabaseMissing('environmental_conditions', ['lab_id' => $labId]);
        activity()->enableLogging();
        $this->post($url, $reading)->assertRedirect()->assertSessionHasNoErrors();
        $record = EnvironmentalCondition::where('lab_id', $labId)->sole();
        $archive = route('environmental-conditions.destroy', $record);
        $payload = ['reason' => 'Registo em duplicado', 'revision' => $record->revision()];
        ISOActivityLog::creating(function (ISOActivityLog $entry): void {
            if ($entry->log_name === EnvironmentalCondition::LOG) {
                $entry->properties = collect(['lab_id' => -1]);
            }
        });
        $this->delete($archive, $payload)->assertSessionHasErrors('history');
        $this->put(route('environmental-conditions.update', $record), $payload + ['area' => 'Sala D'] + $reading)
            ->assertSessionHasErrors('history');
        $this->assertFalse($record->refresh()->trashed());
        $this->assertSame('Sala C', $record->area);
        $this->assertSame('created', $record->history()->withoutGlobalScopes()->sole()->event);
        $this->get(route('environmental-conditions.index'))->assertInertia(fn (Assert $page) => $page
            ->has('conditions.data.0.history', 1)->where('conditions.data.0.history.0.event', 'created'));

        $this->withSession(['impersonate' => $operator->id])->get(route('environmental-conditions.index'))
            ->assertInertia(fn (Assert $page) => $page->where('canSign', false));
        $this->post($url, $reading)->assertForbidden();
        $this->delete($archive, $payload)->assertForbidden();
    }

    public function test_monitored_areas_lead_with_the_ones_that_need_attention_and_stay_inside_the_laboratory(): void
    {
        $this->actingAs($this->verifiedAdmin());
        $lab = session('active_lab_id');
        $limits = ['temperature_min_c' => 2, 'temperature_max_c' => 8];

        $this->reading($lab, 'Sala estável', now()->subHour(), ['temperature_c' => 5, ...$limits]);
        $this->reading($lab, 'Câmara fria', now()->subDays(40), ['temperature_c' => 12, ...$limits]);
        $this->reading($lab, 'Câmara fria', now()->subDays(2), ['temperature_c' => 4.25, 'location' => 'Cave', ...$limits]);
        $this->reading($lab, 'Câmara fria', now()->subHour(), ['temperature_c' => 9.3, 'location' => 'Armazém', ...$limits]);
        $this->reading($lab, 'Sala de balanças', now()->subDays(3), ['temperature_c' => 6, ...$limits]);
        $this->reading($lab, 'Recepção', now()->subHours(2), ['temperature_c' => 24]);
        $this->reading($lab, 'Sala antiga', now()->subDays(200), ['temperature_c' => 20, ...$limits]);
        $this->reading(VAPLab::factory()->create()->id, 'Outro laboratório', now(), ['temperature_c' => 99, ...$limits]);

        $this->get(route('environmental-conditions.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('period', 30)
            ->has('areas', 5)
            ->where('areas.0.area', 'Câmara fria')
            ->where('areas.0.state', 'critical')
            ->where('areas.0.location', 'Armazém')
            ->where('areas.0.latest.temperature_c', '9.30')
            ->where('areas.0.limits.temperature_max_c', '8.00')
            ->where('areas.0.readings', 2)
            ->where('areas.0.excursions', 1)
            ->where('areas.0.compliance', 50)
            ->where('areas.0.range.temperature', ['4.25', '9.30'])
            ->where('areas.0.trend.0.temperature', 4.25)
            ->where('areas.0.trend.1.status', 'critical')
            ->where('areas.1.state', 'late')
            ->where('areas.2.state', 'pending')
            ->where('areas.2.compliance', null)
            ->where('areas.3.state', 'within_limits')
            ->where('areas.4.state', 'idle')
            ->has('areas.4.trend', 0));

        $this->get(route('environmental-conditions.index', ['period' => 90]))
            ->assertInertia(fn (Assert $page) => $page->where('areas.0.readings', 3)->where('areas.0.excursions', 2));
        $this->get(route('environmental-conditions.index', ['period' => 12]))->assertSessionHasErrors('period');
    }

    public function test_readings_can_be_narrowed_to_an_area_and_dates_and_exported(): void
    {
        $this->actingAs($this->verifiedAdmin());
        $lab = session('active_lab_id');
        $this->reading($lab, 'Câmara fria', now()->subDays(10), ['temperature_c' => 3]);
        $this->reading($lab, 'Câmara fria', now()->subDay(), ['temperature_c' => 4.5, 'notes' => '=1+1']);
        $this->reading($lab, 'Câmara fria 2', now()->subDay(), ['temperature_c' => 5]);
        $this->reading(VAPLab::factory()->create()->id, 'Câmara fria', now()->subDay(), ['temperature_c' => 6]);
        $filters = ['area' => 'Câmara fria', 'from' => now()->subDays(2)->toDateString(), 'to' => now()->toDateString()];

        $this->get(route('environmental-conditions.index', $filters))->assertInertia(fn (Assert $page) => $page
            ->has('conditions.data', 1)
            ->where('conditions.data.0.temperature_c', '4.50')
            ->where('filters.area', 'Câmara fria'));

        $response = $this->get(route('environmental-conditions.export', $filters))->assertOk();
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $sheet = IOFactory::load($response->baseResponse->getFile()->getPathname())->getActiveSheet();
        $this->assertSame(2, $sheet->getHighestDataRow());
        $this->assertContains('Câmara fria', $sheet->rangeToArray('A2:O2')[0]);
        $this->assertContains('=1+1', array_map(strval(...), $sheet->rangeToArray('A2:O2', formatData: false, calculateFormulas: false)[0]));

        $this->get(route('environmental-conditions.index', ['from' => '2026-02-02', 'to' => '2026-01-01']))->assertSessionHasErrors('to');
    }

    public function test_readers_without_permission_cannot_export_readings(): void
    {
        $this->verifiedAdmin();
        $user = User::factory()->create(['is_active' => true]);
        DB::table('lab_user')->insert(['lab_id' => session('active_lab_id'), 'user_id' => $user->id]);

        $this->actingAs($user)->get(route('environmental-conditions.export'))->assertForbidden();
    }

    /** @param array<string, mixed> $values */
    private function reading(int $lab, string $area, \DateTimeInterface $at, array $values): EnvironmentalCondition
    {
        $record = new EnvironmentalCondition(['area' => $area, 'recorded_at' => $at->format('Y-m-d H:i:s'), ...$values]);
        $record->forceFill(['lab_id' => $lab, 'status' => $record->evaluateStatus()])->save();

        return $record;
    }

    public function test_inventory_item_reports_metrology_hold_when_controls_are_overdue(): void
    {
        $user = $this->verifiedAdmin();
        $category = ItemCategory::query()->create(['name' => 'Metrology equipment']);

        $item = InventoryItem::query()->create([
            'lab_id' => DB::table('lab_user')->where('user_id', $user->id)->value('lab_id'),
            'name' => 'Equipamento metrológico '.uniqid(),
            'category_id' => $category->id,
            'next_calibration_date' => now()->subDay()->toDateString(),
            'metrology_review_due_at' => now()->subDay()->toDateString(),
            'metrological_uncertainty_value' => 0.125,
            'metrological_uncertainty_unit' => 'mg/L',
            'metrological_traceability_reference' => 'CERT-ISO-17025-001',
        ]);

        $this->assertSame('hold', $item->fresh()->metrology_status);
        $this->assertFalse($item->fresh()->is_metrologically_ready);
    }
}
