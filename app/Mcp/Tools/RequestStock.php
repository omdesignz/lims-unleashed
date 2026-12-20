<?php

namespace App\Mcp\Tools;

use App\Models\InventoryNeed;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Model;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Name('request-stock')]
#[Title('Pedir material')]
#[Description('Submete uma necessidade de compra de reagentes ou consumíveis do catálogo. Não encomenda nada: o pedido segue para aprovação de uma pessoa.')]
#[IsDestructive(false)]
class RequestStock extends WritingTool
{
    protected function permission(): string
    {
        return 'view_inventory';
    }

    protected function fields(JsonSchema $schema): array
    {
        return [
            'department_id' => $schema->integer()->description('O departamento que pede, de find-records com type departments.')->required(),
            'items' => $schema->array()->min(1)->max(50)->items($schema->object([
                'inventory_item_id' => $schema->integer()->description('O artigo, de find-records com type inventory-items.')->required(),
                'quantity_requested' => $schema->number()->description('A quantidade, na unidade do artigo.')->required(),
                'notes' => $schema->string()->description('Notas desta linha.'),
            ]))->description('O que se pede.')->required(),
            'needed_by_date' => $schema->string()->description('Para quando é preciso, AAAA-MM-DD.'),
            'justification' => $schema->string()->description('Porque é preciso.'),
        ];
    }

    protected function write(Request $request): Model
    {
        $this->required($request, ['department_id', 'items']);

        return $this->submit('vap-inventory.needs.store', InventoryNeed::class, $request->all(['department_id', 'items', 'needed_by_date', 'justification']));
    }

    /** @param  InventoryNeed  $record */
    protected function result(Model $record): array
    {
        return ['reference' => $record->reference, 'message' => "Necessidade {$record->reference} submetida para aprovação.", 'url' => route('vap-inventory.needs.show', $record)];
    }
}
