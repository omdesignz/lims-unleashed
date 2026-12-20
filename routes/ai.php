<?php

use App\Http\Middleware\AuthenticateAgent;
use App\Mcp\Servers\GestlabServer;
use App\Support\Agents\AgentAccess;
use Laravel\Mcp\Facades\Mcp;

/*
|--------------------------------------------------------------------------
| Agents
|--------------------------------------------------------------------------
|
| The address agents connect to. It takes only the accesses created on the
| Agentes page, and answers in the laboratory each one was given for.
|
*/

Mcp::web(AgentAccess::PATH, GestlabServer::class)
    ->middleware(['throttle:agents', AuthenticateAgent::class])
    ->name('agents.mcp');
