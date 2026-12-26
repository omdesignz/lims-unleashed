<?php

namespace Tests\Feature;

use App\Mcp\Servers\LaboratoryServer;
use App\Mcp\Tools\WritingTool;
use App\Models\AgentRequest;
use App\Models\CalibrationStandard;
use App\Models\Complaint;
use App\Models\ControlChart;
use App\Models\Department;
use App\Models\EnvironmentalCondition;
use App\Models\EnvironmentalPlan;
use App\Models\Inventory;
use App\Models\InventoryItem;
use App\Models\InventoryItemWarehouse;
use App\Models\InventoryNeed;
use App\Models\ISOActivityLog;
use App\Models\ItemCategory;
use App\Models\ManagementReview;
use App\Models\ManagementReviewDecision;
use App\Models\QualityObjective;
use App\Models\QualityObjectiveMeasurement;
use App\Models\QualityRisk;
use App\Models\ReagentConsumption;
use App\Models\Role;
use App\Models\VAPLab;
use App\Models\VAPNonConformity;
use App\Support\Agents\AgentAccess;
use App\Support\Agents\RecordCatalogue;
use App\Support\Agents\RecordDigest;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\TalksAsAgent;
use Tests\TestCase;

class AgentToolsTest extends TestCase
{
    use DatabaseTransactions, TalksAsAgent;

