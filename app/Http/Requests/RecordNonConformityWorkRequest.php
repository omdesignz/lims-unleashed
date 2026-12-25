<?php

namespace App\Http\Requests;

use App\Models\User;
use App\Services\SampleLaboratoryAccess;
use Illuminate\Foundation\Http\FormRequest;

class RecordNonConformityWorkRequest extends FormRequest
{
    public function authorize(): bool
    {
        abort_unless((int) $this->route('nonConformity')->lab_id === app(SampleLaboratoryAccess::class)->activeLabId(), 404);

        return ! $this->session()->has('impersonate') && $this->user()->can('view_occurrences')
            && $this->user()->can(self::permission($this->user(), $this->route('operation')));
    }

    public static function permission(User $user, string $operation): string
    {
        return $operation === 'implement' && ! $user->can('edit_occurrences') ? 'resolve_non_conformities' : 'edit_occurrences';
    }

    /** @return array<string,array<int,mixed>> */
    public function rules(): array
    {
        return self::workRules($this->route('operation'));
    }

    /** @return array<string,array<int,mixed>> */
    public static function workRules(string $operation): array
    {
        $text = ['required', 'string', 'regex:/\S/u', 'max:10000'];
        $optional = ['nullable', 'string', 'max:10000'];

        return [
            'request_id' => ['required', 'uuid'],
            'workflow_revision' => ['required', 'integer', 'min:0'],
            ...match ($operation) {
                'link' => [...SaveNonConformityRequest::sourceRules(true), 'evidence' => $text],
                'investigate' => [
                    'containment' => $text,
                    'impact_assessment' => $optional,
                    'root_cause' => $optional,
                    'preventive_actions' => $optional,
                ],
                'plan' => [
                    'action_id' => ['nullable', 'integer', 'min:1'],
                    'assigned_to_id' => ['required', 'integer', 'min:1'],
                    'correction' => $optional, 'corrective_action' => $text,
                    'due_at' => ['required', 'date'],
                    'effectiveness_criterion' => $text,
                    'verification_due_on' => ['required', 'date_format:Y-m-d'],
                    'reason' => $optional,
                ],
                'implement', 'withdraw' => [
                    'action_id' => ['required', 'integer', 'min:1'],
                    'evidence' => $text,
                ],
                default => abort(404),
            },
            'attachment_files' => ['nullable', 'array', 'max:10'],
            'attachment_files.*' => ['file', 'mimes:pdf,jpg,jpeg,png,webp,doc,docx,xls,xlsx,csv,txt', 'max:10240'],
        ];
    }

    /** @return array<string,string> */
    public function attributes(): array
    {
        return [
            'containment' => 'contenção', 'impact_assessment' => 'avaliação do impacto',
            'root_cause' => 'causa raiz', 'assigned_to_id' => 'responsável', 'corrective_action' => 'acção correctiva',
            'due_at' => 'prazo', 'verification_due_on' => 'data de verificação', 'effectiveness_criterion' => 'critério de eficácia',
            'evidence' => 'evidência', 'attachment_files.*' => 'ficheiro',
        ];
    }
}
