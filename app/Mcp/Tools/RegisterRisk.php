<?php

namespace App\Mcp\Tools;

use App\Models\QualityRisk;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Model;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Name('register-risk')]
#[Title('Registar risco ou oportunidade')]
#[Description('Regista um risco ou uma oportunidade com a primeira avaliação. Probabilidade e impacto vão de 1 (baixo) a 5 (alto). A avaliação fica como proposta até uma pessoa a rever.')]
#[IsDestructive(false)]
class RegisterRisk extends WritingTool
{
    protected function permission(): string
    {
        return QualityRisk::MANAGE;
    }

    protected function fields(JsonSchema $schema): array
    {
        return [
            'kind' => $schema->string()->enum(array_keys(QualityRisk::KINDS))->description('risk ou opportunity.')->required(),
            'area' => $schema->string()->enum(array_keys(QualityRisk::AREAS))->description('A área do sistema de gestão.')->required(),
            'title' => $schema->string()->description('O risco ou a oportunidade, numa frase.')->required(),
            'likelihood' => $schema->integer()->min(1)->max(5)->description('Probabilidade, de 1 a 5.')->required(),
            'impact' => $schema->integer()->min(1)->max(5)->description('Impacto, de 1 a 5.')->required(),
            'cause' => $schema->string()->description('Porque pode acontecer.'),
            'effect' => $schema->string()->description('O que acontece se se verificar.'),
            'controls' => $schema->string()->description('O que já existe para o controlar.'),
            'plan' => $schema->string()->description('O que se propõe fazer.'),
            'due_at' => $schema->string()->description('Prazo do plano, AAAA-MM-DD.'),
            'review_interval_months' => $schema->integer()->min(1)->max(60)->description('De quantos em quantos meses se volta a avaliar.'),
        ];
    }

    protected function write(Request $request): Model
    {
        $this->required($request, ['kind', 'area', 'title', 'likelihood', 'impact']);

        return $this->submit('risks.store', QualityRisk::class,
            $request->all(['kind', 'area', 'title', 'likelihood', 'impact', 'cause', 'effect', 'controls', 'plan', 'due_at', 'review_interval_months']));
    }

    /** @param  QualityRisk  $record */
    protected function result(Model $record): array
    {
        return ['reference' => $record->reference(), 'message' => "{$record->reference()} registado. Falta uma pessoa rever a avaliação e indicar o responsável.", 'url' => route('risks.show', $record)];
    }
}
