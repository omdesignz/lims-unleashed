<?php

namespace App\Support\Agents;

use App\Models\User;
use App\Models\VAPLab;
use App\Services\LabNetworkAccess;
use Illuminate\Database\Eloquent\Builder;
use Laravel\Sanctum\NewAccessToken;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * The access a person gives to an agent: one laboratory, reading or also writing, until a date.
 * It never reaches further than the person does, and it only opens the agents' address.
 */
class AgentAccess
{
    /** Where agents connect. Their access opens nothing else. */
    public const PATH = 'mcp';

    /** Having an agent of one's own. */
    public const USE = 'use_agents';

    /** Seeing and ending the access of everyone in the laboratory. */
    public const MANAGE = 'manage_agents';

    public const VALIDITY_DAYS = [30, 90, 180, 365];

    private const READ = 'mcp:read';

    private const WRITE = 'mcp:write';

    private const LABORATORY = 'lab:';

    public function __construct(private readonly LabNetworkAccess $laboratories) {}

    public function grant(User $user, VAPLab $laboratory, string $name, bool $writes, int $days): NewAccessToken
    {
        return $user->createToken($name, [self::READ, ...($writes ? [self::WRITE] : []), self::LABORATORY.$laboratory->id], now()->addDays($days));
    }

    /** The ability has to be written in the token: an access to everything is not an access for agents. */
    public static function isAgent(PersonalAccessToken $token): bool
    {
        return in_array(self::READ, $token->abilities ?? [], true);
    }

    public static function writes(PersonalAccessToken $token): bool
    {
        return in_array(self::WRITE, $token->abilities ?? [], true);
    }

    public static function labId(PersonalAccessToken $token): ?int
    {
        foreach ($token->abilities ?? [] as $ability) {
            if (preg_match('/^'.self::LABORATORY.'(\d+)$/', (string) $ability, $found)) {
                return (int) $found[1];
            }
        }

        return null;
    }

    /** The laboratory this access is for, while the person still belongs to it and may still have agents. */
    public function laboratory(PersonalAccessToken $token): ?VAPLab
    {
        $user = $token->tokenable;
        if (! self::isAgent($token) || ! $user instanceof User || ! $user->is_active || ! $user->hasVerifiedEmail() || ! $user->can(self::USE)) {
            return null;
        }

        return $this->laboratories->memberships($user)->firstWhere('id', self::labId($token));
    }

    /** @return Builder<PersonalAccessToken> */
    public function inLaboratory(int $labId): Builder
    {
        return PersonalAccessToken::query()->where('tokenable_type', (new User)->getMorphClass())
            ->whereLike('abilities', '%"'.self::READ.'"%', true)->whereLike('abilities', '%"'.self::LABORATORY.$labId.'"%', true);
    }
}
