<?php

namespace App\Http\Controllers;

use App\Http\Requests\MatrixRequest;
use App\Http\Resources\MatrixResource;
use App\Models\Matrix;
use App\Models\MatrixProfile;
use App\Models\Profile;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class MatrixController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        abort_if(! auth()->user()->can('view_matrixes'), 403, '');

        return Inertia::render('Matrixes/Index', [
            'record' => MatrixResource::collection(
                Matrix::query()
                    ->with(['profiles.parameters:id,active,price', 'profiles.type.department', 'exemption', 'tax_category'])
                    ->withCount('products')
                    ->when(request()->integer('profile'), fn (Builder $query, int $id): Builder => $query
                        ->whereHas('profiles', fn (Builder $profiles): Builder => $profiles->whereKey($id)))
                    ->when(request('filter') === 'unlinked', fn (Builder $query): Builder => $query->doesntHave('products'))
                    ->when(request()->filled('search'), function (Builder $query): void {
                        $term = '%'.request()->string('search')->trim().'%';
                        $query->where(fn (Builder $search): Builder => $search->whereLike('code', $term)->orWhereLike('description', $term)
                            ->orWhereHas('profiles', fn (Builder $profiles): Builder => $profiles->whereLike('profiles.name', $term)->orWhereLike('profiles.code', $term))
                            ->orWhereHas('profiles.activeParameters', fn (Builder $parameters): Builder => $parameters->whereLike('parameters.name', $term)->orWhereLike('parameters.code', $term))
                            ->orWhereHas('products', fn (Builder $products): Builder => $products->whereLike('products.name', $term)));
                    })
                    ->when(request('filter') === 'trashed', fn (Builder $query): Builder => $query->withTrashed())
                    ->latest()->latest('id')
                    ->paginate(10)
                    ->withQueryString()
            ),
            'slideOverEdit' => false,
            'fields' => [
                [
                    'name' => trans('gestlab.general.labels.matrixes.code'),
                    'value' => 'code',
                ],
                [
                    'name' => trans('gestlab.general.labels.matrixes.description'),
                    'value' => 'description',
                ],
                [
                    'name' => trans('gestlab.general.labels.matrixes.price'),
                    'value' => 'price',
                ],
                ['name' => 'Composição', 'value' => 'coverage'],
            ],
            'model' => Matrix::MENU_NAME,
            'abilities' => method_exists(Matrix::class, 'getAbilities') ? collect(Matrix::ABILITIES)->map(function ($item) {
                return $item.'_'.Matrix::MENU_NAME;
            }) : collect(config('gestlab.default_abilities'))->map(function ($item) {
                return $item.'_'.Matrix::MENU_NAME;
            }),
            'query' => request()->only(['search', 'filter', 'profile']),
            'context' => request()->integer('profile') ? Profile::query()->whereKey(request()->integer('profile'))->value('name') : null,
        ]);
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create(Request $request): Response
    {
        abort_if(! auth()->user()->can('add_matrixes'), 403, '');

        $input = $request->validate([
            'profiles' => ['sometimes', 'array', 'list'],
            'profiles.*' => ['integer', 'distinct', 'min:1'],
        ]);
        $ids = $input['profiles'] ?? [];
        $profiles = $ids ? Profile::query()->with(['parameters', 'type.department'])->whereKey($ids)
            ->has('activeParameters')->has('type.department')->orderBy('name')->get() : collect();

        return Inertia::render('Matrixes/Create', [
            'selection' => $profiles->map(fn (Profile $item): array => $this->profileRow($item)),
            'unavailable' => count($ids) - $profiles->count(),
        ]);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(MatrixRequest $request)
    {
        abort_if(! auth()->user()->can('add_matrixes'), 403, '');

        DB::transaction(function () use ($request): void {
            $configuration = $request->configuration();
            $matrix = new Matrix($configuration['attributes']);
            abort_unless($matrix->save(), 409);
            $matrix->profiles()->attach($configuration['profiles']);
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
        abort_if(! auth()->user()->can('view_matrixes'), 403, '');

        $record = Matrix::with([
            'profiles.parameters.exemption', 'profiles.parameters.tax_category', 'profiles.parameters.formula',
            'profiles.type.department',
            'exemption',
            'tax_category',
        ])->findOrFail($id);

        return Inertia::render('Matrixes/Show', [
            'record' => MatrixResource::make($record),
        ]);
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit($id)
    {
        abort_if(! auth()->user()->can('edit_matrixes'), 403, '');

        // Find the record
        $record = Matrix::with([
            'profiles.type.department',
            'profiles.parameters',
            'exemption',
            'tax_category',
        ])->findOrFail($id);

        // Return Inertia View with record data
        return Inertia::render('Matrixes/Edit', [
            'record' => [
                'id' => $record->id,
                'code' => $record->code,
                'description' => $record->description,
                'price' => $record->price_based_on_profiles,
                'fixed_price' => $record->fixed_price,
                'tax_id' => [
                    'value' => $record->tax_id,
                    'percent' => $record->tax_percentage,
                    'label' => $record?->tax_category?->name,
                ],
                'exemption_id' => [
                    'value' => $record?->exemption_id,
                    'label' => $record?->exemption?->code,
                ],
                'exemption_code' => $record->exemption_code,
                'charge_tax' => $record->charge_tax,
                'withhold_tax' => $record->withhold_tax,
                'tax_percentage' => $record->tax_percentage,
                'profiles' => $record->profiles->map(fn (Profile $item): array => $this->profileRow($item)),
            ],
        ]);
    }

    /** @return array<string, mixed> */
    private function profileRow(Profile $item): array
    {
        return [
            'profile_id' => [
                'value' => $item->id,
                'label' => $item->name,
                'code' => $item->code,
                'department_id' => $item->type?->department?->id,
                'department_name' => $item->type?->department?->name,
                'category_name' => $item->type?->name,
                'parameters_price' => $item->price_based_on_parameters,
                'parameters' => $item->parameters->where('active', true)->map(fn ($parameter): array => $parameter->only(['id', 'name']))->values(),
                'active_parameter_count' => $item->parameters->where('active', true)->count(),
                'total_parameter_count' => $item->parameters->count(),
            ],
            'profile' => $item->name,
            'price' => $item->price_based_on_parameters,
        ];
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(MatrixRequest $request, $id)
    {
        abort_if(! auth()->user()->can('edit_matrixes'), 403, '');

        DB::transaction(function () use ($request, $id): void {
            $matrix = Matrix::query()->lockForUpdate()->findOrFail($id);
            $configuration = $request->configuration();
            abort_unless($matrix->update($configuration['attributes']), 409);

            $profileIds = array_keys($configuration['profiles']);
            MatrixProfile::query()->where('matrix_id', $matrix->id)->whereNotIn('profile_id', $profileIds)->delete();
            MatrixProfile::onlyTrashed()->where('matrix_id', $matrix->id)->whereIn('profile_id', $profileIds)->restore();
            $matrix->profiles()->syncWithoutDetaching($configuration['profiles']);
        }, 3);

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
        abort_if(! auth()->user()->can('delete_matrixes'), 403, '');

        request()->validate([
            'recordIds' => ['required', 'array'],
        ]);
        // Find and delete the record
        foreach (Matrix::withTrashed()->findOrFail(request('recordIds')) as $record) {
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
        abort_if(! auth()->user()->can('restore_matrixes'), 403, '');

        request()->validate([
            'recordIds' => ['required', 'array'],
        ]);
        // Find and restore the record
        foreach (Matrix::withTrashed()->findOrFail(request('recordIds')) as $record) {
            $record->restore();
        }

        return redirect()->back()->with([
            'toast' => [
                'title' => trans('gestlab.toasts.notification'),
                'message' => trans('gestlab.toasts.record_successfully_restored'),
            ],
        ]);
    }

    public function getMatrix()
    {
        $data = [];

        if (request()->has('q')) {
            $search = request()->q;

            $data = Matrix::query()
                ->where(fn (Builder $query): Builder => $query->whereLike('description', "%$search%")->orWhereLike('code', "%$search%"))
                ->orderBy('description')->get();
        }

        return response()->json($data);
    }
}
