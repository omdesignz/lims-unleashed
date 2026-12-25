<?php

namespace App\Mcp\Tools;

use App\Models\Complaint;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Model;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Name('register-complaint')]
#[Title('Registar reclamação')]
#[Description('Regista a reclamação de um cliente tal como foi feita. Fica aberta, à espera de uma pessoa que confirme a recepção e a trate.')]
#[IsDestructive(false)]
class RegisterComplaint extends WritingTool
{
    protected function permission(): string
    {
        return 'add_occurrences';
    }

    protected function fields(JsonSchema $schema): array
    {
        return [
            'title' => $schema->string()->description('O assunto, numa frase.')->required(),
            'description' => $schema->string()->description('O que a pessoa reclamou, pelas palavras dela sempre que possível.')->required(),
            'severity' => $schema->string()->enum(['low', 'medium', 'high', 'critical'])->description('A gravidade.')->required(),
            'reported_by_name' => $schema->string()->description('Quem reclamou.')->required(),
            'category' => $schema->string()->enum(array_keys(Complaint::CATEGORIES))->description('Tipo de reclamação. Por omissão, other.'),
            'subject_reference' => $schema->string()->description('Lote, amostra ou documento indicado pelo cliente.'),
            'expected_outcome' => $schema->string()->description('Solução pedida pelo cliente, se indicada.'),
            'reported_by_email' => $schema->string()->description('O e-mail de quem reclamou.'),
            'confidentiality_level' => $schema->string()->enum(['public', 'internal', 'confidential', 'restricted'])->description('Por omissão, internal.'),
            'received_at' => $schema->string()->description('Quando foi recebida, AAAA-MM-DD ou AAAA-MM-DD HH:MM. Por omissão, agora.'),
            'customer_id' => $schema->integer()->description('O cliente, de find-records com type customers.'),
        ];
    }

    protected function write(Request $request): Model
    {
        $this->required($request, ['title', 'description', 'severity', 'reported_by_name']);

        return $this->submit('complaints.store', Complaint::class, [
            'confidentiality_level' => 'internal', 'category' => 'other',
            ...array_filter($request->all(['title', 'description', 'severity', 'reported_by_name', 'reported_by_email', 'confidentiality_level', 'received_at', 'customer_id', 'category', 'subject_reference', 'expected_outcome']), filled(...)),
        ])->refresh();
    }

    /** @param  Complaint  $record */
    protected function result(Model $record): array
    {
        return ['reference' => $record->reference, 'message' => "Reclamação {$record->reference} registada. Falta uma pessoa confirmar a recepção ao cliente.", 'url' => route('complaints.show', $record)];
    }
}
