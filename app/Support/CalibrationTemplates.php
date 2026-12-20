<?php

namespace App\Support;

/**
 * Starting points for a laboratory's own procedures, one for each common kind of instrument.
 * A contribution that only the laboratory can quantify comes without a value, and a procedure
 * with a missing value cannot be put in force.
 */
final class CalibrationTemplates
{
    /** @return array<string, array<string, mixed>> */
    public static function all(): array
    {
        $repeatability = ['key' => 'repeatability', 'label' => 'Repetibilidade', 'source' => 'repeatability'];
        $resolution = ['key' => 'resolution', 'label' => 'Resolução do instrumento', 'source' => 'resolution'];
        $standard = ['key' => 'standard', 'label' => 'Certificado do padrão', 'source' => 'standard'];
        $drift = ['key' => 'drift', 'label' => 'Deriva do padrão', 'source' => 'drift'];
        $hysteresis = ['key' => 'hysteresis', 'label' => 'Histerese', 'source' => 'hysteresis'];

        return [
            'balance' => self::template('Balanças não automáticas', 'mass', CalibrationEngine::INDICATION, 'g', 'EURAMET cg-18', [
                'description' => 'Erro de indicação com pesos-padrão, repetibilidade e excentricidade. Centre a carga, espere pela estabilização e leia também o zero antes de cada carga.',
                'points' => self::percent([10, 25, 50, 75, 100]), 'repetitions' => 1,
                'checks' => ['repeatability' => ['readings' => 5, 'load' => ['value' => 50, 'kind' => 'percent']], 'eccentricity' => ['positions' => 5, 'load' => ['value' => 33, 'kind' => 'percent']]],
                'components' => [
                    $repeatability, $resolution, ['key' => 'zero', 'label' => 'Resolução no zero', 'source' => 'resolution'],
                    ['key' => 'eccentricity', 'label' => 'Excentricidade', 'source' => 'eccentricity'], $standard, $drift,
                    self::fixed('buoyancy', 'Impulsão do ar', 0.000375, 'percent'),
                ],
            ]),
            'weights' => self::template('Pesos', 'mass', CalibrationEngine::SUBSTITUTION, 'g', 'OIML R 111-1', [
                'description' => 'Pesagem por substituição: em cada ciclo, o peso-padrão e depois o peso a calibrar no mesmo comparador.',
                'points' => self::absolute([100]), 'repetitions' => 5,
                'components' => [
                    $repeatability, ['key' => 'comparator', 'label' => 'Resolução do comparador', 'source' => 'resolution', 'value' => null], $standard, $drift,
                    self::fixed('buoyancy', 'Impulsão do ar'),
                ],
            ]),
            'thermometer' => self::template('Termómetros e sondas', 'temperature', CalibrationEngine::COMPARISON, '°C', 'Comparação em banho ou bloco', [
                'description' => 'Leitura lado a lado com o termómetro-padrão, depois de o meio estabilizar em cada temperatura.',
                'points' => self::absolute([0, 25, 50, 75, 100]), 'repetitions' => 5,
                'components' => [
                    $repeatability, $resolution, $standard, $drift,
                    self::fixed('uniformity', 'Uniformidade do banho'), self::fixed('stability', 'Estabilidade do banho'),
                ],
            ]),
            'hygrometer' => self::template('Higrómetros', 'humidity', CalibrationEngine::COMPARISON, '%HR', 'Comparação em câmara climática', [
                'description' => 'Comparação com o higrómetro-padrão à mesma temperatura da câmara. Espere pelo equilíbrio em cada patamar.',
                'points' => self::absolute([30, 50, 75]), 'directions' => 'up_down', 'repetitions' => 5,
                'components' => [$repeatability, $resolution, $hysteresis, $standard, $drift, self::fixed('uniformity', 'Uniformidade da câmara')],
            ]),
            'pressure' => self::template('Manómetros e transmissores de pressão', 'pressure', CalibrationEngine::COMPARISON, 'bar', 'EURAMET cg-17', [
                'description' => 'Pressão a subir e a descer. Faça três pré-cargas até ao máximo da escala antes de medir.',
                'points' => self::percent([0, 25, 50, 75, 100]), 'directions' => 'up_down', 'repetitions' => 2,
                'components' => [$repeatability, $resolution, $hysteresis, $standard, $drift],
                'environment' => ['temperature_min' => 18, 'temperature_max' => 28],
            ]),
            'caliper' => self::template('Paquímetros', 'length', CalibrationEngine::INDICATION, 'mm', 'ISO 13385-1', [
                'description' => 'Erro de indicação com blocos-padrão em vários pontos da escala. Os blocos podem ser combinados.',
                'points' => self::percent([0, 20, 40, 60, 80, 100]), 'repetitions' => 3,
                'components' => [
                    $repeatability, $resolution, $standard, $drift,
                    self::fixed('expansion', 'Diferença de temperatura entre bloco e instrumento (1 °C)', 0.00115, 'percent'),
                ],
                'environment' => ['temperature_min' => 18, 'temperature_max' => 22],
            ]),
            'pipette' => self::template('Pipetas de pistão', 'volume', CalibrationEngine::MEASURE, 'µL', 'ISO 8655-6', [
                'description' => 'Método gravimétrico: dez doses por volume, pesadas em mg. Em cada ordem, indique o factor Z para a temperatura da água e a pressão do dia.',
                'points' => self::percent([10, 50, 100]), 'repetitions' => 10, 'conversion_factor' => 1.0029,
                'components' => [
                    $repeatability, $standard, $drift, ['key' => 'balance', 'label' => 'Resolução da balança', 'source' => 'resolution', 'value' => null],
                    self::fixed('water', 'Temperatura da água (0,5 °C)', 0.0104, 'percent'), self::fixed('evaporation', 'Evaporação'),
                ],
                'environment' => ['temperature_min' => 15, 'temperature_max' => 30, 'humidity_min' => 45, 'humidity_max' => 80],
            ]),
            'glassware' => self::template('Material volumétrico de vidro', 'volume', CalibrationEngine::MEASURE, 'mL', 'ISO 4787', [
                'description' => 'Volume por pesagem de água destilada. Em cada ordem, indique o factor Z para a temperatura da água e a pressão do dia.',
                'points' => self::percent([100]), 'repetitions' => 3, 'conversion_factor' => 1.0029,
                'components' => [$repeatability, $standard, $drift, self::fixed('meniscus', 'Leitura do menisco'), self::fixed('water', 'Temperatura da água (0,5 °C)', 0.0104, 'percent')],
            ]),
            'force' => self::template('Máquinas de ensaio de força', 'force', CalibrationEngine::COMPARISON, 'kN', 'ISO 7500-1', [
                'description' => 'Três séries crescentes contra o transdutor de força, depois de três pré-cargas à força máxima.',
                'points' => self::percent([20, 40, 60, 80, 100]), 'repetitions' => 3,
                'components' => [$repeatability, $resolution, $standard, $drift],
                'tolerance' => ['absolute' => null, 'percent_reading' => 1, 'percent_span' => null],
                'environment' => ['temperature_min' => 10, 'temperature_max' => 35],
            ]),
            'voltmeter' => self::template('Multímetros, tensão contínua', 'electrical', CalibrationEngine::INDICATION, 'V', 'EURAMET cg-15', [
                'description' => 'Valores gerados por um calibrador. Crie um procedimento por grandeza e por gama.',
                'points' => self::percent([10, 50, 90]), 'repetitions' => 3,
                'components' => [$repeatability, $resolution, $standard, $drift],
                'environment' => ['temperature_min' => 18, 'temperature_max' => 28],
            ]),
            'ph' => self::template('Medidores de pH', 'chemical', CalibrationEngine::INDICATION, 'pH', 'Soluções-tampão certificadas', [
                'description' => 'Leitura em soluções-tampão certificadas, com o eléctrodo já ajustado e a temperatura da solução registada.',
                'points' => self::absolute([4, 7, 10]), 'repetitions' => 3,
                'components' => [$repeatability, $resolution, $standard, self::fixed('temperature', 'Temperatura da solução')],
            ]),
            'timer' => self::template('Cronómetros e temporizadores', 'time', CalibrationEngine::COMPARISON, 's', 'NIST SP 960-12', [
                'description' => 'Comparação directa com um contador ou uma hora de referência, com início e fim simultâneos.',
                'points' => self::absolute([60, 600, 3600]), 'repetitions' => 5,
                'components' => [$repeatability, $resolution, $standard, $drift, self::fixed('reaction', 'Tempo de reacção do operador')],
            ]),
            'blank' => self::template('Procedimento em branco', 'other', CalibrationEngine::INDICATION, '', null, [
                'description' => null, 'points' => self::percent([0, 50, 100]), 'repetitions' => 3, 'components' => [$repeatability, $resolution, $standard, $drift],
            ]),
        ];
    }

