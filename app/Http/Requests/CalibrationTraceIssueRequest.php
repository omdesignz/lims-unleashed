<?php

namespace App\Http\Requests;

use Illuminate\Validation\Rule;

class CalibrationTraceIssueRequest extends QualityRecordRequest
{
    protected function permission(): string
    {
        return in_array($this->input('operation'), ['verify', 'return'], true) ? 'approve_calibrations' : 'manage_calibration_resources';
    }

    public function authorize(): bool
    {
        return ! $this->session()->has('impersonate') && $this->user()->can('view_calibrations')
            && ($this->user()->can($this->permission()) || ($this->routeIs('*.alert') && $this->user()->can('approve_calibrations')));
    }

    /** @return array<string,mixed> */
    protected function fields(): array
    {
        $reason = ['required', 'string', 'min:5', 'max:3000'];
        $follow = [
            'owner_id' => ['required', ...$this->member()],
            'due_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
        ];
        if ($this->routeIs('*.alert')) {
            return [...$follow, 'reason' => $reason];
        }

        return [
            'operation' => ['required', Rule::in(['assign', 'assess', 'verify', 'return', 'link'])],
            ...match ($this->input('operation')) {
                'assign' => [...$follow, 'reason' => $reason],
                'link' => ['non_conformity_id' => ['required', 'integer'], 'case_revision' => ['required', 'integer'], 'reason' => $reason],
                'assess' => ['assessment' => $reason, 'disposition' => ['required', Rule::in(['reinstate', 'withdraw'])]],
                'return', 'verify' => ['verification' => $reason],
                default => [],
            },
        ];
    }
}
