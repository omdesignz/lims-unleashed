<?php

namespace App\Http\Requests;

use App\Models\NotificationPreference;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateNotificationPreferencesRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'preferences' => ['required', 'array', 'max:'.count(NotificationPreference::CATEGORIES)],
            'preferences.*.category' => ['required', 'distinct', Rule::in(array_keys(NotificationPreference::CATEGORIES))],
            'preferences.*.database_enabled' => ['required', 'boolean'],
            'preferences.*.broadcast_enabled' => ['required', 'boolean'],
            'preferences.*.mail_enabled' => ['required', 'boolean'],
            'preferences.*.quiet_hours_start' => ['nullable', 'required_with:preferences.*.quiet_hours_end', 'date_format:H:i'],
            'preferences.*.quiet_hours_end' => ['nullable', 'required_with:preferences.*.quiet_hours_start', 'date_format:H:i'],
            'preferences.*.timezone' => ['required', 'timezone:all'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'preferences.*.quiet_hours_start.required_with' => 'Indique o início do período de silêncio.',
            'preferences.*.quiet_hours_end.required_with' => 'Indique o fim do período de silêncio.',
            'preferences.*.quiet_hours_start.date_format' => 'Use o formato de 24 horas (hh:mm).',
            'preferences.*.quiet_hours_end.date_format' => 'Use o formato de 24 horas (hh:mm).',
        ];
    }
}
