<?php

namespace App\Support;

use App\Actions\ValidateQualityCertificate;
use App\Models\DocumentDelivery;
use App\Models\QualityCertificate;

/** Everything a person, or the agent working for them, looks at before and after a certificate is signed. */
final class CertificateReview
{
    public const DELIVERED_AS = 'quality_certificate';

    public function __construct(
        private readonly ValidateQualityCertificate $validation,
        private readonly TestReportContent $content,
        private readonly ReportCompleteness $completeness,
        private readonly ResultHistory $history,
    ) {}

    /**
     * The results behind the certificate with their limits, how they compare and what came before.
     *
     * @return list<array<string, mixed>>
     */
    public function results(int $labId, QualityCertificate $certificate): array
    {
        $report = $this->content->report($certificate);
        $rule = ReportDecisionRule::resolve($report['decision_rule']);
        $printed = collect($report['results'])->keyBy('id');
        $history = $this->history->of($certificate, $certificate->results);

        return array_map(function (array $result) use ($printed, $rule, $history): array {
            $line = $printed[$result['id']] ?? null;

            return [...$result,
                'method' => $line['method'] ?? null, 'minimum' => $line['minimum'] ?? null, 'maximum' => $line['maximum'] ?? null,
                'conforms' => $line ? ReportDecisionRule::assess([...$line, 'value' => $result['value']], $rule) : null,
                'history' => $history[$result['id']] ?? null,
            ];
        }, $this->validation->resultsForRelease($labId, $certificate));
    }

    /** @return list<array{clause: string, label: string, state: string, detail: ?string, place: ?string}> */
    public function completeness(QualityCertificate $certificate): array
    {
        return $this->completeness->check($certificate);
    }

    /**
     * Who was sent the certificate by e-mail, the latest first. A delivery from before the
     * revision in force carried a version that no longer counts.
     *
     * @return list<array<string, mixed>>
     */
    public function deliveries(int $labId, QualityCertificate $certificate): array
    {
        $inForceSince = $certificate->currentRevision?->effective_date;

        return DocumentDelivery::query()->with('sender:id,name')->where('lab_id', $labId)
            ->where('document_type', self::DELIVERED_AS)->where('document_id', $certificate->id)
            ->latest('id')->limit(20)->get()
            ->map(fn (DocumentDelivery $delivery): array => [
                'id' => $delivery->id, 'status' => $delivery->status, 'recipients' => [...$delivery->recipients, ...($delivery->cc ?? [])],
                'sender' => $delivery->sender?->name, 'at' => ($delivery->sent_at ?? $delivery->created_at)->toIso8601String(),
                'outdated' => $delivery->sent_at !== null && $inForceSince !== null && $delivery->sent_at->lt($inForceSince),
            ])->all();
    }
}