    private VAPLab $lab;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lab = VAPLab::factory()->create(['name' => 'Laboratório de águas']);
        Role::findOrCreate('admin', 'web');
    }

    /** @param  array<string, mixed>  $values */
    private function deviation(array $values = []): VAPNonConformity
    {
        return VAPNonConformity::query()->create([
            'lab_id' => $this->lab->id, 'nc_number' => 'NC-'.fake()->unique()->numerify('######'), 'title' => 'Desvio', 'description' => 'O que se viu.',
            'status' => 'opened', 'severity' => 'medium', 'category' => 'quality', 'reported_by' => 'Ana Dias', 'reported_at' => now(), ...$values,
        ]);
    }

    public function test_an_agent_is_offered_only_the_tools_its_access_and_its_person_allow(): void
    {
        $names = fn (string $key): array => array_column($this->talk($key, 'tools/list')->assertOk()->json('result.tools'), 'name');
        $reads = ['laboratory-overview', 'find-records', 'read-record', 'quality-agenda', 'query-metrics', 'run-report', 'check-certificate', 'document-link'];
        $person = $this->person($this->lab, [AgentAccess::USE, 'add_occurrences', QualityRisk::MANAGE]);

        $this->assertSame($reads, $names($this->key($person, $this->lab)));
        $this->assertSame([...$reads, 'create-nonconformity', 'register-complaint', 'register-risk'], $names($this->key($person, $this->lab, writes: true)));

        $readOnly = $this->key($person, $this->lab);
        $this->assertStringContainsString('not found', $this->refusedTool($readOnly, 'register-risk', ['title' => 'x']));
        $this->assertSame(0, QualityRisk::query()->where('lab_id', $this->lab->id)->count());
    }

    public function test_no_tool_approves_signs_issues_sends_or_deletes(): void
    {
        $tools = collect(LaboratoryServer::TOOLS)->map(fn (string $class) => app($class));

        $this->assertSame([], $tools->filter(fn ($tool): bool => preg_match('/approve|validate|sign|issue|send|delete|remove|close|cancel/', $tool->name()) === 1)->all());
        foreach ($tools as $tool) {
            $described = $tool->toArray();
            $this->assertSame(! $tool instanceof WritingTool, $described['annotations']['readOnlyHint'] ?? false, $tool->name());
            $this->assertGreaterThan(60, mb_strlen($described['description']), $tool->name());
            $this->assertNotSame($described['title'], $described['description']);
        }
    }

    public function test_a_register_is_searched_with_the_rules_of_its_page(): void
    {
        $person = $this->person($this->lab, [AgentAccess::USE, 'view_occurrences']);
        $key = $this->key($person, $this->lab);
        $late = $this->deviation(['title' => 'Balança fora da validade', 'status' => 'opened', 'severity' => 'high', 'due_date' => now()->subDays(4)]);
        $this->deviation(['title' => 'Frasco partido', 'status' => 'closed', 'severity' => 'low']);

        $found = $this->useTool($key, 'find-records', ['type' => 'nonconformities', 'search' => 'balança', 'filters' => ['status' => 'opened']]);
        $this->assertSame([1, 1, 'Não conformidades'], [$found['total'], count($found['records']), $found['label']]);
        $this->assertSame($late->nc_number, $found['records'][0]['nc_number']);
        $this->assertSame(route('vap_non_conformities.show', $late), $found['records'][0]['url']);

        $read = $this->useTool($key, 'read-record', ['type' => 'nonconformities', 'id' => $late->id]);
        $this->assertSame('Balança fora da validade', $read['nonConformity']['title']);

        // A register that its page shows whole is searched by words, accents or not.
        QualityRisk::factory()->create(['lab_id' => $this->lab->id, 'title' => 'Calibração externa atrasada']);
        QualityRisk::factory()->create(['lab_id' => $this->lab->id, 'title' => 'Falta de pessoal']);
        $this->assertSame(['Calibração externa atrasada'], array_column($this->useTool($key, 'find-records', ['type' => 'risks', 'search' => 'calibracao externa'])['records'], 'title'));
    }

    public function test_a_refusal_says_what_to_change(): void
    {
        $person = $this->person($this->lab, [AgentAccess::USE, 'view_occurrences']);
        $key = $this->key($person, $this->lab);

        $this->assertStringContainsString('não tem permissão', $this->refusedTool($key, 'find-records', ['type' => 'customers']));
        $this->assertStringContainsString('nonconformities', $this->refusedTool($key, 'find-records', ['type' => 'bananas']));
        $this->assertStringContainsString('severity (low, medium, high ou critical)', $this->refusedTool($key, 'find-records', ['type' => 'nonconformities', 'filters' => ['gravidade' => 'high']]));
        $this->assertStringContainsString('não se procura por datas', $this->refusedTool($key, 'find-records', ['type' => 'risks', 'from' => '2026-01-01']));
        $this->assertStringContainsString('status:', $this->refusedTool($key, 'find-records', ['type' => 'nonconformities', 'filters' => ['status' => 'aberta']]));
        $this->assertStringContainsString('não a referência', $this->refusedTool($key, 'read-record', ['type' => 'nonconformities', 'id' => 'NC-2026-001']));

        $outcomes = AgentRequest::query()->where('user_id', $person->id)->pluck('outcome');
        $this->assertSame([AgentRequest::REFUSED], $outcomes->unique()->all());
        $this->assertCount(6, $outcomes);
    }

    public function test_every_register_points_to_pages_that_exist(): void
    {
        $reflection = new \ReflectionClassConstant(RecordCatalogue::class, 'TYPES');
        foreach ($reflection->getValue() as $type => $definition) {
            foreach (array_filter([$definition['list'][0], $definition['show'][0] ?? null, $definition['pdf'][0] ?? null]) as $route) {
                $this->assertTrue(Route::has($route), "{$type}: {$route}");
            }
        }
        $admin = $this->person($this->lab);
        $admin->assignRole(Role::findOrCreate('admin', 'web'));
        $key = $this->key($admin, $this->lab);
        foreach (RecordCatalogue::types() as $type) {
            $this->assertArrayHasKey('total', $this->useTool($key, 'find-records', ['type' => $type]), $type);
        }
    }

    public function test_secrets_and_screen_parts_never_reach_an_agent(): void
    {
        $digest = new RecordDigest;
        $row = ['id' => 1, 'name' => 'Proposta', 'unique_hash' => 'abc', 'public_url' => 'https://x', 'links' => ['edit_path' => 'y'], 'can_edit' => true, 'canDelete' => true, 'remember_token' => 'z', 'signature' => 'data:image/png;base64,AA', 'logo' => 'data:image/png;base64,AA', 'empty' => null];

        $this->assertSame(['id' => 1, 'name' => 'Proposta'], $digest->row($row));
        $this->assertSame(['record' => ['id' => 1, 'name' => 'Proposta']], $digest->record(['record' => $row]));
        $account = ['id' => 7, 'name' => 'Marta', 'email' => 'marta@example.test', 'is_active' => true, 'action_capabilities' => ['delete' => true]];
        $this->assertSame(['data' => ['user' => ['id' => 7, 'name' => 'Marta'], 'customer' => ['name' => 'Águas do Sul', 'email' => 'geral@example.test']]], $digest->record(['data' => [
            'user' => $account, 'customer' => ['name' => 'Águas do Sul', 'email' => 'geral@example.test'], 'action_capabilities' => ['edit' => true],
        ]]));
        $this->assertSame(["Âmbito & prazo\nCinco dias", 'pH < 7 e > 5'], array_values($digest->record(['scope' => '<p>Âmbito &amp; <strong>prazo</strong></p><p>Cinco dias</p>', 'limit' => 'pH < 7 e > 5'])));
        $long = $digest->record(['points' => range(1, 200)])['points'];
        $this->assertSame([range(1, 30), 140, range(171, 200)], [$long['first'], $long['omitted'], $long['last']]);
    }

    public function test_a_nonconformity_is_opened_in_the_name_of_the_person_and_marked_as_the_agents_doing(): void
    {
        $person = $this->person($this->lab, [AgentAccess::USE, 'view_occurrences', 'add_occurrences']);
        $key = $this->key($person, $this->lab, writes: true, name: 'Claude da Ana');

        $answer = $this->useTool($key, 'create-nonconformity', ['title' => 'Estufa a 41 °C', 'description' => 'Leitura das 08:10 acima do limite de 37 °C.', 'severity' => 'high', 'category' => 'quality']);

        $record = VAPNonConformity::query()->where('lab_id', $this->lab->id)->sole();
        $this->assertSame([$record->id, $record->nc_number, route('vap_non_conformities.show', $record)], [$answer['id'], $answer['reference'], $answer['url']]);
        $this->assertSame(['opened', $person->name, $person->id], [$record->status, $record->reported_by, (int) $record->reported_by_id]);
        $request = AgentRequest::query()->where('user_id', $person->id)->sole();
        $this->assertSame([AgentRequest::DONE, true, 'Claude da Ana', $record->nc_number], [$request->outcome, $request->writes, $request->agent, $request->reference]);
        $this->assertTrue($request->record()->is($record));
        $this->assertSame('Claude da Ana', AgentRequest::agentOf($record));
    }

    public function test_the_same_request_twice_is_one_record_unless_the_agent_says_so(): void
    {
        $person = $this->person($this->lab, [AgentAccess::USE, 'view_occurrences', 'add_occurrences']);
        $key = $this->key($person, $this->lab, writes: true);
        $complaint = ['title' => 'Relatório atrasado', 'description' => 'Pediu o relatório para dia 12.', 'severity' => 'medium', 'reported_by_name' => 'Ana Dias',
            'category' => 'delay', 'subject_reference' => 'CERT-2026-098', 'expected_outcome' => 'Receber uma cópia.'];

        $first = $this->useTool($key, 'register-complaint', $complaint);
        $second = $this->useTool($key, 'register-complaint', $complaint);

        $this->assertSame([$first['id'], true], [$second['id'], $second['already_recorded']]);
        $this->assertStringStartsWith('CMP-', $first['reference']);
        $this->assertSame(1, Complaint::query()->where('lab_id', $this->lab->id)->count());
        $case = Complaint::findOrFail($first['id']);
        $this->assertSame(['delay', 'CERT-2026-098', 'Receber uma cópia.'], [$case->category, $case->subject_reference, $case->expected_outcome]);
        $this->assertTrue($case->events[0]['review_required']);
        $this->assertNotSame($first['id'], $this->useTool($key, 'register-complaint', [...$complaint, 'repeat' => true])['id']);
        $this->assertSame(2, Complaint::query()->where('lab_id', $this->lab->id)->count());
    }

    public function test_the_form_a_person_would_fill_in_refuses_the_same_mistakes(): void
    {
        $person = $this->person($this->lab, [AgentAccess::USE, 'view_occurrences', 'add_occurrences', QualityRisk::MANAGE]);
        $key = $this->key($person, $this->lab, writes: true);

        $this->assertStringContainsString('severity', $this->refusedTool($key, 'create-nonconformity', ['title' => 'x', 'description' => 'y', 'severity' => 'urgente', 'category' => 'quality']));
        $this->assertStringContainsString('description: Falta indicar', $this->refusedTool($key, 'create-nonconformity', ['title' => 'x', 'severity' => 'high', 'category' => 'quality']));
        $this->assertStringContainsString('likelihood', $this->refusedTool($key, 'register-risk', ['kind' => 'risk', 'area' => 'people', 'title' => 'x', 'likelihood' => 9, 'impact' => 1]));
        $this->assertSame(0, VAPNonConformity::query()->where('lab_id', $this->lab->id)->count() + QualityRisk::query()->where('lab_id', $this->lab->id)->count());
    }

    public function test_a_risk_and_an_environmental_reading_are_recorded(): void
    {
        $person = $this->person($this->lab, [AgentAccess::USE, 'view_occurrences', QualityRisk::MANAGE, 'view_temperatures', 'add_temperatures']);
        $key = $this->key($person, $this->lab, writes: true);

        $risk = $this->useTool($key, 'register-risk', ['kind' => 'risk', 'area' => 'people', 'title' => 'Um só técnico para a microbiologia', 'likelihood' => 4, 'impact' => 3, 'review_interval_months' => 6]);
        $this->assertSame([4, 3, 'open', $person->id], array_values(QualityRisk::query()->findOrFail($risk['id'])->only(['likelihood', 'impact', 'status', 'created_by_id'])));

        $entry = ISOActivityLog::query()->withoutGlobalScopes()->whereRelation('agentRequests', fn ($requests) => $requests->where('record_id', $risk['id'])->where('tool', 'register-risk'))->sole();
        $this->assertSame([$person->id, 'Registou o risco', 'Claude'], [(int) $entry->causer_id, $entry->description, AgentRequest::agentsBehind([$entry->id])->first()]);
        $this->asAgent(null)->actingAs($this->person($this->lab, ['view_activity_log', ...QualityRisk::READ]))->withSession(['active_lab_id' => $this->lab->id])
            ->getJson(route('systemactivity.show', $entry->id))->assertOk()->assertJsonPath('activity.agent', 'Claude');
        $this->get(route('systemactivity.index'))->assertOk()->assertInertia(fn (Assert $page) => $page->where('record.data', fn ($rows) => collect($rows)->firstWhere('id', $entry->id)['agent'] === 'Claude'));

        $reading = $this->useTool($key, 'record-environmental-reading', ['area' => 'Câmara fria', 'recorded_at' => now()->subHour()->format('Y-m-d H:i'), 'temperature_c' => 9.4, 'temperature_min_c' => 2, 'temperature_max_c' => 8]);
        $this->assertSame('critical', $reading['status']);
        $this->assertStringContainsString('fora dos limites', $reading['message']);
        $this->assertSame('9.40', (string) EnvironmentalCondition::query()->findOrFail($reading['id'])->temperature_c);
    }

    public function test_agent_risk_intake_can_leave_scoring_to_people_and_filter_the_resulting_register(): void
    {
        $manager = $this->person($this->lab, [AgentAccess::USE, QualityRisk::MANAGE]);
        $key = $this->key($manager, $this->lab, writes: true);
        $fields = ['kind' => 'opportunity', 'title' => 'Revisão electrónica das entregas', 'area' => 'samples', 'assess_later' => true];
        $reply = $this->useTool($key, 'register-risk', $fields);
        $this->assertSame('assess', $reply['stage']);
        $this->assertNull(QualityRisk::findOrFail($reply['id'])->likelihood);
        $this->assertStringContainsString('impact', $this->refusedTool($key, 'register-risk', [...$fields, 'impact' => 4]));
        QualityRisk::factory()->create(['lab_id' => $this->lab->id, 'title' => 'Revisão electrónica', 'likelihood' => null, 'impact' => null]);
        QualityRisk::factory()->create(['lab_id' => $this->lab->id, 'kind' => 'opportunity', 'title' => 'Revisão electrónica']);
        QualityRisk::factory()->create(['kind' => 'opportunity', 'title' => 'Revisão electrónica', 'likelihood' => null, 'impact' => null]);
        $query = ['type' => 'risks', 'search' => 'revisao electronica', 'filters' => ['queue' => 'assess', 'kind' => 'opportunity']];
        $found = $this->useTool($key, 'find-records', $query);
        $this->assertSame(1, $found['total']);
        $this->assertSame($reply['id'], $found['records'][0]['id']);
        $args = ['type' => 'risks', 'id' => $reply['id']];
        $page = $this->useTool($key, 'read-record', $args);
        $this->assertSame('assess', $page['risk']['stage']);
        $this->assertArrayNotHasKey('people', $page);
        $this->assertArrayNotHasKey('ratings', $page);
        $url = $this->useTool($key, 'document-link', $args)['url'];
        $this->assertStringStartsWith('%PDF', $this->asAgent(null)->get($url)->assertOk()->getContent());
    }

    public function test_a_control_point_out_of_control_asks_for_a_person(): void
    {
        $person = $this->person($this->lab, [AgentAccess::USE, 'view_control_charts', 'edit_control_charts']);
        $key = $this->key($person, $this->lab, writes: true);
        $chart = ControlChart::factory()->create(['lab_id' => $this->lab->id, 'status' => 'active', 'centre_line' => 10, 'standard_deviation' => 1]);

        $this->assertSame('Ponto registado.', $this->useTool($key, 'add-control-point', ['chart_id' => $chart->id, 'measured_at' => now()->subHours(2)->format('Y-m-d H:i'), 'value' => 10.2])['message']);
        $out = $this->useTool($key, 'add-control-point', ['chart_id' => $chart->id, 'measured_at' => now()->subHour()->format('Y-m-d H:i'), 'value' => 14.5]);

        $this->assertStringContainsString('fora de controlo', $out['message']);
        $this->assertSame(2, $chart->points()->where('recorded_by_id', $person->id)->count());
        $foreign = ControlChart::factory()->create(['lab_id' => VAPLab::factory()->create()->id]);
        $this->assertStringContainsString('Não existe esse registo', $this->refusedTool($key, 'add-control-point', ['chart_id' => $foreign->id, 'measured_at' => '2026-01-01', 'value' => 1]));
    }

    public function test_stock_is_requested_and_a_reagent_is_used(): void
    {
        $person = $this->person($this->lab, [AgentAccess::USE, 'view_inventory', 'add_reagent_consumption', 'view_reagent_consumption', 'view_iitems', 'view_iequipments']);
        $key = $this->key($person, $this->lab, writes: true);
        $department = Department::query()->create(['name' => 'Química']);
        $item = InventoryItem::query()->create([
            'lab_id' => $this->lab->id, 'name' => 'Ácido nítrico', 'code' => 'RG-1', 'is_reagent' => true, 'user_id' => $person->id,
            'category_id' => ItemCategory::query()->create(['name' => 'Reagentes', 'inventory_type' => 'material'])->id,
            'unit_id' => DB::table('i_units')->insertGetId(['code' => 'mL', 'description' => 'Mililitro']),
        ]);
        $warehouse = InventoryItemWarehouse::query()->forceCreate(['name' => 'Reagentes', 'lab_id' => $this->lab->id]);
        $stock = Inventory::query()->create(['lab_id' => $this->lab->id, 'item_id' => $item->id, 'warehouse_id' => $warehouse->id, 'qty_available' => 100]);

        $need = $this->useTool($key, 'request-stock', ['department_id' => $department->id, 'items' => [['inventory_item_id' => $item->id, 'quantity_requested' => 500]], 'justification' => 'Ensaios de Janeiro']);
        $this->assertSame('submitted', InventoryNeed::query()->findOrFail($need['id'])->status);

        DB::table('itransaction_types')->insertOrIgnore([['name' => 'Saída', 'code' => 'consumption']]);
        $used = $this->useTool($key, 'consume-reagent', ['item_id' => $item->id, 'warehouse_id' => $warehouse->id, 'quantity_used' => 25]);
        $this->assertSame($person->name, ReagentConsumption::query()->findOrFail($used['id'])->used_by);
        $this->assertSame('75.0000', (string) $stock->refresh()->qty_available);
        $this->assertStringContainsString('insuficientes', $this->refusedTool($key, 'consume-reagent', ['item_id' => $item->id, 'warehouse_id' => $warehouse->id, 'quantity_used' => 900]));
    }

    public function test_numbers_come_from_the_same_registry_as_the_charts(): void
    {
        $person = $this->person($this->lab, [AgentAccess::USE, 'view_occurrences']);
        $key = $this->key($person, $this->lab);
        foreach (range(1, 3) as $ignored) {
            $this->deviation(['severity' => 'high', 'reported_at' => now()->subDays(3)]);
        }

        $available = $this->useTool($key, 'query-metrics')['available'];
        $this->assertNotContains('invoices', array_column($available, 'key'));
        $result = $this->useTool($key, 'query-metrics', ['dataset' => 'nonconformities', 'dimension' => 'severity', 'period' => '30d'])['result'];
        $this->assertSame(3, (int) array_sum($result['series'][0]['data']));
        $this->assertStringContainsString('dataset', $this->refusedTool($key, 'query-metrics', ['dataset' => 'invoices']));
    }

    public function test_a_document_is_fetched_without_a_session_and_only_while_the_access_stands(): void
    {
        $person = $this->person($this->lab, [AgentAccess::USE, 'view_occurrences']);
        $key = $this->key($person, $this->lab);
        $record = $this->deviation();

        $url = $this->useTool($key, 'document-link', ['type' => 'nonconformities', 'id' => $record->id])['url'];
        $answer = $this->asAgent(null)->get($url)->assertOk();
        $this->assertStringStartsWith('%PDF', $answer->getContent());
        $this->assertStringContainsString('no-store', $answer->headers->get('Cache-Control'));

        $this->asAgent(null)->get(str_replace("id={$record->id}", 'id='.($record->id + 1), $url))->assertForbidden();
        $person->tokens()->delete();
        $this->asAgent(null)->get($url)->assertForbidden();
        $this->travel(11)->minutes();
        $this->asAgent(null)->get($url)->assertForbidden();
    }

    public function test_the_prompts_and_the_guide_are_offered(): void
    {
        $key = $this->key($this->person($this->lab, [AgentAccess::USE]), $this->lab);

        $this->assertSame(['daily-briefing', 'investigate-nonconformity', 'prepare-management-review', 'review-certificate', 'period-report'], array_column($this->talk($key, 'prompts/list')->json('result.prompts'), 'name'));
        $review = $this->talk($key, 'prompts/get', ['name' => 'prepare-management-review'])->json('result.messages.0.content.text');
        $this->assertStringContainsString('satisfaction', $review);
        $this->assertStringContainsString('omita dados pessoais', $review);
        $this->assertStringContainsString('NC-2026-031', $this->talk($key, 'prompts/get', ['name' => 'investigate-nonconformity', 'arguments' => ['reference' => 'NC-2026-031']])->json('result.messages.0.content.text'));
        $this->assertStringContainsString('`nonconformities`', $this->talk($key, 'resources/read', ['uri' => 'labinc://registers'])->json('result.contents.0.text'));
    }

    public function test_management_review_search_and_preparation_use_the_readers_laboratory_permissions(): void
    {
        $reader = $this->person($this->lab, [AgentAccess::USE, 'view_occurrences']);
        $key = $this->key($reader, $this->lab);
        $review = ManagementReview::factory()->create(['lab_id' => $this->lab->id, 'review_date' => today()->subYear(), 'status' => 'in_progress']);
        ManagementReview::factory()->count(16)->create(['lab_id' => $this->lab->id]);
        ManagementReview::factory()->create(['scope' => $review->reference]);
        $proposal = ManagementReviewDecision::factory()->forReview($review)->create(['owner_id' => $reader->id]);
        foreach ([$review->reference, $proposal->reference()] as $query) {
            $found = $this->useTool($key, 'find-records', ['type' => 'management-reviews', 'search' => $query]);
            $this->assertSame(1, $found['total']);
            $this->assertSame($review->id, $found['records'][0]['id']);
        }
        $record = $this->useTool($key, 'read-record', ['type' => 'management-reviews', 'id' => $review->id]);
        $this->assertFalse($record['review']['inputs_frozen']);
        $this->assertSame('proposed', $record['commitments'][0]['state']);
        $this->assertSame('corrective_actions', $record['correctiveActions']['key']);
        $this->assertSame('previous', $record['previousDecisions']['key']);
        $this->assertNotContains('internal_qc', array_column($record['inputs'], 'key'));
        $this->assertArrayNotHasKey('team', $record);
        $this->assertNotContains('satisfaction', array_column($record['inputs'], 'key'));
        $manager = $this->person($this->lab, [AgentAccess::USE, 'view_occurrences', 'view_ratings']);
        $allowed = $this->useTool($this->key($manager, $this->lab), 'read-record', ['type' => 'management-reviews', 'id' => $review->id]);
        $figures = collect($allowed['inputs'])->firstWhere('key', 'satisfaction');
        $this->assertNotNull($figures);
        $this->assertSame(0, $figures['indicators']['total']);
        $this->assertArrayNotHasKey('satisfaction', $figures['indicators']);
        $this->assertStringContainsString('Sem respostas', $figures['detail']);
        $this->assertArrayNotHasKey('ratings', $allowed);
        $this->assertSame('in_progress', $review->fresh()->status);
    }

    public function test_a_read_only_agent_can_find_shortfalls_and_open_an_objective_report_within_its_lab(): void
    {
        $manager = $this->person($this->lab, [AgentAccess::USE, QualityObjective::MANAGE]);
        $key = $this->key($manager, $this->lab);
        $start = today()->startOfMonth()->subMonth();
        $objective = QualityObjective::factory()->create(['lab_id' => $this->lab->id, 'owner_id' => $manager->id,
            'starts_on' => $start, 'title' => 'Satisfação dos clientes']);
        QualityObjectiveMeasurement::factory()->create(['objective_id' => $objective->id, 'lab_id' => $this->lab->id,
            'value' => 80, 'period_start' => $start, 'recorded_by_id' => $manager->id]);
        QualityObjective::factory()->create(['title' => 'Satisfação dos clientes', 'lab_id' => $this->lab->id]);
        QualityObjective::factory()->create(['title' => 'Satisfação dos clientes']);
        $found = $this->useTool($key, 'find-records', ['type' => 'objectives', 'search' => 'satisfacao', 'filters' => ['queue' => 'shortfalls']]);
        $this->assertSame(1, $found['total']);
        $this->assertSame($objective->id, $found['records'][0]['id']);
        $args = ['type' => 'objectives', 'id' => $objective->id];
        $page = $this->useTool($key, 'read-record', $args);
        $this->assertSame('plan', $page['track'][0]['stage']);
        $this->assertSame(1, $page['objective']['pending']);
        $this->assertArrayNotHasKey('people', $page);
        $url = $this->useTool($key, 'document-link', $args)['url'];
        $this->assertStringStartsWith('%PDF', $this->asAgent(null)->get($url)->assertOk()->getContent());
    }

    public function test_agent_uses_the_environmental_plan_and_can_read_but_not_resolve_a_deviation(): void
    {
        $person = $this->person($this->lab, [AgentAccess::USE, 'view_temperatures', 'add_temperatures']);
        $key = $this->key($person, $this->lab, writes: true);
        $point = EnvironmentalPlan::factory()->create(['lab_id' => $this->lab->id, 'limits' => ['co2_max_ppm' => '500.00']]);
        EnvironmentalPlan::factory()->create();
        $found = $this->useTool($key, 'find-records', ['type' => 'environmental-plans']);
        $this->assertSame([$point->id], array_column($found['records'], 'id'));
        $fields = ['plan_id' => $point->id, 'co2_ppm' => 510.05];
        $this->assertStringContainsString('limites', $this->refusedTool($key, 'record-environmental-reading', $fields + ['co2_max_ppm' => 700]));
        $record = $this->useTool($key, 'record-environmental-reading', $fields);
        $this->assertSame('critical', $record['status']);
        $this->assertSame(route('environmental-conditions.deviations.show', $record['id']), $record['url']);
        $this->assertSame($point->id, EnvironmentalCondition::findOrFail($record['id'])->plan_id);
        $read = $this->useTool($key, 'read-record', ['type' => 'environmental-deviations', 'id' => $record['id']]);
        $this->assertSame('open', $read['deviation']['state']);
        $this->assertSame('500.00', $read['reading']['co2_max_ppm']);
        $this->assertArrayNotHasKey('equipment_snapshot', $read['reading']);
        $url = $this->useTool($key, 'document-link', ['type' => 'environmental-deviations', 'id' => $record['id']])['url'];
        $this->assertStringStartsWith('%PDF', $this->asAgent(null)->get($url)->assertOk()->getContent());
    }

    public function test_agent_can_read_a_reference_chain_and_its_private_record_only_with_calibration_access(): void
    {
        $reader = $this->person($this->lab, [AgentAccess::USE, 'view_calibrations']);
        $key = $this->key($reader, $this->lab);
        $standard = CalibrationStandard::factory()->certified()->create(['lab_id' => $this->lab->id]);
        $params = ['type' => 'calibration-standards', 'id' => $standard->id];
        $read = $this->useTool($key, 'read-record', $params);
        $this->assertSame($standard->currentCertificate->number, $read['certificates'][0]['chain'][0]['number']);
        $this->assertArrayNotHasKey('people', $read);
        $this->assertArrayNotHasKey('sources', $read);
        $url = $this->useTool($key, 'document-link', $params)['url'];
        $this->asAgent(null)->get($url)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $reader->revokePermissionTo('view_calibrations');
        $this->asAgent(null)->get($url)->assertForbidden();
    }
}
