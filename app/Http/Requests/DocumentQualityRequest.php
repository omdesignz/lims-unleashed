<?php

namespace App\Http\Requests;

use App\Services\DocumentQualityLinks;
use App\Services\SampleLaboratoryAccess;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class DocumentQualityRequest extends FormRequest
{
    /** @return array<string,mixed> */
    public static function draftRules(): array
    {
        return [
            'origin' => ['sometimes', 'required', 'array:source_type,source_id,source_revision,due_on,reason'],
            'origin.source_type' => ['required_with:origin', Rule::in(['audit_check', 'non_conformity', 'improvement'])],
            'origin.source_id' => ['required_with:origin', 'integer', 'min:1'],
            'origin.source_revision' => ['required_with:origin', 'string', 'size:64'],
            'origin.reason' => ['required_with:origin', 'string', 'max:2000'],
            'origin.due_on' => ['required_with:origin', 'date_format:Y-m-d', 'after_or_equal:today'],
        ];
    }

    public function authorize(SampleLaboratoryAccess $access): bool
    {
        return ! $this->session()->has('impersonate') && $this->integer('context_lab_id') === $access->activeLabId();
    }

    /** @return array<string,mixed> */
    public function rules(): array
    {
        $base = [
            'context_lab_id' => ['required', 'integer', 'min:1'],
            'source_type' => ['required', Rule::in(array_keys(DocumentQualityLinks::TYPES))],
            'source_id' => ['required', 'integer', 'min:1'],
            'file_id' => ['required', 'uuid'],
        ];
        if ($this->isMethod('get')) {
            return [
                ...$base, 'source_id' => ['required_without:file_id', 'prohibits:file_id', 'nullable', 'integer', 'min:1'],
                'file_id' => ['required_without:source_id', 'nullable', 'uuid'], 'term' => ['nullable', 'string', 'max:150'],
            ];
        }

        return [
            ...$base, 'operation' => ['required', Rule::in(['link', 'respond', 'withdraw'])],
            'reason' => ['required', 'string', 'max:2000'],
            'version_id' => ['required_unless:operation,withdraw', 'nullable', 'uuid'],
            ...($this->input('operation') === 'link' ? [
                'purpose' => ['required', Rule::in(['change', 'reference'])],
                'source_revision' => ['required', 'string', 'size:64'],
                'due_on' => ['required_if:purpose,change', 'prohibited_unless:purpose,change', 'nullable', 'date_format:Y-m-d', 'after_or_equal:today'],
            ] : ['link_id' => ['required', 'integer', 'min:1']]),
        ];
    }
}
