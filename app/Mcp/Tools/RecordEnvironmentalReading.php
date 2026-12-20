<?php

namespace App\Mcp\Tools;

use App\Models\EnvironmentalCondition;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Model;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Name('record-environmental-reading')]
#[Title('Registar condições ambientais')]
#[Description('Regista uma leitura de temperatura, humidade, pressão ou CO₂ numa área. Indique os limites da área para a aplicação dizer se está dentro deles. Nunca estime um valor: registe só o que foi lido num instrumento.')]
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
            'area' => $schema->string()->description('A área, com o nome já usado em leituras anteriores.')->required(),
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
            'notes' => $schema->string()->description('Notas, por exemplo o instrumento usado.'),
        ];
    }

    protected function write(Request $request): Model
    {
        $this->required($request, ['area']);
        $when = (string) $request->get('recorded_at');

        return $this->submit('environmental-conditions.store', EnvironmentalCondition::class, [
            ...$request->all(['area', 'location', 'temperature_c', 'temperature_min_c', 'temperature_max_c', 'humidity_percent', 'humidity_min_percent', 'humidity_max_percent', 'pressure_kpa', 'co2_ppm', 'notes']),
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
        $state = ['critical' => 'Está fora dos limites: avise uma pessoa.', 'within_limits' => 'Está dentro dos limites.'][$record->status] ?? 'Sem limites indicados, não foi avaliada.';

        return ['reference' => "{$record->area}, {$record->recorded_at->format('d/m/Y H:i')}", 'message' => "Leitura registada. {$state}", 'url' => route('environmental-conditions.index', ['area' => $record->area]), 'status' => $record->status];
    }
}
