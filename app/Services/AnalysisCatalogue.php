<?php

namespace App\Services;

use App\Models\Matrix;
use App\Models\PackagingCategory;
use App\Models\Parameter;
use App\Models\Product;
use App\Models\Profile;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

class AnalysisCatalogue
{
    /** @return Builder<Product> */
    public function products(): Builder
    {
        return Product::query()->where('is_control_material', false);
    }

    /** @return Builder<Profile> */
    private function profiles(): Builder
    {
        return Profile::query()->with(['type.department:id,name', 'activeParameters:id,name'])
            ->select(['id', 'name', 'category_id']);
    }

    /** @return array{id:int, name:string, department_id:?int, parameters:list<array{id:int,name:string}>} */
    private function definition(Profile $profile): array
    {
        return [
            'id' => $profile->id,
            'name' => $profile->name,
            'department_id' => $profile->type?->department?->id,
            'parameters' => $profile->activeParameters->unique('id')->sortBy('id')->values()
                ->map(fn (Parameter $parameter): array => $parameter->only(['id', 'name']))->all(),
        ];
    }

    /** @return array<string, mixed> */
    public function options(): array
    {
        $profiles = $this->profiles()->orderBy('name')->orderBy('id')->get();
        $definitions = $profiles->mapWithKeys(fn (Profile $profile): array => [$profile->id => $this->definition($profile)]);
        $available = $definitions->filter(fn (array $profile): bool => $profile['department_id'] && $profile['parameters']);
        $matrixes = Matrix::query()->with('profiles:id')->orderBy('description')->orderBy('code')->get(['id', 'description', 'code']);
        $byId = $matrixes->keyBy('id');

        return [
            'analysis_profiles' => $profiles->map(fn (Profile $profile): array => $profile->only(['id', 'name', 'category_id'])),
            'profile_details' => $definitions->map(fn (array $profile): array => Arr::only($profile, ['department_id', 'parameters'])),
            'matrixes' => $matrixes->map(fn (Matrix $matrix): array => [
                'id' => $matrix->id, 'description' => $matrix->description ?: $matrix->code,
                'profile_ids' => $matrix->profiles->pluck('id')->unique()->filter(fn (int $id): bool => $available->has($id))->values(),
            ]),
            'products' => $this->products()->orderBy('name')->get(['id', 'name', 'matrix_id'])
                ->map(fn (Product $product): array => [
                    'id' => $product->id, 'name' => $product->name,
                    'matrix_id' => $product->matrix_id, 'matrix' => $byId->get($product->matrix_id)?->description ?: $byId->get($product->matrix_id)?->code,
                ]),
            'packaging_categories' => PackagingCategory::query()->orderBy('name')->get(['id', 'name', 'description']),
        ];
    }

    /**
     * Resolve only the requested profiles. An empty selection must never expand to a whole matrix.
     *
     * @param  array<string, mixed>  $details
     * @return array<string, mixed>
     */
    public function resolve(array $details, ?int $matchedProductId = null): array
    {
        $productId = $details['product_id'] ?? $matchedProductId;
        $product = $productId ? $this->products()->find($productId) : null;
        if ($productId && ! $product) {
            throw ValidationException::withMessages(['details.product_id' => 'O produto já não está disponível.']);
        }

        $matrixId = $product?->matrix_id ?? $details['matrix_id'] ?? null;
        $matrix = Matrix::query()->find($matrixId);
        if (! $matrix || ($product && (int) $product->matrix_id !== $matrix->id)
            || (isset($details['matrix_id']) && (int) $details['matrix_id'] !== $matrix->id)) {
            throw ValidationException::withMessages(['details.matrix_id' => 'Verifique a matriz associada ao produto.']);
        }

        $ids = collect($details['requested_profiles'] ?? [])->map(fn (mixed $id): int => (int) $id);
        $profiles = $this->profiles()->whereIn('id', $ids)
            ->whereHas('matrixes', fn (Builder $query): Builder => $query->where('matrixes.id', $matrix->id))
            ->orderBy('id')->get()->map(fn (Profile $profile): array => $this->definition($profile));
        if ($ids->isEmpty() || $profiles->count() !== $ids->count()
            || $profiles->contains(fn (array $profile): bool => ! $profile['department_id'] || ! $profile['parameters'])
            || $profiles->pluck('department_id')->unique()->count() !== 1) {
            throw ValidationException::withMessages(['details.requested_profiles' => 'Seleccione perfis da matriz com parâmetros activos e do mesmo departamento.']);
        }

        return [
            'product_id' => $product?->id,
            'product_name' => $product?->name ?? $details['product_name'] ?? null,
            'matrix_id' => $matrix->id,
            'matrix' => $matrix->description ?: $matrix->code,
            'department_id' => $profiles->first()['department_id'],
            'profiles' => $profiles->all(),
        ];
    }

