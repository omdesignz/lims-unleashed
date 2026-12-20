<?php

namespace Tests\Feature;

use App\Models\AgentRequest;
use App\Models\ISOActivityLog;
use App\Models\QualityRisk;
use App\Models\VAPLab;
use App\Support\Agents\AgentAccess;
use App\Support\Agents\AgentSession;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\PersonalAccessToken;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\TalksAsAgent;
use Tests\TestCase;

class AgentAccessTest extends TestCase
{
    use DatabaseTransactions, TalksAsAgent;

    private VAPLab $lab;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lab = VAPLab::factory()->create(['name' => 'Laboratório de águas']);
    }

    public function test_a_person_gives_an_agent_access_and_the_key_is_shown_only_in_that_answer(): void
    {
        $person = $this->person($this->lab, [AgentAccess::USE]);

        $answer = $this->actingAs($person)->postJson(route('agents.store'), ['context_lab_id' => $this->lab->id, 'name' => 'Claude', 'writes' => false, 'days' => 90])
            ->assertCreated()->assertJsonStructure(['key', 'name', 'expires_at']);
        $this->assertStringContainsString('no-store', $answer->headers->get('Cache-Control'));

        $token = $person->tokens()->sole();
        $this->assertSame(['mcp:read', 'lab:'.$this->lab->id], $token->abilities);
        $this->assertTrue($token->expires_at->between(now()->addDays(89), now()->addDays(91)));
        $this->assertStringNotContainsString(explode('|', $answer->json('key'))[1], json_encode(session()->all()));
        $entry = ISOActivityLog::query()->where('log_name', 'agent_access')->where('causer_id', $person->id)->sole();
        $this->assertSame(['Claude', 'created'], [$entry->properties['agent'], $entry->event]);
        $this->assertStringNotContainsString(explode('|', $answer->json('key'))[1], $entry->toJson());

        $this->actingAs($person)->get(route('agents.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Agents/Index')->where('address', url('mcp'))->has('accesses', 1)
            ->where('accesses.0.name', 'Claude')->where('accesses.0.writes', false)->where('accesses.0.state', 'active')->missing('accesses.0.key')
            ->where('can.create', true)->where('can.everyone', false)->has('tools', 15));
    }

    #[DataProvider('refusedForms')]
    public function test_an_access_is_refused_when_the_form_is_not_right(array $change, string $field): void
    {
        $person = $this->person($this->lab, [AgentAccess::USE]);
        $this->key($person, $this->lab, name: 'Repetido');

        $this->actingAs($person)->postJson(route('agents.store'), [...['context_lab_id' => $this->lab->id, 'name' => 'Claude', 'writes' => true, 'days' => 30], ...$change])
            ->assertUnprocessable()->assertJsonValidationErrors($field);
        $this->assertSame(1, $person->tokens()->count());
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function refusedForms(): array
    {
        return [
            'no name' => [['name' => ''], 'name'],
            'a name already in use' => [['name' => 'Repetido'], 'name'],
            'no end' => [['days' => 0], 'days'],
            'too long' => [['days' => 3650], 'days'],
            'another laboratory' => [['context_lab_id' => 0], 'context_lab_id'],
        ];
    }

    public function test_only_people_allowed_to_have_agents_create_them_and_never_while_acting_as_someone_else(): void
    {
        $form = ['context_lab_id' => $this->lab->id, 'name' => 'Claude', 'writes' => false, 'days' => 30];
        $outsider = $this->person($this->lab, ['view_samples']);
        $this->actingAs($outsider)->get(route('agents.index'))->assertForbidden();
        $this->actingAs($outsider)->postJson(route('agents.store'), $form)->assertForbidden();

        $person = $this->person($this->lab, [AgentAccess::USE]);
        $this->actingAs($person)->withSession(['impersonate' => $outsider->id])->postJson(route('agents.store'), $form)->assertForbidden();
        $this->assertSame(0, PersonalAccessToken::query()->whereIn('tokenable_id', [$outsider->id, $person->id])->count());
    }

    public function test_a_person_ends_their_own_access_and_a_manager_ends_any_in_the_laboratory(): void
    {
        [$ana, $rui] = [$this->person($this->lab, [AgentAccess::USE]), $this->person($this->lab, [AgentAccess::USE])];
        $manager = $this->person($this->lab, [AgentAccess::MANAGE]);
        $this->key($ana, $this->lab, name: 'Da Ana');
        $this->key($rui, $this->lab, name: 'Do Rui');
        $elsewhere = VAPLab::factory()->create();
        DB::table('lab_user')->insert(['lab_id' => $elsewhere->id, 'user_id' => $rui->id]);
        $this->key($rui, $elsewhere, name: 'Noutro laboratório');
        $tokens = $rui->tokens()->pluck('id', 'name');

        $this->actingAs($ana)->delete(route('agents.destroy', $tokens['Do Rui']))->assertForbidden();
        $this->actingAs($ana)->delete(route('agents.destroy', $ana->tokens()->sole()->id))->assertRedirect();
        $this->actingAs($manager)->get(route('agents.index'))->assertInertia(fn (Assert $page) => $page->has('accesses', 1)->where('accesses.0.person', $rui->name)->where('accesses.0.mine', false)->where('can.create', false));
        $this->actingAs($manager)->delete(route('agents.destroy', $tokens['Noutro laboratório']))->assertNotFound();
        $this->actingAs($manager)->delete(route('agents.destroy', $tokens['Do Rui']))->assertRedirect();

        $this->assertSame(0, $ana->tokens()->count());
        $this->assertSame(['Noutro laboratório'], $rui->tokens()->pluck('name')->all());
    }

    public function test_an_agent_connects_with_its_key_and_is_told_where_it_is(): void
    {
        $person = $this->person($this->lab, [AgentAccess::USE, 'view_samples']);
        $key = $this->key($person, $this->lab);

        $this->talk($key, 'initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => (object) [], 'clientInfo' => ['name' => 'test', 'version' => '1']])
            ->assertOk()->assertJsonPath('result.serverInfo.name', 'GestLab')->assertJsonPath('result.capabilities.tools.listChanged', false);
        $answer = $this->useTool($key, 'laboratory-overview');

        $this->assertSame('Laboratório de águas', $answer['laboratory']['name']);
        $this->assertSame([$person->name, 'Só pode ler.'], [$answer['acting_for'], $answer['access']]);
        $this->assertArrayHasKey('workload', $answer);
        $this->assertFalse(app(AgentSession::class)->isOpen());
    }

    public function test_the_address_takes_nothing_but_an_access_made_for_agents(): void
    {
        $person = $this->person($this->lab, [AgentAccess::USE]);

        $this->talk(null, 'tools/list')->assertUnauthorized();
        $this->talk('1|invented', 'tools/list')->assertUnauthorized();
        $this->talk($person->createToken('Tudo', ['*'])->plainTextToken, 'tools/list')->assertUnauthorized();
        $this->talk($person->createToken('Outro', ['read'])->plainTextToken, 'tools/list')->assertUnauthorized();
        // Being signed in to the app is not an access for agents either.
        $this->actingAs($person);
        $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->assertUnauthorized();
        $this->assertSame(0, AgentRequest::query()->where('user_id', $person->id)->count());
    }

    public function test_an_access_for_agents_opens_nothing_else_in_the_app(): void
    {
        $person = $this->person($this->lab, [AgentAccess::USE, 'view_samples']);
        $key = $this->key($person, $this->lab, writes: true);

        $this->asAgent($key)->getJson('/api/user')->assertUnauthorized();
        $this->asAgent($key)->getJson(route('vap_samples.queue'))->assertUnauthorized();
        $this->asAgent($person->createToken('Integração', ['read'])->plainTextToken)->getJson('/api/user')->assertOk();
    }

    #[DataProvider('endings')]
    public function test_an_access_stops_the_moment_the_person_behind_it_loses_theirs(string $ending): void
    {
        $person = $this->person($this->lab, [AgentAccess::USE]);
        $key = $this->key($person, $this->lab);
        $this->talk($key, 'tools/list')->assertOk();

        match ($ending) {
            'deactivated' => $person->forceFill(['is_active' => false])->save(),
            'unverified' => $person->forceFill(['email_verified_at' => null])->save(),
            'left the laboratory' => DB::table('lab_user')->where('user_id', $person->id)->delete(),
            'permission taken' => $person->revokePermissionTo(AgentAccess::USE),
            'expired' => $person->tokens()->update(['expires_at' => now()->subMinute()]),
            'ended' => $person->tokens()->delete(),
        };

        $this->assertContains($this->talk($key, 'tools/list')->getStatusCode(), [401, 403]);
    }

    /** @return array<string, array{string}> */
    public static function endings(): array
    {
        return collect(['deactivated', 'unverified', 'left the laboratory', 'permission taken', 'expired', 'ended'])->mapWithKeys(fn (string $ending): array => [$ending => [$ending]])->all();
    }

    public function test_an_access_answers_only_for_the_laboratory_it_was_given_for(): void
    {
        $person = $this->person($this->lab, [AgentAccess::USE, 'view_occurrences']);
        $other = VAPLab::factory()->create();
        DB::table('lab_user')->insert(['lab_id' => $other->id, 'user_id' => $person->id]);
        $here = QualityRisk::factory()->create(['lab_id' => $this->lab->id, 'title' => 'Risco daqui']);
        $there = QualityRisk::factory()->create(['lab_id' => $other->id, 'title' => 'Risco do outro laboratório']);
        $key = $this->key($person, $this->lab);

        $this->assertSame(['Risco daqui'], array_column($this->useTool($key, 'find-records', ['type' => 'risks'])['records'], 'title'));
        $this->assertSame('Risco daqui', $this->useTool($key, 'read-record', ['type' => 'risks', 'id' => (string) $here->id])['risk']['title']);
        $this->assertStringContainsString('Não existe esse registo', $this->refusedTool($key, 'read-record', ['type' => 'risks', 'id' => (string) $there->id]));
    }

    public function test_too_many_requests_from_one_access_are_held_back(): void
    {
        $person = $this->person($this->lab, [AgentAccess::USE]);
        $key = $this->key($person, $this->lab);
        foreach (range(1, 120) as $ignored) {
            RateLimiter::hit(md5('agents'.'agent|'.hash('sha256', $key)), 60);
        }

        $this->talk($key, 'tools/list')->assertTooManyRequests();
    }

    public function test_readings_are_forgotten_after_a_while_and_what_was_recorded_is_kept(): void
    {
        $old = ['lab_id' => $this->lab->id, 'created_at' => now()->subDays(AgentRequest::READINGS_KEPT_DAYS + 1)];
        $reading = AgentRequest::factory()->create($old);
        $recent = AgentRequest::factory()->create(['lab_id' => $this->lab->id]);
        $recorded = AgentRequest::factory()->writing()->create($old);

        $this->artisan('model:prune', ['--model' => [AgentRequest::class]])->assertSuccessful();

        $this->assertModelMissing($reading);
        $this->assertModelExists($recent);
        $this->assertModelExists($recorded);
    }
}
