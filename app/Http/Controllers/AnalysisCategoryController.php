<?php

namespace App\Http\Controllers;

use App\Http\Requests\AnalysisCategoryRequest;
use App\Http\Resources\AnalysisCategoryResource;
use App\Models\AnalysisCategory;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class AnalysisCategoryController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        abort_if(! auth()->user()->can('view_analysis_categories'), 403, '');

        return Inertia::render('AnalysisCategories/Index', [
            'record' => AnalysisCategoryResource::collection(
                AnalysisCategory::query()
                    ->with('department')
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
                    'name' => trans('gestlab.general.labels.analysis_categories.name'),
                    'value' => 'name',
                ],
                [
                    'name' => trans('gestlab.general.labels.analysis_categories.code'),
                    'value' => 'code',
                ],
                [
                    'name' => trans('gestlab.general.labels.analysis_categories.description'),
                    'value' => 'description',
                ],
            ],
            'model' => AnalysisCategory::MENU_NAME,
            'abilities' => method_exists(Unit::class, 'getAbilities') ? collect(AnalysisCategory::ABILITIES)->map(function ($item) {
                return $item.'_'.AnalysisCategory::MENU_NAME;
            }) : collect(config('gestlab.default_abilities'))->map(function ($item) {
                return $item.'_'.AnalysisCategory::MENU_NAME;
            }),
            'query' => request()->only(['search', 'trashed']),
        ]);
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        abort_if(! auth()->user()->can('add_analysis_categories'), 403, '');

        return $this->index()->with('openCreate', true);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(AnalysisCategoryRequest $request)
    {
        abort_if(! auth()->user()->can('add_analysis_categories'), 403, '');

        // Persiste data to DB
        AnalysisCategory::create($request->validated());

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
        abort_if(! auth()->user()->can('edit_analysis_categories'), 403, '');
        // Find the record
        $record = AnalysisCategory::findOrFail($id);

        return $this->index()->with('initialRecord', AnalysisCategoryResource::make($record));
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(AnalysisCategoryRequest $request, $id)
    {
        abort_if(! auth()->user()->can('edit_analysis_categories'), 403, '');
        // Find the record
        $record = AnalysisCategory::findOrFail($id);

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
        abort_if(! auth()->user()->can('delete_analysis_categories'), 403, '');

        request()->validate([
            'recordIds' => ['required', 'array'],
        ]);
        // Find and delete the record
        foreach (AnalysisCategory::withTrashed()->findOrFail(request('recordIds')) as $record) {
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
        abort_if(! auth()->user()->can('restore_analysis_categories'), 403, '');

        request()->validate([
            'recordIds' => ['required', 'array'],
        ]);
        // Find and restore the record
        foreach (AnalysisCategory::withTrashed()->findOrFail(request('recordIds')) as $record) {
            $record->restore();
        }

        return redirect()->back()->with([
            'toast' => [
                'title' => trans('gestlab.toasts.notification'),
                'message' => trans('gestlab.toasts.record_successfully_restored'),
            ],
        ]);
    }

    public function getAnalysisCategory()
    {
        $data = [];

        if (request()->has('q')) {
            $search = request()->q;

            $data = DB::table('analysis_categories')
                ->leftJoin('departments', 'departments.id', '=', 'analysis_categories.department_id')
                ->select(
                    'analysis_categories.*',
                    'departments.name as department_name'
                )
                ->whereNull('analysis_categories.deleted_at')
                ->whereNull('departments.deleted_at')
                ->when(request()->boolean('for_profile'), fn ($query) => $query->whereNotNull('departments.id'))
                ->where(function ($query) use ($search) {
                    $query->whereLike('analysis_categories.name', "%$search%")
                        ->orWhereLike('analysis_categories.code', "%$search%")
                        ->orWhereLike('departments.name', "%$search%");
                })
                ->get();
        }

        return response()->json($data);
    }
}
