<?php

namespace App\Mcp\Tools;

use App\Models\InventoryItem;
use App\Models\ReagentConsumption;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Model;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Name('consume-reagent')]
#[Title('Registar consumo de reagente')]
#[Description('Dá saída de um reagente gasto numa análise e actualiza o stock. Os armazéns e os lotes vêm em read-record do artigo.')]
#[IsDestructive(false)]
class ConsumeReagent extends WritingTool
{
    protected function permission(): string
    {
        return 'add_reagent_consumption';
    }

    protected function fields(JsonSchema $schema): array
    {
        return [
            'item_id' => $schema->integer()->description('O reagente, de find-records com type inventory-items.')->required(),
            'warehouse_id' => $schema->integer()->description('O armazém de onde saiu.')->required(),
            'quantity_used' => $schema->number()->description('A quantidade gasta, na unidade do artigo.')->required(),
            'used_by' => $schema->string()->description('Quem gastou. Por omissão, a pessoa que deu este acesso.'),
            'batch_id' => $schema->integer()->description('O lote, quando o artigo é gerido por lotes.'),
            'used_at' => $schema->string()->description('Quando foi gasto, AAAA-MM-DD.'),
            'project' => $schema->string()->description('O projecto ou ensaio.'),
            'remarks' => $schema->string()->description('Notas.'),
        ];
    }

    protected function write(Request $request): Model
    {
        $this->required($request, ['item_id', 'warehouse_id', 'quantity_used']);

        return $this->submit('vap-inventory.items.reagents.consume', ReagentConsumption::class, [
            'used_by' => $this->user()->name,
            ...array_filter($request->all(['warehouse_id', 'quantity_used', 'used_by', 'batch_id', 'used_at', 'project', 'remarks']), filled(...)),
        ], ['item' => $request->integer('item_id')]);
    }

    /** @param  ReagentConsumption  $record */
    protected function result(Model $record): array
    {
        $item = InventoryItem::query()->withTrashed()->find($record->reagent_id);

        return ['reference' => (string) $item?->name, 'message' => "Consumo de {$item?->name} registado e stock actualizado.", 'url' => route('vap-inventory.items.show', $record->reagent_id)];
    }
}
