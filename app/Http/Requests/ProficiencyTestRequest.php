<?php

namespace App\Http\Requests;

use App\Imports\ProficiencyTestResultsImport;
use App\Models\ProficiencyTest;
use App\Services\SampleLaboratoryAccess;
use App\Support\ProficiencyScore;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class ProficiencyTestRequest extends FormRequest
{
    public function authorize(): bool
    {
        $test = $this->route('test');
        $labId = app(SampleLaboratoryAccess::class)->activeLabId();
        if ($test instanceof ProficiencyTest && (int) $test->lab_id !== $labId) {
            abort(404);
        }

        $permission = $test ? 'edit_proficiency_tests' : 'add_proficiency_tests';

        return $this->user()->hasRole('admin') || $this->user()->can($permission);
    }

    /** @return array<string, mixed> */
    public function validationData(): array
    {
        if ($this->routeIs('proficiency_tests.results.import')) {
            $data = validator($this->all(), ['file' => ['required', 'file', 'mimes:xlsx,xls,csv,txt', 'max:10240']])->validate();

            return [...$this->only('revision'), ...(new ProficiencyTestResultsImport)->read($this->route('test'), $data['file'])];
        }

        $input = parent::validationData();
        if (is_string($input['results'] ?? null)) {
            $decoded = json_decode($input['results'], true);
            if (is_array($decoded)) {
                $input['results'] = $decoded;
            }
        }
        if (! $this->route('test')) {
            $input['role'] ??= 'participant';
            $input['outcome'] ??= 'pending';
        }

        return $input;
    }

    /** @return array<string, array> */
    public function rules(): array
    {
        $test = $this->route('test');
        $outcomes = ['nullable', 'in:satisfactory,questionable,unsatisfactory,pending'];
        $rules = [
            'lab_id' => ['prohibited'],
            'revision' => [Rule::requiredIf($test && $this->hasHeader('X-Inertia')), 'nullable', 'string', 'size:64'],
            'participants' => ['array', 'list'],
            'participants.*' => ['array:code,name,contact,status,own'],
            'participants.*.own' => ['nullable', 'boolean'],
            'participants.*.code' => ['nullable', 'string', 'max:100'],
            'participants.*.name' => ['nullable', 'string', 'max:255'],
            'participants.*.contact' => ['nullable', 'string', 'max:255'],
            'participants.*.status' => ['nullable', 'in:pending,enrolled,submitted,reviewed,requires_action'],
            'parameters' => ['array', 'list'],
            'parameters.*' => ['array:code,name,unit,assigned_value,assigned_uncertainty,standard_deviation,plan_id'],
            'parameters.*.plan_id' => ['nullable', 'integer', Rule::exists('proficiency_plans', 'id')->where('lab_id', app(SampleLaboratoryAccess::class)->activeLabId())],
            'parameters.*.assigned_uncertainty' => ['nullable', 'numeric', 'gte:0'],
            'parameters.*.code' => ['nullable', 'string', 'max:100'],
            'parameters.*.name' => ['nullable', 'string', 'max:255'],
            'parameters.*.unit' => ['nullable', 'string', 'max:100'],
            'parameters.*.assigned_value' => ['nullable', 'numeric'],
            'parameters.*.standard_deviation' => ['nullable', 'numeric'],
            'participant_results' => ['array', 'list'],
            'participant_results.*' => ['array:code,name,results'],
            'participant_results.*.code' => ['nullable', 'string', 'max:100'],
            'participant_results.*.name' => ['nullable', 'string', 'max:255'],
            'participant_results.*.results' => ['present', 'array', 'list'],
            'participant_results.*.results.*' => ['array:parameter_code,parameter,unit,assigned_value,value,uncertainty,z_score,outcome,notes'],
            'participant_results.*.results.*.uncertainty' => ['nullable', 'numeric', 'gte:0'],
            'participant_results.*.results.*.parameter_code' => ['nullable', 'string', 'max:100'],
            'participant_results.*.results.*.parameter' => ['nullable', 'string', 'max:255'],
            'participant_results.*.results.*.unit' => ['nullable', 'string', 'max:100'],
            'participant_results.*.results.*.assigned_value' => ['nullable', 'numeric'],
            'participant_results.*.results.*.value' => ['nullable', function (string $field, mixed $value, \Closure $fail): void {
                if (! is_numeric($value) && ! is_string($value)) {
                    $fail('Indique um valor ou texto para o resultado.');
                }
            }],
            'participant_results.*.results.*.z_score' => ['nullable', 'numeric'],
            'participant_results.*.results.*.outcome' => $outcomes,
            'participant_results.*.results.*.notes' => ['nullable', 'string', 'max:2000'],
            'results' => ['nullable', 'array'],
            'outcome' => $outcomes,
            'z_score' => ['nullable', 'numeric', 'between:-10,10'],
            'corrective_actions' => ['nullable', 'string', 'max:2000'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
        if ($this->routeIs('proficiency_tests.results.*')) {
            return $rules;
        }

        $labId = app(SampleLaboratoryAccess::class)->activeLabId();

        return $rules + [
            'owner_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'name' => ['required', 'string', 'max:255', Rule::unique('proficiency_tests', 'name')->where('lab_id', $labId)->ignore($test?->id)],
            'scheme_type' => ['required', Rule::in(['proficiency', 'interlaboratory'])],
            'role' => [$test ? 'sometimes' : 'required', Rule::in(['participant', 'organizer'])],
            'scoring_method' => ['sometimes', Rule::in(ProficiencyScore::METHODS)],
            'provider_name' => ['required', 'string', 'max:255'],
            'organizer_name' => ['nullable', 'string', 'max:255'],
            'round_reference' => ['required', 'string', 'max:255'],
            'status' => ['required', Rule::in(array_keys(ProficiencyTest::STAGES))],
            'date' => ['required', 'date'],
            'scheduled_at' => ['nullable', 'date'],
            'enrollment_deadline_at' => ['nullable', 'date'],
            'submission_deadline_at' => ['nullable', 'date'],
            'closed_at' => ['nullable', 'date', 'after_or_equal:date'],
            'scope' => ['nullable', 'string', 'max:500'],
            'assigned_values' => ['nullable', 'array'],
        ];
    }

    /** @return list<\Closure> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            $data = $validator->getData();
            $test = $this->route('test');
            // An old round can be recorded already closed; one being followed closes through its stages.
            if (! $test && ($data['status'] ?? null) === 'closed' && in_array($data['outcome'] ?? null, ['questionable', 'unsatisfactory'], true)
                && blank($data['corrective_actions'] ?? null)) {
                $validator->errors()->add('corrective_actions', ProficiencyTest::ACTION_NEEDED);
            }
            if (collect($data['participants'] ?? [])->where('own', true)->count() > 1) {
                $validator->errors()->add('participants', 'Só um participante pode ser este laboratório.');
            }
            $roster = [];
            foreach (['participants', 'parameters'] as $type) {
                foreach ($data[$type] ?? $test?->{$type} ?? [] as $position => $row) {
                    $key = ProficiencyTest::rowKey($row['code'] ?? null, $row['name'] ?? null);
                    if ($key === '' || isset($roster[$type][$key])) {
                        $validator->errors()->add("{$type}.{$position}.code", 'Utilize um código ou nome único em cada linha.');
                    }
                    $roster[$type][$key] = true;
                }
            }
            $seen = [];
            foreach ($data['participant_results'] ?? $test?->participant_results ?? [] as $index => $group) {
                $person = ProficiencyTest::rowKey($group['code'] ?? null, $group['name'] ?? null);
                if (! isset($roster['participants'][$person]) || isset($seen[$person])) {
                    $validator->errors()->add("participant_results.{$index}", 'O participante está repetido ou não consta da ronda.');
                }
                $seen[$person] = [];
                foreach ($group['results'] as $position => $result) {
                    $key = ProficiencyTest::rowKey($result['parameter_code'] ?? null, $result['parameter'] ?? null);
                    if (! isset($roster['parameters'][$key]) || isset($seen[$person][$key])) {
                        $validator->errors()->add("participant_results.{$index}.results.{$position}", 'O parâmetro está repetido ou não consta da ronda.');
                    }
                    $seen[$person][$key] = true;
                }
            }
        }];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'name' => 'nome', 'date' => 'data', 'results' => 'resultados', 'scheme_type' => 'tipo de ensaio',
            'role' => 'papel do laboratório', 'provider_name' => 'provedor', 'organizer_name' => 'organizador',
            'owner_id' => 'responsável', 'parameters.*.plan_id' => 'linha do plano',
            'round_reference' => 'referência da ronda', 'status' => 'estado', 'outcome' => 'resultado',
            'participants.*.status' => 'estado do participante', 'participant_results.*.results.*.outcome' => 'classificação',
            'participant_results.*.results.*.z_score' => 'z-score', 'participant_results.*.results.*.uncertainty' => 'incerteza do resultado',
            'parameters.*.assigned_value' => 'valor atribuído', 'parameters.*.assigned_uncertainty' => 'incerteza do valor atribuído',
            'parameters.*.standard_deviation' => 'desvio-padrão do ensaio', 'scoring_method' => 'forma de pontuar', 'revision' => 'versão da ronda',
        ];
    }
}
