<?php

namespace App\Http\Requests;

use App\Models\Complaint;
use App\Services\SampleLaboratoryAccess;
use App\Support\ComplaintQuery;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateComplaintRequest extends FormRequest
{
    public function authorize(): bool
    {
        $complaint = $this->route('complaint');
        abort_unless($complaint instanceof Complaint && (int) $complaint->lab_id === app(SampleLaboratoryAccess::class)->activeLabId(), 404);

        return ! $this->session()->has('impersonate') && $this->user()?->can('edit_occurrences');
    }

    /**
     * A complaint is only answered once its cause and what was done about it are on record.
     *
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'status' => ['required', Rule::in(ComplaintQuery::STATUSES)],
            'assigned_to_id' => ['nullable', 'integer', Rule::exists('lab_user', 'user_id')->where('lab_id', app(SampleLaboratoryAccess::class)->activeLabId())],
            'root_cause' => ['nullable', 'required_if:status,resolved,closed', 'string', 'max:10000'],
            'corrective_action' => ['nullable', 'required_if:status,resolved,closed', 'string', 'max:10000'],
            'follow_up_notes' => ['nullable', 'string', 'max:10000'],
            'revision' => ['nullable', 'string', 'max:64'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'root_cause.required_if' => 'Indique a causa antes de dar a reclamação por resolvida.',
            'corrective_action.required_if' => 'Indique o que foi feito antes de dar a reclamação por resolvida.',
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return ['root_cause' => 'causa', 'corrective_action' => 'o que foi feito', 'follow_up_notes' => 'notas', 'assigned_to_id' => 'responsável'];
    }
}
