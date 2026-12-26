<?php

namespace App\Traits;

use App\Models\CollectionProduct;
use App\Models\LabCode;
use App\Models\User;
use App\Support\NotificationTemplateService;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * The page has already answered by the time a queued job fails, so the person who asked must be told afterwards.
 */
trait ReportsFailedLaboratoryWork
{
    /**
     * @param  string  $work  what could not be done, completing "Não foi possível …"
     */
    private function tellWhoAsked(int $userId, int $labId, string $work, LabCode|CollectionProduct|null $source, ?Throwable $problem): void
    {
        $user = User::query()->find($userId);

        if (! $user || ! $source) {
            return;
        }

        $code = $source instanceof LabCode ? $source : LabCode::query()->where('collection_id', $source->id)->first();
        $reason = match (true) {
            $problem instanceof ValidationException => collect($problem->errors())->flatten()->first(),
            $problem instanceof HttpExceptionInterface && $problem->getStatusCode() < 500 => $problem->getMessage() ?: null,
            default => null,
        };

        rescue(fn (): int => app(NotificationTemplateService::class)->notify([$user], 'lab.work.failed', [
            'lab_id' => $labId,
            $source instanceof LabCode ? 'lab_code_id' : 'collection_product_id' => $source->id,
            'work' => $work,
            'sample_code' => $code?->sampleReference() ?? $source->sampleEntry?->code ?? 'por identificar',
            'reason' => $reason ?? 'Tente novamente e, se o problema continuar, contacte o administrador do sistema.',
            'document_url' => $source instanceof LabCode ? route('analysis.index') : route('programmedcollections.index'),
        ]));
    }
}
