<?php

namespace App\Http\Controllers;

use App\Http\Requests\PermissionRequest;
use App\Http\Resources\PermissionResource;
use App\Models\Permission;
use App\Models\Role;
use App\Services\StaffAccountAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class PermissionController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        abort_if(! auth()->user()->can('view_permissions'), 403, '');

        return Inertia::render('Permissions/Index', [
            'record' => PermissionResource::collection(
                Permission::query()
                    ->when(request()->input('search'), function ($query, $search) {
                        $query->where('name', 'ilike', "%{$search}%");
                    })
                    ->latest()
                    ->paginate(10)
                    ->withQueryString()
            ),
            'slideOverEdit' => true,
            'manageGlobalAccess' => app(StaffAccountAccess::class)->isSystemAdministrator(request()->user()),
            'fields' => [
                [
                    'name' => trans('gestlab.general.labels.permissions.name'),
                    'value' => 'name',
                ],
                [
                    'name' => trans('gestlab.general.labels.permissions.label'),
                    'value' => 'label',
                ],
                [
                    'name' => trans('gestlab.general.labels.permissions.guard_name'),
                    'value' => 'guard_name',
                ],
            ],
            'model' => Permission::MENU_NAME,
            'abilities' => method_exists(Permission::class, 'getAbilities') ? collect(Permission::ABILITIES)->map(function ($item) {
                return $item.'_'.Permission::MENU_NAME;
            }) : collect(config('gestlab.default_abilities'))->map(function ($item) {
                return $item.'_'.Permission::MENU_NAME;
            }),
            'query' => request()->only(['search', 'trashed']),
        ]);
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        app(StaffAccountAccess::class)->authorizeSystem(request()->user(), 'add_permissions');
        abort_if(! auth()->user()->can('add_permissions'), 403, '');

        return $this->index()->with('openCreate', true);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(PermissionRequest $request)
    {
        app(StaffAccountAccess::class)->authorizeSystem($request->user(), 'add_permissions');
        abort_if(! auth()->user()->can('add_permissions'), 403, '');

        // Persiste data to DB
        $record = Permission::create($request->validated());

        // dd($record);

        // sync permission for admin
        if ($role = Role::where('name', 'admin')->first()) {
            $role->givePermissionTo($record->name);
        }

        return to_route('permissions.index')->with([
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
        app(StaffAccountAccess::class)->authorizeSystem(request()->user(), 'edit_permissions');
        abort_if(! auth()->user()->can('edit_permissions'), 403, '');

        // Find the record
        $record = Permission::findOrFail($id);

        return $this->index()->with('initialRecord', $record->only(['id', 'name', 'label', 'guard_name']));
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(PermissionRequest $request, $id)
    {
        app(StaffAccountAccess::class)->authorizeSystem($request->user(), 'edit_permissions');
        abort_if(! auth()->user()->can('edit_permissions'), 403, '');

        DB::transaction(function () use ($request, $id): void {

            tap(Permission::findOrFail($id), function ($record) use ($request) {

                $record->update($request->validated());

            });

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
        app(StaffAccountAccess::class)->authorizeSystem(request()->user(), 'delete_permissions');
        abort_if(! auth()->user()->can('delete_permissions'), 403, '');

        request()->validate([
            'recordIds' => ['required', 'array'],
        ]);
        // Find and delete the record
        DB::transaction(function (): void {
            foreach (Permission::findOrFail(request('recordIds')) as $record) {
                $name = $record->label ?: $record->name;

                if (in_array($record->name, Permission::defaultPermissions(), true)) {
                    throw ValidationException::withMessages(['recordIds' => "A permissão “{$name}” é necessária ao funcionamento do sistema e não pode ser eliminada."]);
                }

                if ($record->users()->exists() || $record->roles()->where('name', '!=', 'admin')->exists()) {
                    throw ValidationException::withMessages(['recordIds' => "A permissão “{$name}” está atribuída a funções ou contas. Retire-a antes de a eliminar."]);
                }

                $record->delete();
            }
        });

        return redirect()->back()->with([
            'toast' => [
                'title' => trans('gestlab.toasts.notification'),
                'message' => trans('gestlab.toasts.record_successfully_deleted'),
            ],
        ]);
    }

    public function getPermission()
    {
        $data = [];

        if (request()->has('q')) {
            $search = request()->q;

            $data = DB::table('permissions')
                ->select('permissions.*')
                ->where('name', 'ilike', "%$search%")
                ->orWhere('guard_name', 'ilike', "%$search%")
                ->orWhere('label', 'ilike', "%$search%")
                ->get();
        }

        return response()->json($data);
    }
}
