<?php

namespace App\Http\Controllers;

use App\Models\QualityCertificate;
use App\Settings\GeneralSettings;
use App\Support\ControlledDocument;
use Inertia\Inertia;
use Inertia\Response;

/** What anyone holding a test report sees after scanning its code: whether it is genuine and which revision is in force. */
class CertificateVerificationController extends Controller
{
    public function __invoke(string $code, GeneralSettings $settings): Response
    {
        // Whoever scans it belongs to no laboratory: the code, which cannot be guessed, is what finds the report.
        $certificate = QualityCertificate::query()->withoutGlobalScope('sample_laboratory')->with('currentRevision')->whereNotNull('validated_at')->where('verification_code', $code)->first();
        $revision = $certificate?->currentRevision;

        return Inertia::render('Public/QualityCertificate', [
            // Never the customer, the item or the results: those belong to whoever ordered the tests.
            'certificate' => $certificate === null ? null : [
                'number' => $certificate->code,
                'laboratory' => ControlledDocument::laboratoryName($settings),
                'authorised_at' => $certificate->validated_at->toDateString(),
                'revision' => (int) ($revision?->revision_number ?? 0),
                'revised_at' => $revision?->effective_date?->toDateString(),
                'withdrawn' => $revision?->change_type === 'WITHDRAWN',
            ],
        ]);
    }
}
