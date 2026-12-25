<?php

namespace App\Http\Controllers;

use App\Http\Requests\ProfileRequest;
use App\Http\Resources\ProfileResource;
use App\Models\Matrix;
use App\Models\Parameter;
use App\Models\Profile;
use App\Models\ResultCategory;
use App\Models\Unit;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class ProfileController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        abort_if(! auth()->user()->can('view_profiles'), 403, '');

        return Inertia::render('Profiles/Index', [
            'record' => ProfileResource::collection(
                Profile::query()
                    ->with(['parameters:id,active,price', 'type.department'])
                    ->withCount(['matrixes', 'activeParameters'])
                    ->when(request()->integer('matrix'), fn (Builder $query, int $id): Builder => $query
                        ->whereHas('matrixes', fn (Builder $matrixes): Builder => $matrixes->whereKey($id)))
                    ->when(request()->integer('parameter'), fn (Builder $query, int $id): Builder => $query
                        ->whereHas('parameters', fn (Builder $parameters): Builder => $parameters->whereKey($id)))
                    ->when(request('filter') === 'unlinked', fn (Builder $query): Builder => $query->doesntHave('matrixes'))
                    ->when(request('filter') === 'incomplete', fn (Builder $query): Builder => $query
                        ->where(fn (Builder $profile): Builder => $profile->doesntHave('activeParameters')->orDoesntHave('type.department')))
                    ->when(request()->filled('search'), function (Builder $query): void {
                        $term = '%'.request()->string('search')->trim().'%';
                        $query->where(fn (Builder $search): Builder => $search->whereLike('name', $term)->orWhereLike('code', $term)
                            ->orWhereLike('description', $term)
                            ->orWhereHas('type.department', fn (Builder $department): Builder => $department->whereLike('name', $term))
                            ->orWhereHas('parameters', fn (Builder $parameters): Builder => $parameters->whereLike('parameters.name', $term)->orWhereLike('parameters.code', $term))
                            ->orWhereHas('matrixes', fn (Builder $matrixes): Builder => $matrixes->whereLike('matrixes.description', $term)->orWhereLike('matrixes.code', $term)));
                    })
                    ->when(request('filter') === 'trashed', fn (Builder $query): Builder => $query->withTrashed())
                    ->latest()->latest('id')
                    ->paginate(10)
                    ->withQueryString()
            ),
            'slideOverEdit' => false,
            'fields' => [
                [
                    'name' => trans('gestlab.general.labels.profiles.name'),
                    'value' => 'name',
                ],
                [
                    'name' => trans('gestlab.general.labels.profiles.code'),
                    'value' => 'code',
                ],
                ['name' => 'Utilização', 'value' => 'coverage'],
                [
                    'name' => trans('gestlab.general.labels.profiles.category_id_1'),
                    'value' => 'category',
                ],
            ],
            'model' => Profile::MENU_NAME,
            'abilities' => method_exists(Profile::class, 'getAbilities') ? collect(Profile::ABILITIES)->map(function ($item) {
                return $item.'_'.Profile::MENU_NAME;
            }) : collect(config('gestlab.default_abilities'))->map(function ($item) {
                return $item.'_'.Profile::MENU_NAME;
            }),
            'query' => request()->only(['search', 'filter', 'matrix', 'parameter']),
            'context' => request()->integer('matrix') ? Matrix::query()->whereKey(request()->integer('matrix'))->value('description')
                : (request()->integer('parameter') ? Parameter::query()->whereKey(request()->integer('parameter'))->value('name') : null),
        ]);
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create(Request $request): Response
    {
        abort_if(! auth()->user()->can('add_profiles'), 403, '');

        $input = $request->validate([
            'from_profile' => ['sometimes', 'integer', 'min:1', 'prohibits:parameters'],
            'parameters' => ['sometimes', 'array', 'list'],
            'parameters.*' => ['integer', 'distinct', 'min:1'],
        ]);
        if (isset($input['from_profile'])) {
            abort_unless($request->user()->can('view_profiles'), 403);
            $base = Profile::query()->with(['type.department', 'parameters'])->findOrFail($input['from_profile']);
            $parameters = $base->parameters->where('active', true)->unique('id')->values();
            $units = Unit::query()->whereKey($parameters->pluck('pivot.unit_id')->filter()->unique())->pluck('code', 'id');
            $categories = ResultCategory::query()->whereKey($parameters->pluck('pivot.category_id')->filter()->unique())->pluck('name', 'id');

            return Inertia::render('Profiles/Create', [
                'baseProfile' => [
                    'name' => $base->name,
                    'category_id' => $base->type?->department ? $this->categoryOption($base) : null,
                ],
                'selection' => $parameters->map(function (Parameter $parameter) use ($units, $categories): array {
                    $unit = $parameter->pivot->unit_id;
                    $category = $parameter->pivot->category_id;

                    return [
                        ...$parameter->only(['id', 'name', 'code', 'price', 'optimal_analysis_time', 'active']),
                        'unit_id' => $units->has($unit) ? ['value' => $unit, 'label' => $units->get($unit)] : null,
                        'category_id' => $categories->has($category) ? ['value' => $category, 'label' => $categories->get($category)] : null,
                    ];
                }),
                'unavailable' => $base->parameters->count() - $parameters->count(),
            ]);
        }

        $ids = $input['parameters'] ?? [];
        $parameters = $ids ? Parameter::query()->whereKey($ids)->where('active', true)
            ->orderBy('name')->get(['id', 'name', 'code', 'price', 'optimal_analysis_time', 'active']) : collect();

        return Inertia::render('Profiles/Create', [
            'selection' => $parameters,
            'unavailable' => count($ids) - $parameters->count(),
        ]);
    }

    /** @return array<string, mixed>|null */
    private function categoryOption(Profile $profile): ?array
    {
        $category = $profile->type;

        return $category ? [
            'value' => $category->id,
            'label' => collect([$category->code, $category->name])->filter()->join(' · '),
            'name' => $category->name,
            'department_id' => $category->department_id,
            'department_name' => $category->department?->name,
        ] : null;
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(ProfileRequest $request)
    {
        abort_if(! auth()->user()->can('add_profiles'), 403, '');

        DB::transaction(function () use ($request): void {
            $configuration = $request->configuration();
            $profile = Profile::create($configuration['attributes']);
            $profile->parameters()->attach($configuration['parameters']);
        });

        return redirect()->back()->with([
            'toast' => [
                'title' => trans('gestlab.toasts.notification'),
                'message' => trans('gestlab.toasts.record_successfully_created'),
            ],
        ]);

    }

    /**
     * Display the specified resource.
     */
    public function show($id)
    {
        abort_unless(auth()->user()->can('view_profiles'), 403);
        $record = Profile::with(['parameters.exemption', 'parameters.tax_category', 'parameters.formula', 'type.department'])
            ->withCount('matrixes')->findOrFail($id);

        return Inertia::render('Profiles/Show', [
            'record' => ProfileResource::make($record),
        ]);
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit($id)
    {
        abort_if(! auth()->user()->can('edit_profiles'), 403, '');

        $record = Profile::with(['parameters', 'type.department'])->withCount('matrixes')->findOrFail($id);

        return Inertia::render('Profiles/Edit', [
            'record' => [
                'id' => $record->id,
                'name' => $record->name,
                'code' => $record->code,
                'description' => $record->description,
                'price' => $record->price_based_on_parameters ?? 0,
                'category_id' => $this->categoryOption($record),
                'matrixes_count' => $record->matrixes_count,
                'parameters' => collect($record->parameters)->map(function ($item) {
                    return [
                        'parameter' => $item->name,
                        'parameter_id' => [
                            'value' => $item->id,
                            'label' => $item->name,
                            'code' => $item->code,
                            'active' => (bool) $item->active,
                        ],
                        'min_ref_value' => $item->pivot->min_ref_value,
                        'max_ref_value' => $item->pivot->max_ref_value,
                        'extra_data' => json_decode($item->pivot->extra_data ?? '[]', true),
                        'optimal_analysis_time' => $item->pivot->optimal_analysis_time ?? null,
                        'dilutions' => $item->pivot->dilutions,
                        'count' => $item->pivot->count,
                        'ref_val_origin' => $item->pivot->ref_val_origin,
                        'accredited' => (bool) $item->pivot->accredited,
                        'subcontractor' => $item->pivot->subcontractor,
                        'uncertainty_coverage_factor' => $item->pivot->uncertainty_coverage_factor,
                        'unit_label' => $item->pivot->unit_label,
                        'unit_id' => [
                            'value' => $item->pivot->unit_id,
                            'label' => $item->pivot->unit_label,
                        ],
                        'protocol_label' => $item->pivot->protocol_label,
                        'protocol_id' => [
                            'value' => $item->pivot->protocol_id,
                            'label' => $item->pivot->protocol_label,
                        ],
                        'standard_label' => $item->pivot->standard_label,
                        'standard_id' => [
                            'value' => $item->pivot->standard_id,
                            'label' => $item->pivot->standard_label,
                        ],
                        'nwp_label' => $item->pivot->nwp_label,
                        'nwp_id' => [
                            'value' => $item->pivot->nwp_id,
                            'label' => $item->pivot->nwp_label,
                        ],
                        'category_label' => $item->pivot->category_label,
                        'category_id' => [
                            'value' => $item->pivot->category_id,
                            'label' => $item->pivot->category_label,
                        ],
                        'formula_label' => $item->pivot->formula_label,
                        'formula_id' => [
                            'value' => $item->pivot->formula_id,
                            'label' => $item->pivot->formula_label,
                        ],
                        'price' => $item->price,
                    ];
                }),
            ],
        ]);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(ProfileRequest $request, $id)
    {
        abort_if(! auth()->user()->can('edit_profiles'), 403, '');

        DB::transaction(function () use ($request, $id): void {

            $record = Profile::query()->lockForUpdate()->findOrFail($id);
            $configuration = $request->configuration();
            abort_unless($record->update($configuration['attributes']), 409);
            $record->parameters()->sync($configuration['parameters']);

        });

        return redirect()->back()->with([
            'toast' => [
                'title' => trans('gestlab.toasts.notification'),
                'message' => trans('gestlab.toasts.record_successfully_updated'),
            ],
        ]);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy()
    {
        abort_if(! auth()->user()->can('delete_profiles'), 403, '');

        request()->validate([
            'recordIds' => ['required', 'array'],
        ]);
        // Find and delete the record
        foreach (Profile::withTrashed()->findOrFail(request('recordIds')) as $record) {
            $record->delete();
        }

        return redirect()->back()->with([
            'toast' => [
                'title' => trans('gestlab.toasts.notification'),
                'message' => trans('gestlab.toasts.record_successfully_deleted'),
            ],
        ]);
    }

    /**
     * restore the specified resource from storage.
     */
    public function restore()
    {
        abort_if(! auth()->user()->can('restore_profiles'), 403, '');

        request()->validate([
            'recordIds' => ['required', 'array'],
        ]);
        // Find and restore the record
        foreach (Profile::withTrashed()->findOrFail(request('recordIds')) as $record) {
            $record->restore();
        }

        return redirect()->back()->with([
            'toast' => [
                'title' => trans('gestlab.toasts.notification'),
                'message' => trans('gestlab.toasts.record_successfully_restored'),
            ],
        ]);
    }

    public function getProfile(Request $request): JsonResponse
    {
        $term = '%'.$request->string('q')->trim().'%';
        $profiles = Profile::query()->with(['type.department', 'parameters:id,name,price,active'])
            ->withCount(['parameter_profiles as total_parameter_count' => fn (Builder $query): Builder => $query->whereNull('deleted_at')])
            ->when($request->boolean('for_matrix'), fn (Builder $query): Builder => $query->has('type.department')->has('activeParameters'))
            ->when($request->integer('department_id'), fn (Builder $query, int $id): Builder => $query
                ->whereHas('type', fn (Builder $category): Builder => $category->where('department_id', $id)))
            ->when($request->filled('q'), fn (Builder $query): Builder => $query
                ->where(fn (Builder $search): Builder => $search->whereLike('profiles.name', $term)->orWhereLike('profiles.code', $term)
                    ->orWhereHas('activeParameters', fn (Builder $parameters): Builder => $parameters
                        ->whereLike('parameters.name', $term)->orWhereLike('parameters.code', $term))))
            ->orderBy('name')->orderBy('id')->get();

        return response()->json($profiles->map(function (Profile $profile) use ($request): array {
            $active = $profile->parameters->where('active', true)->unique('id')->values();

            return [
                ...$profile->attributesToArray(),
                'parameters_price' => $profile->price_based_on_parameters,
                'active_parameter_count' => $active->count(),
                'department_id' => $profile->type?->department?->id,
                'department_name' => $profile->type?->department?->name,
                'category_name' => $profile->type?->name,
                'category_code' => $profile->type?->code,
                ...($request->boolean('for_matrix') ? [
                    'parameters' => $active->map(fn (Parameter $parameter): array => $parameter->only(['id', 'name'])),
                ] : []),
            ];
        }));
    }
}