    /**
     * @param  array<string, mixed>  $details
     * @return array<string, mixed>
     */
    public function submission(array $details): array
    {
        $details['requested_profiles'] = array_map('intval', $details['requested_profiles']);
        $packagingIds = collect($details['samples'] ?? [])->pluck('packaging_id')->push($details['packaging_id'] ?? null)
            ->filter()->unique();
        $packaging = PackagingCategory::query()->whereIn('id', $packagingIds)->pluck('name', 'id');
        if ($packagingIds->count() !== $packaging->count()) {
            throw ValidationException::withMessages(['details.packaging_id' => 'Seleccione uma embalagem disponível.']);
        }
        if (isset($details['packaging_id'])) {
            $details['packaging_id'] = (int) $details['packaging_id'];
            $details['packaging'] = $packaging->get($details['packaging_id']);
        }

        if (isset($details['product_id']) || isset($details['matrix_id'])) {
            $scope = $this->resolve($details);
            $details = array_replace($details, Arr::only($scope, ['product_id', 'product_name', 'matrix_id', 'matrix']));
            $details['submitted_scope'] = $scope;
        } else {
            $profiles = Profile::query()->with('type.department:id')->whereKey($details['requested_profiles'])->get(['id', 'category_id']);
            if ($profiles->count() !== count($details['requested_profiles'])
                || $profiles->pluck('type.department.id')->filter()->unique()->count() > 1) {
                throw ValidationException::withMessages([
                    'details.requested_profiles' => 'Escolha perfis disponíveis de um único departamento.',
                ]);
            }
        }

        $details['requires_review'] = true;
        $rows = [];
        foreach ($details['samples'] ?? [] as $index => $row) {
            foreach (['product_id' => 'product_name', 'matrix_id' => 'matrix'] as $field => $label) {
                if (blank($details[$label] ?? null) && filled($row[$label] ?? null)) {
                    $details[$label] = trim($row[$label]);
                }
                if ((isset($row[$field]) && (int) $row[$field] !== (int) ($details[$field] ?? 0))
                    || (filled($row[$label] ?? null)
                        && mb_strtolower(trim($row[$label])) !== mb_strtolower(trim($details[$label])))) {
                    throw ValidationException::withMessages(["details.samples.{$index}.{$label}" => 'A linha '.($index + 1).' não corresponde ao produto e à matriz escolhidos. Separe produtos diferentes em pedidos distintos.']);
                }
                if (isset($details[$field])) {
                    $row[$field] = $details[$field];
                    $row[$label] = $details[$label];
                }
            }
            if (isset($row['packaging_id'])) {
                $row['packaging_id'] = (int) $row['packaging_id'];
                $row['packaging'] = $packaging->get($row['packaging_id']);
            }
            $rows[] = ['batch_index' => $index, ...$row];
        }

        if ($rows !== []) {
            unset($details['sample_name'], $details['lot'], $details['quantity']);
        }
        $details['samples'] = $rows;
        $details['sample_count'] = count($rows);

        return $details;
    }
}
