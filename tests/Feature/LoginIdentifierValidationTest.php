<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LoginIdentifierValidationTest extends TestCase
{
    use DatabaseTransactions;

    #[DataProvider('invalidIdentifiers')]
    public function test_invalid_staff_identifiers_return_validation_errors_instead_of_querying_a_nonexistent_column(string $identifier): void
    {
        $this->postJson(route('login'), ['email' => $identifier, 'password' => 'invalid-password'])
            ->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->assertGuest('web');
    }

    /** @return array<string, array{string}> */
    public static function invalidIdentifiers(): array
    {
        return ['trailing punctuation' => ['demo@gestlab.test.'], 'tax identifier' => ['123456789'], 'username' => ['demo']];
    }

    public function test_staff_email_login_still_checks_the_password(): void
    {
        $user = User::factory()->create(['is_active' => true, 'password' => Hash::make('ReleaseFixture123!')]);
        $this->postJson(route('login'), ['email' => $user->email, 'password' => 'wrong-password'])
            ->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->assertGuest('web');
        $this->post(route('login'), ['email' => $user->email, 'password' => 'ReleaseFixture123!'])->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($user, 'web');
    }
}
