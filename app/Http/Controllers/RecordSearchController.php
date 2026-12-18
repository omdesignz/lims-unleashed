<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\QualityCertificate;
use App\Models\VAPNonConformity;
use App\Models\VAPSampleEntry;
use App\Services\LabNetworkAccess;
use App\Services\LaboratoryWorkflowOwnership;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Record search for the command palette: a sample code scanned from a label, a
 * certificate number, a client or a nonconformity opens its record directly.
 * Each group follows the permission and laboratory scope of its own module.
 */
class RecordSearchController extends Controller
{
    private const PER_GROUP = 5;

    public function __invoke(Request $request, LabNetworkAccess $access, LaboratoryWorkflowOwnership $ownership): JsonResponse
    {
        $validated = $request->validate(['q' => ['required', 'string', 'min:2', 'max:100']]);
        $term = trim($validated['q']);
        $lab = $access->context($request->user(), $request->session()->get('active_lab_id'))['active_lab'];

        if ($lab === null || mb_strlen($term) < 2) {
            return response()->json(['groups' => []]);
        }

        $labId = (int) $lab['id'];
        $user = $request->user();
        $pattern = '%'.addcslashes($term, '%_\\').'%';
        // An exact code (a scanned label) comes first.
        $exactFirst = fn (Builder $query, string $column): Builder => $query->orderByRaw("CASE WHEN LOWER({$column}) = ? THEN 0 ELSE 1 END", [mb_strtolower($term)]);
        $groups = [];

        if ($user->can('view_samples')) {
            $groups[] = ['label' => 'Amostras', 'items' => $exactFirst(VAPSampleEntry::query()->where('lab_id', $labId)
                ->where(fn (Builder $matches) => $matches->whereLike('code', $pattern)->orWhereLike('name', $pattern)), 'code')
                ->orderByDesc('id')->limit(self::PER_GROUP)->get(['id', 'code', 'name'])
                ->map(fn (VAPSampleEntry $entry): array => [
                    'label' => $entry->code ?: 'Código por atribuir',
                    'detail' => $entry->name,
                    'href' => route('vap_samples.show', $entry->id),
                ])->all()];
        }

        if ($user->can('view_quality_certificates')) {
            $groups[] = ['label' => 'Certificados', 'items' => $exactFirst(QualityCertificate::query()
                ->whereIn('collection_id', $ownership->collectionProductsForLaboratory($labId, true)->withTrashed()->select('collection_product.id'))
                ->whereLike('code', $pattern), 'code')
                ->orderByDesc('id')->limit(self::PER_GROUP)->get(['id', 'code', 'status', 'validated_at'])
                ->map(fn (QualityCertificate $certificate): array => [
                    'label' => $certificate->code,
                    'detail' => $certificate->validated_at ? 'Validado em '.$certificate->validated_at->format('d/m/Y') : 'Por validar',
                    'href' => route('qualitycertificates.show', $certificate->id),
                ])->all()];
        }

        if ($user->can('view_occurrences')) {
            $groups[] = ['label' => 'Não conformidades', 'items' => $exactFirst(VAPNonConformity::query()->where('lab_id', $labId)
                ->where(fn (Builder $matches) => $matches->whereLike('nc_number', $pattern)->orWhereLike('title', $pattern)), 'nc_number')
                ->orderByDesc('id')->limit(self::PER_GROUP)->get(['id', 'nc_number', 'title'])
                ->map(fn (VAPNonConformity $nonConformity): array => [
                    'label' => $nonConformity->nc_number,
                    'detail' => $nonConformity->title,
                    'href' => route('vap_non_conformities.show', $nonConformity->id),
                ])->all()];
        }

        if ($user->can('view_customers')) {
            $groups[] = ['label' => 'Clientes', 'items' => $exactFirst(Customer::query()
                ->where(fn (Builder $matches) => $matches->whereLike('name', $pattern)->orWhereLike('code', $pattern)), 'code')
                ->orderBy('name')->limit(self::PER_GROUP)->get(['id', 'name', 'code'])
                ->map(fn (Customer $customer): array => [
                    'label' => $customer->name,
                    'detail' => $customer->code,
                    'href' => route('customers.show', $customer->id),
                ])->all()];
        }

        return response()->json(['groups' => array_values(array_filter($groups, fn (array $group): bool => $group['items'] !== []))]);
    }
}
