<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ProductionOperationsAccessTest extends TestCase
{
    use DatabaseTransactions;

    #[DataProvider('accounts')]
    public function test_horizon_requires_an_active_verified_administrator(string $environment, ?bool $admin, bool $active, bool $verified): void
    {
        $this->app->instance('env', $environment);
        if ($admin !== null) {
            $user = User::factory()->create(['is_active' => $active, 'email_verified_at' => $verified ? now() : null]);
            if ($admin) {
                $user->assignRole(Role::findOrCreate('admin', 'web'));
            }
            $this->actingAs($user);
        }

        $response = $this->get('/horizon');
        if ($admin && $active && $verified) {
            $response->assertOk();
        } else {
            $response->assertForbidden();
            $this->getJson('/horizon/api/stats')->assertForbidden();
        }
    }

    /** @return array<string, array{string, ?bool, bool, bool}> */
    public static function accounts(): array
    {
        $accounts = [
            'guest' => [null, false, false],
            'ordinary account' => [false, true, true],
            'inactive administrator' => [true, false, true],
            'unverified administrator' => [true, true, false],
            'administrator' => [true, true, true],
        ];

        $cases = [];
        foreach (['production', 'local'] as $environment) {
            foreach ($accounts as $name => $account) {
                $cases[$environment.' '.$name] = [$environment, ...$account];
            }
        }

        return $cases;
    }
}
