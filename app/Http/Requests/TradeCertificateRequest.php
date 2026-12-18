<?php

namespace App\Http\Requests;

use App\Models\ExportCertificate;
use App\Models\ImportCertificate;
use App\Services\TradeCertificateData;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;

final class TradeCertificateRequest extends FormRequest
{
    private bool $observationsOnly = false;

    public function kind(): string
    {
        return $this->routeIs('importcertificates.*') ? 'import' : 'export';
    }

    public function authorize(): bool
    {
        return $this->routeIs('importcertificates.*', 'exportcertificates.*')
            && (int) $this->attributes->get('proposal_laboratory_id') > 0
            && $this->user()?->can(($this->isMethod('post') ? 'add_' : 'edit_').$this->kind().'_certificates');
    }

    public function validator(TradeCertificateData $data): Validator
    {
        $kind = $this->kind();
        if (! $this->isMethod('post')) {
            $model = $kind === 'import' ? ImportCertificate::class : ExportCertificate::class;
            $record = $model::query()
                ->where('lab_id', $this->attributes->get('proposal_laboratory_id'))
                ->findOrFail($this->route($kind.'certificate'), ['invoice_id', 'invoiced']);
            $this->observationsOnly = $record->invoice_id !== null || (bool) $record->invoiced;
        }

        return $data->validator($kind, $this->all(), $this->observationsOnly);
    }

    /** @return array<string, mixed> */
    public function validatedFor(string $kind, bool $locked): array
    {
        if ($kind !== $this->kind() || $locked !== $this->observationsOnly) {
            throw ValidationException::withMessages(['obs' => 'O estado do certificado mudou. Actualize o registo antes de continuar.']);
        }

        return $this->validated();
    }
}
