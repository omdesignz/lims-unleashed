<?php

namespace App\Support;

use App\Models\VAPSampleEntry;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SampleDecisionRuleAgreement
{
    public const INPUT_FIELDS = ['decision_rule_reference', 'decision_rule_agreed_with', 'decision_rule_agreed_on', 'decision_rule_confirmed'];

    /** @return array<string, array<mixed>> */
    public static function rules(array $input, ?VAPSampleEntry $entry = null): array
    {
        $issued = (bool) $entry?->collection_product_id;
        $rule = data_get($input, 'client_submitted_info.decision_rule', data_get($entry?->client_submitted_info, 'decision_rule'));
        $needsAgreement = ! $issued && filled($rule) && $rule !== ReportDecisionRule::RESULTS_ONLY && ! self::canRetain($input, $entry);

        return [
            'client_submitted_info.decision_rule' => ['nullable', 'string', 'max:2000', function (string $attribute, mixed $value, \Closure $fail) use ($issued, $entry): void {
                if ($issued && $value === data_get($entry->client_submitted_info, 'decision_rule')) {
                    return;
                }
                if (! in_array($value, [ReportDecisionRule::RESULTS_ONLY, ReportDecisionRule::SIMPLE, ReportDecisionRule::GUARD_BAND], true)) {
                    $fail('Seleccione uma regra de decisão suportada.');
                }
            }],
            'client_submitted_info.decision_rule_reference' => [Rule::requiredIf($needsAgreement), 'nullable', 'string', 'max:500'],
            'client_submitted_info.decision_rule_agreed_with' => [Rule::requiredIf($needsAgreement), 'nullable', 'string', 'max:255'],
            'client_submitted_info.decision_rule_agreed_on' => [Rule::requiredIf($needsAgreement), 'nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'client_submitted_info.decision_rule_confirmed' => $needsAgreement ? ['required', 'accepted'] : ['nullable', 'boolean'],
            'client_submitted_info.report_due_on' => ['nullable', 'date_format:Y-m-d'],
        ];
    }

    /** @return array<string, mixed> */
    public function prepare(array $info, array $identity, ?VAPSampleEntry $entry = null): array
    {
        if ($entry?->collection_product_id) {
            return Arr::except($info, self::INPUT_FIELDS);
        }
        $input = array_replace($identity, ['client_submitted_info' => $info]);
        Validator::make($input, self::rules($input, $entry))->validate();
        if (self::canRetain($input, $entry)) {
            return array_replace(Arr::except($info, self::INPUT_FIELDS), [
                'decision_rule_agreement' => $entry->client_submitted_info['decision_rule_agreement'],
            ]);
        }
        $rule = filled($info['decision_rule'] ?? null) ? $info['decision_rule'] : ReportDecisionRule::RESULTS_ONLY;
        $info = Arr::except($info, ['decision_rule_agreement']);
        if (in_array($rule, [ReportDecisionRule::SIMPLE, ReportDecisionRule::GUARD_BAND], true)) {
            if (! auth()->id()) {
                throw ValidationException::withMessages(['client_submitted_info.decision_rule_confirmed' => 'O registo do acordo exige um operador autenticado.']);
            }
            $info['decision_rule_agreement'] = [
                'rule' => $rule, 'reference' => trim($info['decision_rule_reference']),
                'agreed_with' => trim($info['decision_rule_agreed_with']), 'agreed_on' => $info['decision_rule_agreed_on'],
                'recorded_by_id' => auth()->id(), 'recorded_at' => now()->toIso8601String(),
                'source' => 'staff_recorded',
                ...Arr::only($identity, ['lab_id', 'customer_id', 'warehouse_id', 'proposal_id', 'customer_request_id']),
            ];
        }

        return array_replace(Arr::except($info, self::INPUT_FIELDS), ['decision_rule' => $rule]);
    }

    private static function canRetain(array $input, ?VAPSampleEntry $entry): bool
    {
        $agreement = data_get($entry?->client_submitted_info, 'decision_rule_agreement');
        $rule = data_get($input, 'client_submitted_info.decision_rule', data_get($entry?->client_submitted_info, 'decision_rule'));
        if (! is_array($agreement) || ($agreement['source'] ?? null) !== 'staff_recorded'
            || ! in_array($rule, [ReportDecisionRule::SIMPLE, ReportDecisionRule::GUARD_BAND], true)
            || ($agreement['rule'] ?? null) !== $rule || blank($agreement['reference'] ?? null)
            || blank($agreement['agreed_with'] ?? null) || blank($agreement['agreed_on'] ?? null)
            || empty($agreement['recorded_by_id']) || blank($agreement['recorded_at'] ?? null)) {
            return false;
        }
        foreach (['lab_id', 'customer_id', 'warehouse_id', 'proposal_id', 'customer_request_id'] as $field) {
            $identity = array_key_exists($field, $input) ? $input[$field] : $entry->{$field};
            if ((string) ($agreement[$field] ?? null) !== (string) $identity) {
                return false;
            }
        }
        foreach (['decision_rule_reference' => 'reference', 'decision_rule_agreed_with' => 'agreed_with', 'decision_rule_agreed_on' => 'agreed_on'] as $field => $recorded) {
            $submitted = data_get($input, 'client_submitted_info.'.$field);
            if (filled($submitted) && $submitted !== $agreement[$recorded]) {
                return false;
            }
        }

        return true;
    }
}
