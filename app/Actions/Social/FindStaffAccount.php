<?php

namespace App\Actions\Social;

use App\Models\User;
use App\Services\StaffAccountHistory;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Socialite\Contracts\User as SocialIdentity;

/**
 * Finds the staff account behind a Google, GitHub or Microsoft identity.
 *
 * Only accounts that already exist can enter: new people register first, because registration
 * records their commitment to the laboratory's rules.
 */
final class FindStaffAccount
{
    private const IDENTIFIERS = ['google' => 'google_id', 'github' => 'github_id', 'microsoft' => 'microsoft_id'];

    public function __construct(private readonly StaffAccountHistory $history) {}

    /** @throws ValidationException when the identity cannot open an account */
    public function execute(string $service, SocialIdentity $identity): User
    {
        $column = self::IDENTIFIERS[$service];
        $id = (string) $identity->getId();
        if ($id === '') {
            $this->refuse('O serviço não identificou a conta. Entre com a sua palavra-passe.');
        }

        return DB::transaction(function () use ($service, $identity, $column, $id): User {
            $account = User::query()->where($column, $id)->first();
            if (! $account) {
                return $this->link($service, $identity, $column, $id);
            }
            $this->requireActive($account);

            return $account;
        });
    }

    /** The first visit joins the identity to the account with the same address, once both sides have proved it. */
    private function link(string $service, SocialIdentity $identity, string $column, string $id): User
    {
        $email = trim((string) $identity->getEmail());
        $raw = property_exists($identity, 'user') ? (array) $identity->user : [];
        if ($email === '' || ($service === 'google' && ($raw['email_verified'] ?? false) !== true)) {
            $this->refuse('O serviço não confirmou o seu endereço de correio electrónico. Entre com a sua palavra-passe.');
        }

        $account = User::query()->whereRaw('lower(email) = lower(?)', [$email])->lockForUpdate()->first();
        if (! $account) {
            $this->refuse('Não existe uma conta com este endereço. Crie primeiro a conta ou peça acesso à administração do laboratório.');
        }
        $this->requireActive($account);
        if (! $account->hasVerifiedEmail()) {
            $this->refuse('Entre com a sua palavra-passe e confirme o endereço de correio electrónico antes de usar este serviço.');
        }
        if (filled($account->{$column})) {
            $this->refuse('Esta conta já está associada a outra identidade deste serviço. Entre com a sua palavra-passe.');
        }

        $before = $this->history->snapshot($account->id);
        $account->forceFill([
            $column => $id,
            ...($service === 'microsoft' ? ['microsoft_data' => [
                'display_name' => $raw['displayName'] ?? null,
                'job_title' => $raw['jobTitle'] ?? null,
                'department' => $raw['department'] ?? null,
                'office_location' => $raw['officeLocation'] ?? null,
            ]] : []),
        ])->saveOrFail();
        $audit = $this->history->record('staff_account', $account, $account, [
            'target_user_id' => $account->id, 'service' => $service,
        ], 'identity_linked');
        $this->history->assertPersisted([$audit], $account->id, $before);

        return $account;
    }

    private function requireActive(User $account): void
    {
        if (! $account->is_active) {
            $this->refuse('Esta conta está desactivada. Contacte a administração do laboratório.');
        }
    }

    private function refuse(string $message): never
    {
        throw ValidationException::withMessages(['social' => $message]);
    }
}
