<?php

namespace App\Http\Requests;

use App\Services\RatingLaboratoryAccess;
use App\Services\SampleLaboratoryAccess;
use Illuminate\Foundation\Http\FormRequest;

class SubmitRatingRequest extends FormRequest
{
    public function authorize(RatingLaboratoryAccess $access, SampleLaboratoryAccess $laboratory): bool
    {
        if ($this->session()->has('impersonate')) {
            return false;
        }
        if ($this->routeIs('portal.rating.store')) {
            if (! $this->user('portal')) {
                return false;
            }
            $access->invitation((string) $this->route('invitation'), (int) $this->user('portal')->id);

            return true;
        }
        if (! $this->user()) {
            return false;
        }
        $labId = $laboratory->activeLabId();
        $access->member($labId, (int) $this->user()->id);
        $id = filter_var($this->route('rateableId', '0'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        abort_if($id === false, 404);
        $access->subject($labId, (string) $this->route('rateableType'), $id);

        return true;
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'criteria.*.required' => 'Escolha uma pontuação para este critério.',
            'criteria.*.integer' => 'A pontuação deve ser um número inteiro de 1 a 5.',
            'criteria.*.between' => 'Escolha uma pontuação de 1 a 5.',
        ];
    }

    /** @return array<string, array<int, string>> */
    public function rules(): array
    {
        return [
            'criteria' => ['required', 'array', 'min:1', 'max:100'],
            'criteria.*' => ['required', 'integer:strict', 'between:1,5'],
            'review' => ['nullable', 'string', 'max:1000'],
            'reply_requested' => ['sometimes', 'boolean'],
            'follow_up_status' => ['prohibited'], 'complaint_id' => ['prohibited'], 'owner_id' => ['prohibited'],
            'lab_id' => ['prohibited'],
            'rater_id' => ['prohibited'],
            'rater_type' => ['prohibited'],
            'rating_request_id' => ['prohibited'],
            'rateable_type' => ['prohibited'],
            'rateable_id' => ['prohibited'],
            'channel' => ['prohibited'],
        ];
    }
}
