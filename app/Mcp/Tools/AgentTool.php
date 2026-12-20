<?php

namespace App\Mcp\Tools;

use App\Models\AgentRequest;
use App\Support\Agents\AgentRefusal;
use App\Support\Agents\AgentRequestLog;
use App\Support\Agents\AgentSession;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use Throwable;

/** What every tool does: it answers within the access it was given, says plainly why it refuses, and leaves a trace. */
abstract class AgentTool extends Tool
{
    public function __construct(protected readonly AgentSession $session, private readonly AgentRequestLog $log) {}

    /** @return array<string, mixed> What to answer. */
    abstract protected function answer(Request $request): array;

    public function shouldRegister(): bool
    {
        return $this->session->isOpen();
    }

    final public function handle(Request $request): Response|ResponseFactory
    {
        $entry = $this->log->start($this->name(), $this instanceof WritingTool, $request->all());

        try {
            $answer = $this->answer($request);
            $this->log->finish($entry, AgentRequest::DONE);

            return Response::structured($answer);
        } catch (Throwable $problem) {
            $refusal = AgentRefusal::of($problem);
            $this->log->finish($entry, $refusal->expected ? AgentRequest::REFUSED : AgentRequest::FAILED, $refusal->message);

            return Response::error($refusal->message);
        }
    }
}
