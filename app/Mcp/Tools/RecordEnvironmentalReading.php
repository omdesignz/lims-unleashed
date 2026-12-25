<?php

namespace App\Mcp\Tools;

use App\Models\EnvironmentalCondition;
use App\Models\EnvironmentalPlan;
use App\Models\InventoryItem;
use App\Support\EnvironmentalLimits;
use App\Support\EquipmentStatus;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Name('record-environmental-reading')]
#[Title('Registar condições ambientais')]
#[Description('Regista uma leitura de temperatura, humidade, pressão ou CO₂ numa área. Consulte environmental-plans para identificar o ponto. Os limites do plano aplicam-se automaticamente. Registe apenas valores medidos e o equipamento efectivamente utilizado.')]
#[IsDestructive(false)]
class RecordEnvironmentalReading extends WritingTool
{
    protected function permission(): string
    {
        return 'add_temperatures';
    }

    protected function fields(JsonSchema $schema): array
    {
        return [
            'plan_id' => $schema->integer()->description('ID do ponto de environmental-plans, se houver.'),
            'equipment_id' => $schema->integer()->description('ID confirmado do instrumento utilizado. Obrigatório se o plano definir equipamento.'),
            'area' => $schema->string()->description('Nome da área. Obrigatório para uma leitura sem plano.'),
            'location' => $schema->string()->description('O ponto dentro da área.'),
            'recorded_at' => $schema->string()->description('Quando foi lida, AAAA-MM-DD HH:MM. Por omissão, agora.'),
            'temperature_c' => $schema->number()->description('Temperatura em °C.'),
            'temperature_min_c' => $schema->number()->description('Limite inferior da temperatura.'),
            'temperature_max_c' => $schema->number()->description('Limite superior da temperatura.'),
            'humidity_percent' => $schema->number()->description('Humidade relativa em %.'),
            'humidity_min_percent' => $schema->number()->description('Limite inferior da humidade.'),
            'humidity_max_percent' => $schema->number()->description('Limite superior da humidade.'),
            'pressure_kpa' => $schema->number()->description('Pressão em kPa.'),
            'co2_ppm' => $schema->number()->description('CO₂ em ppm.'),
            'pressure_min_kpa' => $schema->number()->description('Pressão mínima em kPa.'),
            'pressure_max_kpa' => $schema->number()->description('Pressão máxima em kPa.'),
            'co2_min_ppm' => $schema->number()->description('CO₂ mínimo em ppm.'),
            'co2_max_ppm' => $schema->number()->description('CO₂ máximo em ppm.'),
            'notes' => $schema->string()->description('Notas, por exemplo o instrumento usado.'),
        ];
    }

    protected function write(Request $request): Model
    {
        $lab = $this->session->labId();
        $context = [];
        abort_unless($this->user()->can('view_temperatures'), 403);
        if ($request->get('plan_id') !== null) {
            $plan = EnvironmentalPlan::where('lab_id', $lab)->where('active', true)->find((int) $request->get('plan_id'));
            if (! $plan) {
                throw ValidationException::withMessages(['plan_id' => 'Escolha um ponto activo deste laboratório.']);
            }
            $context = ['plan_id' => $plan->id, 'plan_revision' => $plan->revision()];
        } else {
            $this->required($request, ['area']);
        }
        if ($request->get('equipment_id') !== null) {
            abort_unless($this->user()->can('view_iequipments'), 403);
            $item = InventoryItem::forLaboratory($lab)->equipment()->find((int) $request->get('equipment_id'));
            if (! $item) {
                throw ValidationException::withMessages(['equipment_id' => 'Confirme o equipamento do laboratório.']);
            }
            $context += ['equipment_id' => $item->id, 'equipment_revision' => EquipmentStatus::revision($item, $item->equipmentControl)];
        }
        $when = (string) $request->get('recorded_at');

        return $this->submit('environmental-conditions.store', EnvironmentalCondition::class, [
            ...$context,
            ...$request->all(['area', 'location', ...array_keys(EnvironmentalLimits::CHANNELS), ...EnvironmentalLimits::FIELDS, 'notes']),
            'recorded_at' => match (true) {
                $when === '' => now()->format('Y-m-d H:i:s'),
                preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $when) === 1 => $when.':00',
                default => $when,
            },
        ]);
    }

    /** @param  EnvironmentalCondition  $record */
    protected function result(Model $record): array
    {
        $state = ['critical' => 'Está fora dos limites: avise uma pessoa.', 'within_limits' => 'Está dentro dos limites.'][$record->status] ?? 'Sem avaliação completa. Confirme os limites aplicáveis.';

        return ['reference' => "{$record->area}, {$record->recorded_at->format('d/m/Y H:i')}", 'message' => "Leitura registada. {$state}", 'url' => $record->status === 'critical'
            ? route('environmental-conditions.deviations.show', $record->id)
            : route('environmental-conditions.index', ['reading' => $record->id]), 'status' => $record->status];
    }
}
