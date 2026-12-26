<?php

namespace App\Http\Controllers;

use App\Http\Requests\TaxTypeRequest;
use App\Http\Resources\TaxTypeResource;
use App\Models\TaxType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

class TaxTypeController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        abort_if(! auth()->user()->can('view_tax_types'), 403, '');

        return Inertia::render('TaxTypes/Index', [
            'record' => TaxTypeResource::collection(
                TaxType::query()
                    ->when(request()->input('search'), function ($query, $search) {
                        $query->where('name', 'ilike', "%{$search}%");
                    })
                    ->when(request()->input('filter'), function ($query, $filter) {
                        if ($filter === 'trashed') {
                            $query->withTrashed();
                        }
                    })
                    ->latest()
                    ->paginate(10)
                    ->withQueryString()
            ),
            'slideOverEdit' => true,
            'fields' => [
                [
                    'name' => trans('gestlab.general.labels.tax_types.name'),
                    'value' => 'name',
                ],
                [
                    'name' => trans('gestlab.general.labels.tax_types.percent'),
                    'value' => 'percent',
                ],
                [
                    'name' => trans('gestlab.general.labels.tax_types.description'),
                    'value' => 'description',
                ],
            ],
            'model' => TaxType::MENU_NAME,
            'abilities' => method_exists(TaxType::class, 'getAbilities') ? collect(TaxType::ABILITIES)->map(function ($item) {
                return $item.'_'.TaxType::MENU_NAME;
            }) : collect(config('gestlab.default_abilities'))->map(function ($item) {
                return $item.'_'.TaxType::MENU_NAME;
            }),
            'query' => request()->only(['search', 'trashed']),
        ]);
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        abort_if(! auth()->user()->can('add_tax_types'), 403, '');

        return $this->index()->with('openCreate', true);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(TaxTypeRequest $request)
    {
        abort_if(! auth()->user()->can('add_tax_types'), 403, '');

        // Persiste data to DB
        TaxType::create($request->validated());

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
        //
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit($id)
    {
        abort_if(! auth()->user()->can('edit_tax_types'), 403, '');

        // Find the record
        $record = TaxType::findOrFail($id);

        return $this->index()->with('initialRecord', TaxTypeResource::make($record));
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(TaxTypeRequest $request, $id)
    {
        abort_if(! auth()->user()->can('edit_tax_types'), 403, '');

        // Find the record
        $record = TaxType::findOrFail($id);

        $record->update($request->validated());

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
        abort_if(! auth()->user()->can('delete_tax_types'), 403, '');

        request()->validate([
            'recordIds' => ['required', 'array'],
        ]);
        // Find and delete the record
        foreach (TaxType::withTrashed()->findOrFail(request('recordIds')) as $record) {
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
        abort_if(! auth()->user()->can('restore_tax_types'), 403, '');

        request()->validate([
            'recordIds' => ['required', 'array'],
        ]);
        // Find and restore the record
        foreach (TaxType::withTrashed()->findOrFail(request('recordIds')) as $record) {
            $record->restore();
        }

        return redirect()->back()->with([
            'toast' => [
                'title' => trans('gestlab.toasts.notification'),
                'message' => trans('gestlab.toasts.record_successfully_restored'),
            ],
        ]);
    }

    public function getTaxType(Request $request): JsonResponse
    {
        $request->validate(['q' => ['nullable', 'string']]);
        if (! $request->has('q')) {
            return response()->json([]);
        }
        $search = '%'.addcslashes($request->string('q')->trim()->value(), '%_\\').'%';

        return response()->json(TaxType::query()
            ->where(fn (Builder $query): Builder => $query->whereLike('name', $search)->orWhereLike('description', $search))
            ->orderBy('name')->orderBy('id')->get());
    }
}
