<?php

namespace App\Support\Reports;

use App\Models\DocumentDelivery;
use App\Models\QualityCertificate;
use App\Models\QualityCertificateRevision;
use App\Models\Result;
use App\Models\User;
use App\Services\LaboratoryWorkflowOwnership;
use App\Support\CertificateReview;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

final class CertificatesReport extends LaboratoryReport
{
    private const CHANGES = ['UPDATED' => 'Actualização', 'CORRECTED' => 'Correcção', 'REISSUED' => 'Reemissão', 'WITHDRAWN' => 'Retirada'];

    public function __construct(private readonly LaboratoryWorkflowOwnership $ownership) {}

    public function key(): string
    {
        return 'certificates';
    }

    public function title(): string
    {
        return 'Boletins emitidos';
    }

    public function question(): string
    {
        return 'Que boletins saíram, quais foram corrigidos e quais não chegaram ao cliente.';
    }

    public function group(): string
    {
        return 'Laboratório';
    }

    public function allows(User $reader): bool
    {
        return $reader->can('view_quality_certificates');
    }

    public function write(ReportSheet $sheet, ReportScope $scope): void
    {
        $period = $scope->period;
        $issued = $this->certificates($scope->labId)->whereBetween('validated_at', $period->moments())
            ->with(['customer:id,name', 'product:id,name', 'currentRevision:id,quality_certificate_id,version,change_type'])
            ->select(['id', 'code', 'customer_id', 'product_id', 'cl_id', 'validated_at', 'validated_by'])
            ->selectSub(Result::query()->withoutGlobalScopes()->selectRaw('max(approved_date)')->whereColumn('code_id', 'quality_certificates.cl_id')->whereNull('deleted_at'), 'last_approval')
            ->selectSub(DocumentDelivery::query()->selectRaw('max(sent_at)')->where('lab_id', $scope->labId)->where('document_type', CertificateReview::DELIVERED_AS)->whereColumn('document_id', 'quality_certificates.id'), 'last_sent_at')
            ->latest('validated_at')->latest('id')->get();
        $changes = $this->changes($scope)->with('qualityCertificate:id,code')->latest('effective_date')->latest('id')->get();
        $before = $scope->before();
        $then = $this->certificates($scope->labId)->whereBetween('validated_at', $before->period->moments())->count();
        $thenChanged = $this->changes($before)->count();
        $corrected = $changes->whereIn('change_type', ['UPDATED', 'CORRECTED', 'REISSUED'])->count();
        $withdrawn = $changes->where('change_type', 'WITHDRAWN')->count();
        $unsent = $issued->filter(fn (QualityCertificate $one): bool => $one->last_sent_at === null && $one->currentRevision?->change_type !== 'WITHDRAWN')->count();

        $sheet->figure('Boletins emitidos', $issued->count(), 'count', $then, 'more');
        $sheet->figure('Corrigidos ou reemitidos', $corrected, 'count', null, 'less');
        $sheet->figure('Retirados', $withdrawn, 'count', null, 'less', '', $withdrawn > 0);
        $sheet->figure('Alterados por cada 100', $this->share($changes->count(), $issued->count()), 'decimal', $this->share($thenChanged, $then), 'less');
        $sheet->figure('Da aprovação à assinatura', $this->median($issued->filter(fn (QualityCertificate $one): bool => $one->last_approval !== null && $one->validated_at->gte($one->last_approval))
            ->map(fn (QualityCertificate $one): float => CarbonImmutable::parse($one->last_approval)->diffInHours($one->validated_at) / 24)), 'days', null, 'less', 'Mediana');
        $sheet->figure('Por enviar', $unsent, 'count', null, 'less', 'Sem envio por e-mail registado', $unsent > 0);

        if ($unsent > 0) {
            $sheet->finding($this->counted($unsent, 'boletim assinado não foi enviado', 'boletins assinados não foram enviados').' por e-mail ao cliente.');
        }
        $reason = $changes->whereNotNull('change_reason')->countBy(fn (QualityCertificateRevision $one): string => mb_strtolower(trim($one->change_reason)))->sortDesc();
        if ($reason->isNotEmpty() && $reason->first() >= 2) {
            $sheet->finding("O mesmo motivo levou a {$reason->first()} alterações: {$reason->keys()->first()}.");
        }

        $sheet->chart('Boletins emitidos', 'column', array_values($period->steps()), [['name' => 'Boletins', 'data' => $this->perStep($period, $issued, 'validated_at')]]);
        $sheet->table('Alterações no período', ['code' => ['Boletim'], 'type' => ['Tipo'], 'reason' => ['Motivo'], 'at' => ['Em vigor desde', 'date']], $changes->map(fn (QualityCertificateRevision $one): array => [
            'code' => $one->qualityCertificate?->code, 'type' => self::CHANGES[$one->change_type] ?? $one->change_type, 'reason' => $one->change_reason, 'at' => $one->effective_date,
            'url' => route('qualitycertificates.show', $one->quality_certificate_id),
        ]));
        $sheet->table('Registo de boletins', ['code' => ['Boletim'], 'customer' => ['Cliente'], 'product' => ['Produto'], 'at' => ['Validado em', 'date'], 'by' => ['Validado por'], 'revision' => ['Revisão'], 'sent' => ['Enviado em', 'date']], $issued->map(fn (QualityCertificate $one): array => [
            'code' => $one->code, 'customer' => $one->customer?->name, 'product' => $one->product?->name, 'at' => $one->validated_at, 'by' => $one->validated_by,
            'revision' => $one->currentRevision?->change_type === 'WITHDRAWN' ? 'Retirado' : $one->currentRevision?->version, 'sent' => $one->last_sent_at, 'url' => route('qualitycertificates.show', $one->id),
        ]));
    }

    /** @return Builder<QualityCertificate> */
    private function certificates(int $labId): Builder
    {
        return QualityCertificate::query()->whereIn('collection_id', $this->ownership->collectionProductsForLaboratory($labId, true)->withTrashed()->select('collection_product.id'));
    }

    /** @return Builder<QualityCertificateRevision> */
    private function changes(ReportScope $scope): Builder
    {
        return QualityCertificateRevision::query()->whereIn('quality_certificate_id', $this->certificates($scope->labId)->withTrashed()->select('quality_certificates.id'))
            ->whereIn('change_type', array_keys(self::CHANGES))->whereBetween('effective_date', $scope->period->moments());
    }
}