    /** Every key a configuration has, with nothing decided. @return array<string, mixed> */
    public static function blankConfiguration(): array
    {
        return [
            'points' => [], 'repetitions' => 3, 'directions' => 'up', 'conversion_factor' => null,
            'checks' => ['repeatability' => null, 'eccentricity' => null], 'components' => [],
            'tolerance' => ['absolute' => null, 'percent_reading' => null, 'percent_span' => null],
            'decision_rule' => 'guard', 'cmc' => ['absolute' => null, 'percent_reading' => null],
            'environment' => ['temperature_min' => null, 'temperature_max' => null, 'humidity_min' => null, 'humidity_max' => null],
            'accredited' => false,
        ];
    }

    /** @param array<string, mixed> $options @return array<string, mixed> */
    private static function template(string $title, string $discipline, string $model, string $unit, ?string $reference, array $options): array
    {
        $description = $options['description'];
        unset($options['description']);
        $configuration = [...self::blankConfiguration(), ...$options];
        $configuration['checks'] += ['repeatability' => null, 'eccentricity' => null];
        $configuration['environment'] += self::blankConfiguration()['environment'];
        $configuration['components'] = array_map(fn (array $component): array => $component + [
            'value' => null, 'value_unit' => 'absolute', 'distribution' => 'rectangular', 'sensitivity' => 1, 'degrees_of_freedom' => null,
        ], $configuration['components']);

        return ['title' => $title, 'discipline' => $discipline, 'model' => $model, 'unit' => $unit, 'method_reference' => $reference, 'description' => $description, 'configuration' => $configuration];
    }

    /** @return array<string, mixed> */
    private static function fixed(string $key, string $label, ?float $value = null, string $unit = 'absolute'): array
    {
        return ['key' => $key, 'label' => $label, 'source' => 'fixed', 'value' => $value, 'value_unit' => $unit];
    }

    /** @param list<int|float> $values @return list<array{value: int|float, kind: string}> */
    private static function percent(array $values): array
    {
        return array_map(fn (int|float $value): array => ['value' => $value, 'kind' => 'percent'], $values);
    }

    /** @param list<int|float> $values @return list<array{value: int|float, kind: string}> */
    private static function absolute(array $values): array
    {
        return array_map(fn (int|float $value): array => ['value' => $value, 'kind' => 'absolute'], $values);
    }
}
