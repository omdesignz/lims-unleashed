<?php

namespace App\Support\Agents;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/** Why something was not done, in words an agent can act on. */
final readonly class AgentRefusal
{
    private function __construct(public string $message, public bool $expected) {}

    public static function of(Throwable $problem): self
    {
        if ($problem instanceof ValidationException) {
            $lines = [];
            foreach ($problem->errors() as $field => $messages) {
                $lines[] = "{$field}: ".implode(' ', $messages);
            }

            return new self("O pedido tem de ser corrigido.\n".implode("\n", $lines), true);
        }
        if ($problem instanceof ModelNotFoundException) {
            return new self('Não existe esse registo neste laboratório.', true);
        }

        $status = match (true) {
            $problem instanceof AuthorizationException => 403,
            $problem instanceof AuthenticationException => 401,
            $problem instanceof HttpExceptionInterface => $problem->getStatusCode(),
            $problem instanceof HttpResponseException => $problem->getResponse()->getStatusCode(),
            default => 500,
        };
        if ($status >= 500) {
            report($problem);

            return new self('Ocorreu um erro interno e nada foi confirmado. Veja no registo se a operação ficou feita antes de repetir.', false);
        }

        $own = $problem instanceof HttpExceptionInterface ? trim($problem->getMessage()) : '';

        return new self(match (true) {
            $status === 403 => trim('A pessoa que deu este acesso não tem permissão para isto. '.$own),
            $status === 404 => $own !== '' ? $own : 'Não existe esse registo neste laboratório.',
            $status === 429 => 'Demasiados pedidos seguidos. Espere um minuto.',
            $own !== '' => $own,
            default => 'O pedido não pôde ser feito no estado actual do registo.',
        }, true);
    }
}
