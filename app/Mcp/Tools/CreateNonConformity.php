<?php

namespace App\Mcp\Tools;

use App\Models\VAPNonConformity;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Model;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Name('create-nonconformity')]
#[Title('Registar não conformidade')]
#[Description('Abre uma não conformidade com o que se observou. O número é dado pela aplicação e o registo fica aberto: uma pessoa trata a causa, as acções e o fecho. Procure antes com find-records se o desvio já está registado.')]
#[IsDestructive(false)]
class CreateNonConformity extends WritingTool
{
    protected function permission(): string
    {
        return 'add_occurrences';
    }

    protected function fields(JsonSchema $schema): array
    {
        return [
            'title' => $schema->string()->description('O desvio, numa frase.')->required(),
            'description' => $schema->string()->description('O que se observou, onde, quando e que requisito não foi cumprido. Só factos.')->required(),
            'severity' => $schema->string()->enum(['low', 'medium', 'high', 'critical'])->description('A gravidade.')->required(),
            'category' => $schema->string()->enum(['quality', 'safety', 'environmental', 'regulatory', 'other'])->description('A natureza do desvio.')->required(),
            'reported_at' => $schema->string()->description('Quando foi detectada, AAAA-MM-DD ou AAAA-MM-DD HH:MM. Por omissão, agora.'),
            'due_date' => $schema->string()->description('Prazo para tratar, AAAA-MM-DD.'),
            'department_id' => $schema->integer()->description('Departamento, de find-records com type departments.'),
            'occurrence_area' => $schema->string()->description('Área do laboratório.'),
            'sample_id' => $schema->string()->description('Código da amostra afectada.'),
            'test_method' => $schema->string()->description('Método de ensaio afectado.'),
            'equipment_id' => $schema->string()->description('Código do equipamento afectado.'),
            'batch_number' => $schema->string()->description('Lote afectado.'),
            'comments' => $schema->string()->description('Outras notas.'),
        ];
    }

    protected function write(Request $request): Model
    {
        $this->required($request, ['title', 'description', 'severity', 'category']);
        $form = $this->door->page($this->user(), $this->session->laboratory(), 'vap_non_conformities.create', [], ['defaultNcNumber']);

        return $this->submit('vap_non_conformities.store', VAPNonConformity::class, [
            ...$request->all(['title', 'description', 'severity', 'category', 'due_date', 'department_id', 'occurrence_area', 'sample_id', 'test_method', 'equipment_id', 'batch_number', 'comments']),
            'nc_number' => $form['defaultNcNumber'],
            'status' => 'opened',
            'reported_by' => $this->user()->name,
            'reported_at' => $request->get('reported_at') ?: now()->format('Y-m-d H:i:s'),
        ]);
    }

    /** @param  VAPNonConformity  $record */
    protected function result(Model $record): array
    {
        return ['reference' => $record->nc_number, 'message' => "Não conformidade {$record->nc_number} aberta. Falta uma pessoa atribuir o responsável e tratar a causa.", 'url' => route('vap_non_conformities.show', $record)];
    }
}
