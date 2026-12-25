<?php

namespace App\Http\Requests;

use App\Models\VAPFile;
use App\Services\SampleLaboratoryAccess;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class ControlDocumentRevisionRequest extends FormRequest
{
    public function authorize(SampleLaboratoryAccess $access): bool
    {
        $file = $this->route('file');
        abort_unless($file instanceof VAPFile && $file->lab_id === $access->activeLabId(), 404);

        return ! $this->session()->has('impersonate');
    }

    /** @return array<string,mixed> */
    public function rules(): array
    {
        $file = $this->route('file');
        $member = ['integer', 'min:1', Rule::exists('lab_user', 'user_id')->where('lab_id', $file->lab_id)];
        $note = ['required', 'string', 'max:1000'];
        $op = $this->route()->getName();
        $guarded = $this->has('reviewer_ids') || in_array($op, ['files.opinion', 'files.distribute', 'files.remind', 'files.withdraw'], true)
            || ($file->requires_review && $op !== 'files.acknowledge');
        $presence = $guarded ? 'required' : 'sometimes';

        return [
            'context_lab_id' => [$presence, 'integer', Rule::in([$file->lab_id])],
            'control_revision' => [$presence, 'integer', 'min:0'],
            'version_id' => [$op === 'files.acknowledge' ? 'required' : $presence, 'uuid'],
            'status' => ['prohibited'], 'approved_by' => ['prohibited'], 'approved_at' => ['prohibited'],
            ...match ($op) {
                'files.submit-review' => [
                    'assigned_to' => ['nullable', 'prohibits:reviewer_ids', ...$member],
                    'reviewer_ids' => [$file->requires_review ? 'required' : 'sometimes', 'array', 'list', 'min:1', 'max:10'],
                    'reviewer_ids.*' => ['required', 'distinct', ...$member],
                    'approver_id' => ['required_with:reviewer_ids', 'nullable', ...$member],
                    'due_date' => ['required_with:reviewer_ids', 'nullable', 'date_format:Y-m-d', 'after_or_equal:today'],
                    'change_reason' => $note,
                ],
                'files.opinion' => ['task_id' => ['required', 'uuid'], 'comment' => $note],
                'files.send-back' => ['comment' => $note, 'task_id' => ['nullable', 'uuid']],
                'files.approve' => [
                    'effective_at' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:today'],
                    'review_due_at' => ['nullable', 'date_format:Y-m-d', 'after:today'],
                    'change_reason' => $note,
                ],
                'files.reviewed' => [
                    'review_due_at' => ['required', 'date_format:Y-m-d', 'after:today'],
                    'change_reason' => [$file->requires_review ? 'required' : 'nullable', 'string', 'max:1000'],
                ],
                'files.distribute' => [
                    'recipient_ids' => ['required', 'array', 'list', 'min:1', 'max:250'],
                    'recipient_ids.*' => ['required', 'distinct', ...$member],
                    'due_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
                    'instructions' => ['nullable', 'string', 'max:1000'],
                ],
                'files.remind' => ['distribution_id' => ['nullable', 'integer', 'min:1']],
                'files.withdraw' => ['distribution_id' => ['required', 'integer', 'min:1'], 'change_reason' => $note],
                'files.acknowledge' => [],
            },
        ];
    }

    /** @return array<string,string> */
    public function messages(): array
    {
        return [
            'version_id.required' => 'Volte a abrir a revisão antes de continuar.',
            'control_revision.required' => 'Actualize a ficha do documento antes de continuar.',
            'context_lab_id.in' => 'O laboratório activo mudou. Actualize a página.',
            'reviewer_ids.required' => 'Escolha pelo menos uma pessoa para rever o documento.',
            'approver_id.required_with' => 'Indique quem pode aprovar esta revisão.',
            'due_date.required_with' => 'Indique o prazo para os pareceres.',
            'recipient_ids.required' => 'Seleccione quem deve ler esta revisão.',
        ];
    }
}
