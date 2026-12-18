<?php

namespace App\Services;

use App\Enums\ResultApprovalChain;
use App\Models\Result;
use Illuminate\Validation\ValidationException;

class LaboratoryResultStageIntegrity
{
    /**
     * The stage may be recorded now: it belongs to the laboratory's approval
     * chain, the value is filled in and every earlier stage of the chain is done.
     *
     * @param  array<string, mixed>  $row
     */
    public function ensure(Result $result, string $stage, array $row, int $index, ResultApprovalChain $chain = ResultApprovalChain::THREE_LEVELS): void
    {
        $prefix = match ($stage) {
            'analyze' => 'inserted', 'verify' => 'verified', 'approve' => 'approved',
            default => throw ValidationException::withMessages(['action' => 'Etapa inválida.']),
        };
        if (! in_array($stage, $chain->stages(), true)) {
            throw ValidationException::withMessages(['action' => 'Este laboratório aprova os resultados sem a etapa de verificação.']);
        }
        if (! $this->meaningful($row[$prefix.'_value'] ?? null)) {
            throw ValidationException::withMessages(["results.$index.{$prefix}_value" => 'É obrigatório indicar um resultado não vazio.']);
        }
        foreach ($chain->prerequisites($stage) as $previous) {
            if (! $result->exists || blank($result->{$previous.'_date'}) || ! $this->meaningful($result->{$previous.'_value'})) {
                throw ValidationException::withMessages(["results.$index.result_id" => $chain->requiresVerification()
                    ? 'O resultado deve ser inserido, verificado e aprovado por esta ordem.'
                    : 'O resultado deve ser inserido antes de ser aprovado.']);
            }
        }
    }

    /**
     * Four-eyes review, approved on 2026-10-03: insertion, verification and approval
     * of a result are recorded by three different people. A stage recorded by an
     * unknown actor (older evidence without an actor id) does not block review.
     */
    public function ensureIndependentReviewer(Result $result, string $stage, int $operatorId): void
    {
        $earlier = match ($stage) {
            'verify' => ['inserted' => 'Quem inseriu o resultado não o pode verificar.'],
            'approve' => [
                'inserted' => 'Quem inseriu o resultado não o pode aprovar.',
                'verified' => 'Quem verificou o resultado não o pode aprovar.',
            ],
            default => [],
        };

        foreach ($earlier as $prefix => $message) {
            if ($result->{$prefix.'_by_id'} !== null && (int) $result->{$prefix.'_by_id'} === $operatorId) {
                throw ValidationException::withMessages(['results' => $message]);
            }
        }
    }

    private function meaningful(mixed $value): bool
    {
        return (is_string($value) && trim($value) !== '') || is_int($value) || (is_float($value) && is_finite($value));
    }
}
