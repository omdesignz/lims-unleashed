<?php

namespace App\Http\Requests;

use App\Support\ProposalAuthoringPayload;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class ProposalAuthoringRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can($this->routeIs('vap-proposals.store') ? 'add_proposals' : 'edit_proposals');
    }

    public function validator(): Validator
    {
        return ProposalAuthoringPayload::validator($this->all(), $this->routeIs('vap-proposals.store'), $this->hasHeader('X-Inertia'));
    }
}
