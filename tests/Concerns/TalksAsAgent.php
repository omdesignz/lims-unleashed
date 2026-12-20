<?php

namespace Tests\Concerns;

use App\Models\User;
use App\Models\VAPLab;
use App\Support\Agents\AgentAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Permission;

/** Talks to the agents' address the way an agent does: over HTTP, with its key and nothing else. */
trait TalksAsAgent
{
    /** @param  list<string>  $permissions */
    private function person(VAPLab $lab, array $permissions = []): User
    {
        $person = User::factory()->create(['is_active' => true, 'email_verified_at' => now()]);
        DB::table('lab_user')->insert(['lab_id' => $lab->id, 'user_id' => $person->id]);
        $person->givePermissionTo(array_map(fn (string $name) => Permission::findOrCreate($name, 'web'), $permissions));

        return $person;
    }

    private function key(User $person, VAPLab $lab, bool $writes = false, string $name = 'Claude'): string
    {
        return app(AgentAccess::class)->grant($person, $lab, $name, $writes, 30)->plainTextToken;
    }

    private function asAgent(?string $key): static
    {
        // Each request comes from outside: nothing is remembered from the one before.
        $this->app['auth']->forgetGuards();
        $this->app['auth']->shouldUse('web');
        $this->flushHeaders();

        return $key === null ? $this : $this->withToken($key);
    }

    /** @param  array<string, mixed>  $params */
    private function talk(?string $key, string $method, array $params = []): TestResponse
    {
        return $this->asAgent($key)->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => (object) $params]);
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function useTool(string $key, string $tool, array $arguments = []): array
    {
        $answer = $this->talk($key, 'tools/call', ['name' => $tool, 'arguments' => (object) $arguments])->assertOk();
        $this->assertNotTrue($answer->json('result.isError'), (string) $answer->json('result.content.0.text'));
        $this->assertNotNull($answer->json('result.structuredContent'), (string) $answer->getContent());

        return $answer->json('result.structuredContent');
    }

    /** @param  array<string, mixed>  $arguments */
    private function refusedTool(string $key, string $tool, array $arguments = []): string
    {
        $answer = $this->talk($key, 'tools/call', ['name' => $tool, 'arguments' => (object) $arguments]);
        $this->assertTrue($answer->json('error') !== null || $answer->json('result.isError') === true, (string) $answer->getContent());

        return $answer->json('error.message') ?? $answer->json('result.content.0.text');
    }
}
