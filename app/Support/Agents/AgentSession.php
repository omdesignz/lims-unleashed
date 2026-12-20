<?php

namespace App\Support\Agents;

use App\Models\AgentRequest;
use App\Models\User;
use App\Models\VAPLab;
use Laravel\Sanctum\PersonalAccessToken;
use LogicException;

/**
 * The agent being answered right now: whose access it uses, in which laboratory and whether
 * it may write. Empty whenever a person is using the app.
 */
class AgentSession
{
    private ?User $user = null;

    private ?VAPLab $laboratory = null;

    private ?PersonalAccessToken $token = null;

    private ?AgentRequest $request = null;

    public function open(User $user, VAPLab $laboratory, PersonalAccessToken $token): void
    {
        [$this->user, $this->laboratory, $this->token, $this->request] = [$user, $laboratory, $token, null];
    }

    public function close(): void
    {
        [$this->user, $this->laboratory, $this->token, $this->request] = [null, null, null, null];
    }

    public function isOpen(): bool
    {
        return $this->token !== null;
    }

    public function user(): User
    {
        return $this->user ?? throw new LogicException('No agent is being answered.');
    }

    public function laboratory(): VAPLab
    {
        return $this->laboratory ?? throw new LogicException('No agent is being answered.');
    }

    public function labId(): int
    {
        return (int) $this->laboratory()->id;
    }

    public function token(): PersonalAccessToken
    {
        return $this->token ?? throw new LogicException('No agent is being answered.');
    }

    public function canWrite(): bool
    {
        return $this->token !== null && AgentAccess::writes($this->token);
    }

    /** What the agent asked for, kept so that whatever it changes can be traced back to it. */
    public function follow(?AgentRequest $request): void
    {
        $this->request = $request;
    }

    public function request(): AgentRequest
    {
        return $this->request ?? throw new LogicException('The agent has not asked for anything.');
    }

    public function requestId(): ?int
    {
        return $this->request?->id;
    }
}
