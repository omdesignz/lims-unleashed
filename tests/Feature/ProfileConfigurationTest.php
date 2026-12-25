<?php

namespace Tests\Feature;

use App\Models\AnalysisCategory;
use App\Models\Department;
use App\Models\Formula;
use App\Models\Matrix;
use App\Models\Parameter;
use App\Models\Profile;
use App\Models\ResultCategory;
use App\Models\TaxExemption;
use App\Models\TaxType;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ProfileConfigurationTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole(Role::findOrCreate('admin', 'web'));
        $this->actingAs($user);
    }

    public function test_profile_configuration_can_be_created_edited_and_found_on_postgresql(): void
    {
        $payload = $this->profilePayload();

        $this->from(route('profiles.create'))->post(route('profiles.store'), $payload)
            ->assertRedirect()->assertSessionHasNoErrors();
        $profile = Profile::query()->where('code', 'PROFILE-CONFIG')->firstOrFail();
        $this->assertSame('mg/L', $profile->parameters->first()->pivot->unit_label);
        $this->assertSame(42.5, $profile->price_based_on_parameters);
        $this->get(route('profiles.edit', $profile))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Profiles/Edit')->where('record.parameters.0.optimal_analysis_time', '24 h'));
        $lookup = $this->getJson(route('profiles.getProfile', ['q' => $profile->code]))
            ->assertOk()->assertJsonCount(1)->assertJsonPath('0.active_parameter_count', 1);
        $this->assertSame(42.5, (float) $lookup->json('0.parameters_price'));

        $payload['parameters'][0]['count'] = false;
        $payload['parameters'][0]['ref_val_origin'] = 'Updated procedure';
        $this->put(route('profiles.update', $profile), $payload)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(0.0, $profile->fresh()->price_based_on_parameters);
        $this->assertSame('Updated procedure', $profile->fresh()->parameters->first()->pivot->ref_val_origin);
        $this->assertFalse($profile->fresh()->parameters->first()->pivot->accredited);
        $this->assertNull($profile->fresh()->parameters->first()->pivot->uncertainty_coverage_factor);

        $payload['parameters'][0]['accredited'] = true;
        $payload['parameters'][0]['subcontractor'] = '  Laboratório externo  ';
        $payload['parameters'][0]['uncertainty_coverage_factor'] = '1,96';
        $this->put(route('profiles.update', $profile), $payload)->assertRedirect()->assertSessionHasNoErrors();
        $pivot = $profile->fresh()->parameters->first()->pivot;
        $this->assertTrue($pivot->accredited);
        $this->assertSame('Laboratório externo', $pivot->subcontractor);
        $this->assertSame('1.96', $pivot->uncertainty_coverage_factor);
        $this->get(route('profiles.edit', $profile))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('record.parameters.0.accredited', true)
            ->where('record.parameters.0.subcontractor', 'Laboratório externo')
            ->where('record.parameters.0.uncertainty_coverage_factor', '1.96'));

        $payload['parameters'][0]['uncertainty_coverage_factor'] = '0.5';
        $this->put(route('profiles.update', $profile), $payload)->assertSessionHasErrors('parameters.0.uncertainty_coverage_factor');
        $lookup = $this->getJson(route('profiles.getProfile', ['q' => $profile->code]))
            ->assertOk()->assertJsonCount(1)->assertJsonPath('0.total_parameter_count', 1);
        $this->assertSame(0.0, (float) $lookup->json('0.parameters_price'));
    }

    public function test_profile_update_replaces_parameter_selection_and_preserves_other_profiles(): void
    {
        $payload = $this->profilePayload();
        $this->post(route('profiles.store'), $payload)->assertSessionHasNoErrors();
        $profile = Profile::query()->where('code', $payload['code'])->firstOrFail();
        $originalParameterId = $payload['parameters'][0]['parameter_id']['value'];
        $otherProfile = Profile::query()->create(['name' => 'Other profile']);
        $otherProfile->parameters()->attach($originalParameterId);
        $replacement = Parameter::query()->create(['name' => 'Replacement parameter', 'price' => 15, 'active' => true]);
        $payload['parameters'][0]['parameter_id'] = ['value' => $replacement->id, 'label' => $replacement->name];

        $this->put(route('profiles.update', $profile), $payload)->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame([$replacement->id], $profile->fresh()->parameters->modelKeys());
        $this->assertSame(15.0, $profile->fresh()->price_based_on_parameters);
        $this->assertSame([$originalParameterId], $otherProfile->fresh()->parameters->modelKeys());
        $this->assertDatabaseMissing('parameter_profile', ['profile_id' => $profile->id, 'parameter_id' => $originalParameterId]);
    }

    public function test_invalid_configuration_references_return_validation_errors_without_partial_writes(): void
    {
        $payload = $this->profilePayload();
        $this->post(route('profiles.store'), $payload)->assertSessionHasNoErrors();
        $profile = Profile::query()->where('code', $payload['code'])->firstOrFail();
        $originalUnitId = $profile->parameters->first()->pivot->unit_id;
        $fields = ['unit_id', 'protocol_id', 'nwp_id', 'standard_id'];
        foreach ($fields as $field) {
            $payload['parameters'][0][$field] = ['value' => -1, 'label' => 'Missing reference'];
        }
        $payload['name'] = 'Must not be saved';
        $errors = array_map(fn (string $field): string => 'parameters.0.'.$field, $fields);

        $this->putJson(route('profiles.update', $profile), $payload)->assertUnprocessable()->assertJsonValidationErrors($errors);
        $this->assertNotSame($payload['name'], $profile->fresh()->name);
        $this->assertSame($originalUnitId, $profile->fresh()->parameters->first()->pivot->unit_id);

        $payload['code'] = 'INVALID-PROFILE';
        $this->postJson(route('profiles.store'), $payload)->assertUnprocessable()->assertJsonValidationErrors($errors);
        $this->assertDatabaseMissing('profiles', ['code' => $payload['code']]);
    }

    public function test_optional_selectors_can_be_cleared_but_duplicate_parameters_are_rejected(): void
    {
        $payload = $this->profilePayload();
        foreach (['protocol_id', 'nwp_id', 'standard_id', 'formula_id'] as $field) {
            $payload['parameters'][0][$field] = ['value' => null, 'label' => ''];
        }
        $this->post(route('profiles.store'), $payload)->assertSessionHasNoErrors();
        $profile = Profile::query()->where('code', $payload['code'])->firstOrFail();
        $pivot = $profile->parameters->first()->pivot;
        foreach (['protocol', 'nwp', 'standard', 'formula'] as $field) {
            $this->assertNull($pivot->{$field.'_id'});
            $this->assertNull($pivot->{$field.'_label'});
        }

        $payload['parameters'][] = $payload['parameters'][0];
        $this->putJson(route('profiles.update', $profile), $payload)
            ->assertUnprocessable()->assertJsonValidationErrors('parameters');
        $this->assertCount(1, $profile->fresh()->parameters);
    }

    public function test_profile_codes_remain_unique_when_creating_and_updating(): void
    {
        $payload = $this->profilePayload();
        $this->post(route('profiles.store'), $payload)->assertSessionHasNoErrors();
        $profile = Profile::query()->where('code', $payload['code'])->firstOrFail();

        $this->postJson(route('profiles.store'), $payload)
            ->assertUnprocessable()->assertJsonValidationErrors('code');

        $otherProfile = Profile::query()->create(['name' => 'Other profile', 'code' => 'OTHER-PROFILE']);
        $payload['code'] = $otherProfile->code;
        $this->putJson(route('profiles.update', $profile), $payload)
            ->assertUnprocessable()->assertJsonValidationErrors('code');

        $this->assertSame('PROFILE-CONFIG', $profile->fresh()->code);
    }

    public function test_profile_lookup_excludes_inactive_deleted_and_uncounted_parameters_from_price(): void
    {
        $payload = $this->profilePayload();
        $this->post(route('profiles.store'), $payload)->assertSessionHasNoErrors();
        $profile = Profile::query()->where('code', $payload['code'])->firstOrFail();
        foreach ([['active' => false], ['active' => true], ['active' => true], ['active' => true]] as $index => $attributes) {
            $parameter = Parameter::query()->create(['name' => 'Excluded parameter '.$index, 'price' => 100, ...$attributes]);
            $profile->parameters()->attach($parameter->id, ['count' => $index !== 2]);
            if ($index === 1) {
                $parameter->delete();
            }
            if ($index === 3) {
                DB::table('parameter_profile')->where('profile_id', $profile->id)
                    ->where('parameter_id', $parameter->id)->update(['deleted_at' => now()]);
            }
        }

        $lookup = $this->getJson(route('profiles.getProfile', ['q' => $profile->code]))
            ->assertOk()->assertJsonCount(1)
            ->assertJsonPath('0.total_parameter_count', 4)
            ->assertJsonPath('0.active_parameter_count', 2);
        $this->assertSame(42.5, (float) $lookup->json('0.parameters_price'));

        $profile->delete();
        $this->getJson(route('profiles.getProfile', ['q' => $profile->code]))->assertOk()->assertJsonCount(0);
    }

    public function test_configuration_migration_preserves_legacy_labels_in_both_directions(): void
    {
        $migration = require database_path('migrations/2026_09_27_155434_align_parameter_profile_configuration_fields.php');
        $migration->down();
        $id = DB::table('parameter_profile')->insertGetId([
            'unit' => 'mg/L', 'standard' => 'ISO legacy', 'nwp' => 'NWP-1', 'category' => 'Numeric', 'method' => 'Legacy method',
        ]);
        $migration->up();
        $row = DB::table('parameter_profile')->find($id);
        $this->assertSame('mg/L', $row->unit_label);
        $this->assertSame('ISO legacy', $row->standard_label);
        $this->assertSame('NWP-1', $row->nwp_label);
        $this->assertSame('Numeric', $row->category_label);
        $this->assertSame('Legacy method', $row->method);
        $this->assertNull($row->formula_label);
        $migration->down();
        $this->assertSame('mg/L', DB::table('parameter_profile')->find($id)->unit);
        $migration->up();
    }

    private function profilePayload(): array
    {
        $category = AnalysisCategory::query()->create(['name' => 'Chemistry', 'department_id' => Department::factory()->create()->id]);
        $resultCategory = ResultCategory::query()->create(['name' => 'Numeric result']);
        $unit = Unit::query()->create(['code' => 'mg/L']);
        $parameter = Parameter::query()->create(['name' => 'Profile test parameter', 'price' => 42.5, 'active' => true]);

        return [
            'name' => 'Profile configuration regression', 'code' => 'PROFILE-CONFIG',
            'category_id' => ['value' => $category->id, 'label' => $category->name],
            'parameters' => [[
                'parameter_id' => ['value' => $parameter->id, 'label' => $parameter->name],
                'unit_id' => ['value' => $unit->id, 'label' => $unit->code],
                'category_id' => ['value' => $resultCategory->id, 'label' => $resultCategory->name],
                'min_ref_value' => '0', 'max_ref_value' => '10', 'count' => true,
                'optimal_analysis_time' => '24 h', 'ref_val_origin' => 'Validated procedure',
                'extra_data' => ['temperature' => '20 C'],
            ]],
        ];
    }

    public function test_profile_price_and_labels_come_from_live_references_and_retired_links_do_not_count(): void
    {
        $payload = $this->profilePayload();
        $payload['price'] = 9999;
        $payload['parameters'][0]['unit_id']['label'] = 'Outdated';
        $payload['parameters'][0]['category_id']['label'] = 'Outdated';
        $this->post(route('profiles.store'), $payload)->assertSessionHasNoErrors();
        $profile = Profile::query()->where('code', $payload['code'])->firstOrFail();
        $this->assertSame(42.5, (float) $profile->price);
        $this->assertSame('mg/L', $profile->parameters->sole()->pivot->unit_label);
        $this->assertSame('Numeric result', $profile->parameters->sole()->pivot->category_label);
        $payload['parameters'][0]['count'] = false;
        $this->put(route('profiles.update', $profile), $payload)->assertSessionHasNoErrors();
        $this->assertSame(0.0, (float) $profile->fresh()->price);
        DB::table('parameter_profile')->where('profile_id', $profile->id)->update(['deleted_at' => now(), 'count' => true]);
        $this->assertSame(0.0, $profile->fresh()->price_based_on_parameters);
        $this->assertCount(0, $profile->fresh()->parameters);
        $this->assertCount(0, $profile->parameters->sole()->profiles);
    }

    public function test_archived_selectors_are_invalid_and_a_profile_cannot_split_a_live_matrix_across_departments(): void
    {
        $payload = $this->profilePayload();
        $this->post(route('profiles.store'), $payload)->assertSessionHasNoErrors();
        $profile = Profile::query()->where('code', $payload['code'])->firstOrFail();
        $other = Profile::query()->create(['name' => 'Outro', 'code' => 'PR-002', 'category_id' => $profile->category_id]);
        $matrix = Matrix::query()->create(['description' => 'Sólidos', 'code' => 'MA-01']);
        $matrix->profiles()->attach([$profile->id, $other->id]);
        $category = AnalysisCategory::query()->create(['name' => 'Física', 'department_id' => Department::factory()->create()->id]);
        $payload['category_id'] = $category->id;
        $this->putJson(route('profiles.update', $profile), $payload)->assertUnprocessable()->assertJsonValidationErrors('category_id');
        $this->putJson(route('profiles.update', $profile), array_replace($payload, ['category_id' => null]))
            ->assertUnprocessable()->assertJsonValidationErrors('category_id');
        $matrix->profiles()->updateExistingPivot($other->id, ['deleted_at' => now()]);
        $this->put(route('profiles.update', $profile), $payload)->assertSessionHasNoErrors();
        $this->assertSame($category->id, $profile->fresh()->category_id);
        $profile->parameters->sole()->delete();
        Unit::query()->findOrFail($payload['parameters'][0]['unit_id']['value'])->delete();
        $this->putJson(route('profiles.update', $profile), $payload)->assertUnprocessable()
            ->assertJsonValidationErrors(['parameters.0.unit_id', 'parameters.0.parameter_id']);
    }

    public function test_catalogues_cross_filter_and_search_active_links_in_both_directions(): void
    {
        $payload = $this->profilePayload();
        $this->post(route('profiles.store'), $payload)->assertSessionHasNoErrors();
        $profile = Profile::query()->where('code', $payload['code'])->firstOrFail();
        $parameter = $profile->parameters->sole();
        $parameter->update(['name' => 'LAB Teste de Cor', 'code' => 'QA-COR-87']);
        $matrix = Matrix::query()->create(['code' => 'QA-MAT-3457', 'description' => 'Matriz da Unidade']);
        $matrix->profiles()->attach($profile);
        $get = fn (string $route, array $query): array => $this->get(route($route.'.index', $query))->assertOk()->viewData('page')['props']['record']['data'];
        $this->assertSame([$matrix->id], array_column($get('matrixes', ['search' => 'qa-cor-87']), 'id'));
        $this->assertSame([$matrix->id], array_column($get('matrixes', ['profile' => $profile->id]), 'id'));
        $this->assertSame([$profile->id], array_column($get('profiles', ['search' => 'qa-mat-3457']), 'id'));
        $this->assertSame([$profile->id], array_column($get('profiles', ['parameter' => $parameter->id, 'matrix' => $matrix->id]), 'id'));
        $matrixRow = $get('matrixes', ['profile' => $profile->id])[0];
        $this->assertSame(1, $matrixRow['profiles'][0]['active_parameters_count']);
        $this->assertArrayNotHasKey('parameters', $matrixRow['profiles'][0]);
        $this->assertSame(42.5, (float) $matrixRow['price']);
        $this->assertArrayNotHasKey('parameters', $get('profiles', ['matrix' => $matrix->id])[0]);
        $this->assertSame(1, $get('profiles', ['matrix' => $matrix->id])[0]['active_parameters_count']);
        $this->assertSame(1, $get('profiles', ['matrix' => $matrix->id])[0]['matrixes_count']);
        $this->assertSame([$parameter->id], array_column($get('parameters', ['profile' => $profile->id]), 'id'));
        $this->assertSame(1, $get('parameters', ['search' => 'profile-config'])[0]['profiles_count']);
        $this->getJson(route('profiles.getProfile', ['q' => 'teste de cor', 'for_matrix' => 1]))
            ->assertOk()->assertJsonPath('0.parameters.0.name', $parameter->name);
        $this->getJson(route('profiles.getProfile', ['q' => 'qa-cor-87', 'for_matrix' => 1]))
            ->assertOk()->assertJsonCount(1)->assertJsonPath('0.id', $profile->id);
        $this->getJson(route('parameters.getParameter', ['q' => 'qa-cor-87']))->assertOk()->assertJsonCount(1);
        $parameter->delete();
        $this->getJson(route('parameters.getParameter', ['q' => 'qa-cor-87']))->assertOk()->assertJsonCount(0);
        $this->getJson(route('profiles.getProfile', ['q' => $profile->code, 'for_matrix' => 1]))->assertOk()->assertJsonCount(0);
        $this->assertSame([$profile->id], array_column($get('profiles', ['filter' => 'incomplete', 'matrix' => $matrix->id]), 'id'));
        $matrix->delete();
        $this->getJson(route('matrixes.getMatrix', ['q' => $matrix->code]))->assertOk()->assertJsonCount(0);
        $this->assertSame([$profile->id], array_column($get('profiles', ['filter' => 'unlinked', 'search' => $profile->code]), 'id'));
    }

    public function test_parameter_save_derives_the_current_rate_and_drops_inapplicable_formula_and_exemption(): void
    {
        $tax = TaxType::query()->create([
            'name' => 'Taxa catálogo', 'percent' => 14, 'compound_tax' => false, 'collective_tax' => false, 'user_id' => auth()->id(),
        ]);
        $payload = [
            'name' => 'Optical reading QA-001', 'code' => 'OPTICAL-001', 'price' => '110',
            'active' => true, 'charge_tax' => true, 'tax_id' => ['value' => $tax->id, 'percent' => 100],
            'withhold_tax' => false, 'requires_calculation' => false, 'formula_expression' => 'Antiga expressão',
            'formula_id' => 999, 'exemption_id' => ['label' => 'Stale', 'value' => 999],
        ];
        $this->post(route('parameters.store'), $payload)->assertSessionHasNoErrors();
        $parameter = Parameter::query()->where('code', $payload['code'])->sole();
        $this->assertSame(14.0, (float) $parameter->tax_percentage);
        $this->assertNull($parameter->formula_id);
        $this->assertEmpty($parameter->formula_expression);
        $this->assertNull($parameter->exemption_id);
        $tax->delete();
        $this->putJson(route('parameters.update', $parameter), $payload)->assertUnprocessable()->assertJsonValidationErrors('tax_id');
    }

    public function test_create_screens_carry_the_selected_catalogue_records_and_explain_unavailable_ones(): void
    {
        $payload = $this->profilePayload();
        $this->post(route('profiles.store'), $payload)->assertSessionHasNoErrors();
        $profile = Profile::query()->where('code', $payload['code'])->sole();
        $parameter = $profile->parameters->sole();
        $inactive = Parameter::query()->create(['name' => 'Inactivo', 'active' => false]);
        $archived = Parameter::query()->create(['name' => 'Arquivado', 'active' => true]);
        $archived->delete();
        $selection = $this->get(route('profiles.create', [
            'parameters' => [$inactive->id, $parameter->id, $archived->id],
        ]))->assertOk()->viewData('page')['props'];
        $this->assertSame(2, $selection['unavailable']);
        $this->assertSame([$parameter->id], array_column($selection['selection'], 'id'));
        $this->assertSame(42.5, (float) $selection['selection'][0]['price']);

        $unconfigured = Profile::query()->create(['name' => 'Sem parâmetros', 'code' => 'UNCONFIGURED', 'category_id' => $profile->category_id]);
        $selection = $this->get(route('matrixes.create', [
            'profiles' => [$unconfigured->id, $profile->id],
        ]))->assertOk()->viewData('page')['props'];
        $this->assertSame(1, $selection['unavailable']);
        $this->assertCount(1, $selection['selection']);
        $option = $selection['selection'][0]['profile_id'];
        $this->assertSame($profile->id, $option['value']);
        $this->assertSame($profile->type->department_id, $option['department_id']);
        $this->assertSame([$parameter->id], array_column($option['parameters'], 'id'));
        $this->getJson(route('profiles.create', ['parameters' => [$parameter->id, $parameter->id]]))
            ->assertUnprocessable()->assertJsonValidationErrors('parameters.1');
        $this->getJson(route('matrixes.create', ['profiles' => ['bad' => $profile->id]]))
            ->assertUnprocessable()->assertJsonValidationErrors('profiles');
    }

    public function test_reuse_copies_only_live_classifications_and_never_approvals_limits_or_commercial_exceptions(): void
    {
        $payload = $this->profilePayload();
        $payload['parameters'][0]['accredited'] = true;
        $payload['parameters'][0]['subcontractor'] = 'Histórico';
        $payload['parameters'][0]['count'] = false;
        $this->post(route('profiles.store'), $payload)->assertSessionHasNoErrors();
        $profile = Profile::query()->where('code', $payload['code'])->sole();
        $parameter = $profile->parameters->sole();
        $retired = Parameter::query()->create(['name' => 'Retirado', 'active' => false]);
        $profile->parameters()->attach($retired);
        $url = route('profiles.create', ['from_profile' => $profile->id]);
        $props = $this->get($url)->assertOk()->viewData('page')['props'];
        $this->assertSame(1, $props['unavailable']);
        $this->assertSame($profile->name, $props['baseProfile']['name']);
        $this->assertSame($profile->category_id, $props['baseProfile']['category_id']['value']);
        $this->assertSame([$parameter->id], array_column($props['selection'], 'id'));
        $this->assertSame($payload['parameters'][0]['unit_id'], $props['selection'][0]['unit_id']);
        $this->assertSame($payload['parameters'][0]['category_id'], $props['selection'][0]['category_id']);
        foreach (['id', 'accredited', 'min_ref_value', 'max_ref_value', 'protocol_id', 'count', 'subcontractor', 'extra_data', 'pivot'] as $field) {
            $this->assertArrayNotHasKey($field, $props['baseProfile']);
            if ($field !== 'id') {
                $this->assertArrayNotHasKey($field, $props['selection'][0]);
            }
        }
        Unit::query()->findOrFail($parameter->pivot->unit_id)->delete();
        $this->assertNull($this->get($url)->viewData('page')['props']['selection'][0]['unit_id']);
        $this->getJson(route('profiles.create', ['from_profile' => $profile->id, 'parameters' => [$parameter->id]]))
            ->assertUnprocessable()->assertJsonValidationErrors('from_profile');
        $this->assertTrue($profile->fresh()->parameters->firstWhere('id', $parameter->id)->pivot->accredited);
        $profile->delete();
        $this->get($url)->assertNotFound();
    }

    public function test_tax_and_exemption_pickers_find_current_labels_and_exclude_retired_matches(): void
    {
        $tax = TaxType::query()->create([
            'name' => 'Taxa QAZ-1747', 'percent' => 14, 'description' => 'Texto QAZ-1747', 'compound_tax' => false,
            'collective_tax' => false, 'user_id' => auth()->id(),
        ]);
        $exemption = TaxExemption::query()->create([
            'code' => 'QAZ-1748', 'reason' => 'Isento', 'law' => 'Lei QAZ-1748', 'user_id' => auth()->id(),
        ]);
        foreach ([['taxtypes.getTaxType', 'qaz-1747', $tax], ['taxexemptions.getExemption', 'qaz-1748', $exemption]] as [$route, $term, $record]) {
            $url = route($route, ['q' => $term]);
            $this->getJson($url)->assertOk()->assertJsonCount(1)->assertJsonPath('0.id', $record->id);
            $record->delete();
            $this->getJson($url)->assertOk()->assertJsonCount(0);
        }
    }

    public function test_matrix_composition_is_resolved_as_one_set_and_failed_replacements_preserve_its_data(): void
    {
        $base = $this->profilePayload();
        $this->post(route('profiles.store'), $base)->assertSessionHasNoErrors();
        $profile = Profile::query()->where('code', $base['code'])->sole();
        $other = Profile::query()->create(['name' => 'Outro', 'code' => 'QA-OTHER', 'category_id' => $profile->category_id]);
        $exemption = TaxExemption::query()->create([
            'code' => 'QA-ISE-91', 'reason' => 'Isento', 'law' => 'Regra da categoria', 'user_id' => auth()->id(),
        ]);
        $request = [
            'code' => 'QA-MAT-X', 'fixed_price' => 100, 'price' => 400, 'tax_percentage' => 200,
            'charge_tax' => false, 'exemption_id' => ['value' => $exemption->id, 'label' => 'Antiga'],
            'profiles' => [['profile_id' => $profile->id, 'profile' => 'Antigo']],
        ];
        $this->post(route('matrixes.store'), $request)->assertSessionHasNoErrors();
        $matrix = Matrix::query()->where('code', $request['code'])->sole();
        $this->assertSame(42.5, (float) $matrix->price);
        $this->assertSame(0.0, (float) $matrix->tax_percentage);
        $this->assertSame($exemption->code, $matrix->exemption_code);
        $this->assertSame($profile->name, $matrix->profiles->sole()->pivot->profile);
        $url = route('matrixes.update', $matrix);
        $request['fixed_price'] = 250;
        foreach ([$profile->id, $other->id, 999999999] as $id) {
            $this->putJson($url, [...$request, 'profiles' => [...$request['profiles'], ['profile_id' => $id]]])
                ->assertUnprocessable()->assertJsonValidationErrors('profiles');
            $this->assertSame(100.0, (float) $matrix->fresh()->fixed_price);
            $this->assertSame([$profile->id], $matrix->fresh()->profiles->modelKeys());
        }

        $other->parameters()->attach($profile->parameters->sole()->id, ['count' => false]);
        $request['profiles'][] = ['profile_id' => $other->id];
        $this->put($url, $request)->assertSessionHasNoErrors();
        $this->assertSame(42.5, (float) $matrix->fresh()->price);
        $this->assertCount(2, $matrix->fresh()->profiles);
        $exemption->delete();
        $this->putJson($url, $request)->assertUnprocessable()->assertJsonValidationErrors('exemption_id');
    }

    public function test_a_saved_expression_cannot_silently_disagree_with_its_active_library_formula(): void
    {
        $formula = Formula::query()->create([
            'name' => 'QA Comparação', 'code' => 'QA-F-223', 'formula_expression' => '{a} + {b}',
            'expression' => 'a + b', 'variables' => ['a', 'b'], 'category' => 'custom', 'output_unit' => 'u',
            'decimal_places' => 0, 'is_active' => true, 'created_by' => auth()->id(),
        ]);
        $tax = TaxType::query()->create([
            'name' => 'Taxa QA', 'percent' => 14, 'compound_tax' => false, 'collective_tax' => false, 'user_id' => auth()->id(),
        ]);
        $data = [
            'name' => 'Total do indicador QA', 'code' => 'QA-PAR-223', 'price' => 25, 'active' => true,
            'charge_tax' => true, 'tax_id' => $tax->id, 'requires_calculation' => true, 'formula_id' => $formula->id,
            'formula_expression' => '{a} + {b}', 'calculation_parameters' => ['a', 'b'], 'decimal_places' => 0,
        ];
        $this->post(route('parameters.store'), $data)->assertSessionHasNoErrors();
        $parameter = Parameter::query()->where('code', $data['code'])->sole();
        $formula->update(['formula_expression' => '{a} - {b}']);
        $url = route('parameters.update', $parameter);
        $this->putJson($url, $data)->assertUnprocessable()->assertJsonValidationErrors('formula_expression');
        $this->assertSame('{a} + {b}', $parameter->fresh()->formula_expression);
        $this->put($url, [...$data, 'formula_expression' => '{a} - {b}'])->assertSessionHasNoErrors();
        $this->assertSame('{a} - {b}', $parameter->fresh()->formula_expression);
        $this->put($url, [...$data, 'formula_id' => null])->assertSessionHasNoErrors();
        $this->assertNull($parameter->fresh()->formula_id);
        $this->assertSame('{a} + {b}', $parameter->fresh()->formula_expression);
    }
}
