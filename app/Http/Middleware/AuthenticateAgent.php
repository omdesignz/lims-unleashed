<?php

namespace App\Http\Middleware;

use App\Support\Agents\AgentAccess;
use App\Support\Agents\AgentSession;
use Closure;
use Illuminate\Auth\AuthManager;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/** Answers an agent in the laboratory its access was given for, and only while that access still stands. */
class AuthenticateAgent
{
    public function __construct(private readonly AuthManager $auth, private readonly AgentAccess $access, private readonly AgentSession $session) {}

    /** @param  Closure(Request): (Response)  $next */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user('sanctum');
        $token = $user?->currentAccessToken();
        abort_unless($token instanceof PersonalAccessToken && AgentAccess::isAgent($token), 401, 'Este endereço só aceita acessos criados para agentes.');
        $laboratory = $this->access->laboratory($token);
        abort_unless($laboratory, 403, 'Este acesso deixou de servir. Crie outro na página Agentes.');

        $guard = $this->auth->getDefaultDriver();
        $this->auth->shouldUse('sanctum');
        $this->session->open($user, $laboratory, $token);
        $request->attributes->set('sample_laboratory_id', (int) $laboratory->id);
        $request->attributes->set('proposal_laboratory_id', (int) $laboratory->id);

        try {
            return $next($request);
        } finally {
            $request->attributes->remove('sample_laboratory_id');
            $request->attributes->remove('proposal_laboratory_id');
            $this->session->close();
            $this->auth->shouldUse($guard);
        }
    }
}
