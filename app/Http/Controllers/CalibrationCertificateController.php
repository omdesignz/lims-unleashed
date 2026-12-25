<?php

namespace App\Http\Controllers;

use App\Models\CalibrationCertificate;
use App\Models\CalibrationJob;
use App\Services\CalibrationTraceability;
use App\Services\SampleLaboratoryAccess;
use App\Support\CalibrationCertificateDocument;
use App\Support\CalibrationLabels;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

class CalibrationCertificateController extends Controller
{
    public function __construct(private readonly SampleLaboratoryAccess $laboratoryAccess) {}

    public function exportPdf(Request $request, CalibrationCertificate $certificate): Response
    {
        abort_unless($request->user()->can('view_calibrations'), 403);
        abort_unless((int) $certificate->lab_id === $this->laboratoryAccess->activeLabId(), 404);

        abort_if($certificate->status === 'issued' && in_array($certificate->id, CalibrationTraceability::heldCertificates($certificate->lab_id), true),
            409, 'Em análise de rastreabilidade. A emissão de cópias está suspensa.');

        return (new CalibrationCertificateDocument($certificate))->download();
    }

    /** Calibration labels of one or more issued jobs. */
    public function labels(Request $request, CalibrationLabels $labels): Response
    {
        abort_unless($request->user()->can('view_calibrations'), 403);
        $data = $request->validate([
            'jobs' => ['required', 'array', 'min:1', 'max:200'],
            'jobs.*' => ['integer', 'distinct'],
            'size' => ['nullable', Rule::in(array_keys(CalibrationLabels::SIZES))],
            'paper' => ['nullable', Rule::in(['label', 'a4'])],
        ]);
        $certificates = CalibrationCertificate::query()->where('lab_id', $this->laboratoryAccess->activeLabId())->where('status', 'issued')
            ->whereIn('calibration_job_id', $data['jobs'])->orderBy('number')->get();
        abort_if($certificates->isEmpty(), 404, 'Nenhuma destas ordens tem um certificado válido.');
        abort_if($certificates->pluck('id')->intersect(CalibrationTraceability::heldCertificates($this->laboratoryAccess->activeLabId()))->isNotEmpty(),
            409, 'Há certificados sob análise de rastreabilidade. Retire-os da selecção.');
        CalibrationJob::query()->whereKey($certificates->pluck('calibration_job_id'))->get()
            ->each(fn (CalibrationJob $job) => activity(CalibrationJob::LOG)->causedBy($request->user())->performedOn($job)->event('label')->log('Imprimiu a etiqueta'));

        return $labels->download($certificates, $data['size'] ?? 'medium', $data['paper'] ?? 'label');
    }

    /** Anyone holding a certificate or a label can check that it is genuine and still stands. */
    public function verify(string $code): InertiaResponse
    {
        $certificate = CalibrationCertificate::query()->where('verification_code', $code)->first();
        $latest = $certificate?->status === 'replaced'
            ? CalibrationCertificate::query()->where('calibration_job_id', $certificate->calibration_job_id)->where('status', 'issued')->value('number')
            : null;

        return Inertia::render('Public/CalibrationCertificate', [
            // Only what is already printed on the label: never results, prices or contacts.
            'certificate' => $certificate === null ? null : [
                'number' => $certificate->number, 'status' => $certificate->status === 'issued' && in_array($certificate->id, CalibrationTraceability::heldCertificates($certificate->lab_id), true)
                    ? 'review' : $certificate->status, 'laboratory' => $certificate->payload['laboratory']['name'],
                'instrument' => $certificate->payload['instrument']['name'], 'serial_number' => $certificate->payload['instrument']['serial_number'],
                'calibrated_at' => $certificate->payload['job']['calibrated_at'], 'issued_at' => $certificate->issued_at->toDateString(),
                'next_calibration_at' => $certificate->payload['next_calibration_at'], 'intact' => $certificate->isIntact(), 'replaced_by' => $latest,
            ],
        ]);
    }
}
