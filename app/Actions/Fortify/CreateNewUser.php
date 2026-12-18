<?php

namespace App\Actions\Fortify;

use App\Models\User;
use App\Services\StaffAccountHistory;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\CreatesNewUsers;

class CreateNewUser implements CreatesNewUsers
{
    use PasswordValidationRules;

    public const COMMITMENT = 'Comprometo-me a cumprir as regras de confidencialidade, imparcialidade e segurança do laboratório.';

    public function __construct(private readonly StaffAccountHistory $history) {}

    /** @param array<string, mixed> $input */
    public function create(array $input): User
    {
        $duplicate = 'Já existe uma conta com este endereço. Inicie sessão ou recupere o acesso.';
        $data = Validator::make($input, [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['bail', 'required', 'string', 'max:255', 'email', static function (string $attribute, string $value, Closure $fail) use ($duplicate): void {
                if (User::withTrashed()->whereRaw('lower(email) = lower(?)', [$value])->exists()) {
                    $fail($duplicate);
                }
            }],
            'password' => $this->passwordRules(),
            'terms' => ['accepted'],
        ], [
            'terms.accepted' => 'Confirme que se compromete a cumprir as regras do laboratório.',
            'password.confirmed' => 'As palavras-passe não coincidem.',
        ])->validate();

        try {
            return DB::transaction(function () use ($data): User {
                $user = User::create([
                    'name' => $data['name'], 'email' => $data['email'], 'is_active' => true,
                    'password' => Hash::make($data['password']), 'password_changed_at' => now(), 'password_changed_by_user' => true,
                ]);
                $audit = $this->history->record('staff_account', $user, $user, [
                    'target_user_id' => $user->id, 'commitment' => self::COMMITMENT,
                ], 'registered');
                $this->history->assertPersisted([$audit], $user->id, []);

                return $user;
            });
        } catch (UniqueConstraintViolationException $exception) {
            if ($exception->index !== 'users_email_unique') {
                throw $exception;
            }

            throw ValidationException::withMessages(['email' => $duplicate]);
        }
    }
}
