<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class RatingFollowUpRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ! $this->session()->has('impersonate') && $this->user()?->can('view_ratings') && $this->user()->can('edit_ratings');
    }

    /** @return array<string,list<mixed>> */
    public function rules(): array
    {
        return [
            'operation' => ['required', Rule::in(['assign', 'note', 'reply', 'link', 'close', 'reopen'])],
            'revision' => ['required', 'string', 'size:64'],
            'owner_id' => ['nullable', 'required_if:operation,assign', 'integer', 'min:1'],
            'due_on' => ['nullable', 'required_if:operation,assign,reply,reopen', 'date_format:Y-m-d', 'after_or_equal:today'],
            'note' => ['nullable', 'required_if:operation,note,reply,close,reopen,link', 'string', 'max:3000'],
            'message' => ['nullable', 'required_if:operation,reply', 'string', 'max:3000'],
            'contact_attempt' => ['nullable', 'string', 'max:1500'],
            'complaint_id' => ['nullable', 'required_if:operation,link', 'integer', 'min:1'],
            'complaint_revision' => ['nullable', 'string', 'size:64'],
            'lab_id' => ['prohibited'], 'status' => ['prohibited'], 'follow_up_status' => ['prohibited'],
        ];
    }

    /** @return array<string,string> */
    public function messages(): array
    {
        return [
            'note.required_if' => 'Documente a análise ou a justificação desta decisão.',
            'message.required_if' => 'Escreva a resposta que o cliente receberá.',
            'due_on.required_if' => 'Indique a data prevista para o seguimento.',
            'owner_id.required_if' => 'Escolha o responsável pelo seguimento.',
            'complaint_id.required_if' => 'Escolha a reclamação a associar.',
        ];
    }
}
