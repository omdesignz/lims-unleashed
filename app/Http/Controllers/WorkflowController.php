<?php

namespace App\Http\Controllers;

use App\Http\Requests\WorkflowTaskRequest;
use App\Http\Resources\WorkflowTaskResource;
use App\Models\VAPFile;
use App\Models\WorkflowTask;
use App\Services\SampleLaboratoryAccess;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\ValidationException;

class WorkflowController extends Controller
{
    public function __construct(private readonly SampleLaboratoryAccess $laboratory) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $labId = $this->laboratory->activeLabId();
        $tasks = WorkflowTask::query()
            ->with(['comments.creator', 'assignee', 'file'])
            ->when($request->has('file_id'), function ($query) use ($request) {
                $query->where('file_id', $request->file_id);
            })
            ->when($request->has('status'), function ($query) use ($request) {
                $query->where('status', $request->status);
            })
            ->whereHas('file', function ($query) use ($request, $labId) {
                $query->where('lab_id', $labId);
                $user = $request->user();

                if (! $user) {
                    $query->whereRaw('1 = 0');

                    return;
                }

                if (method_exists($user, 'hasRole') && $user->hasRole('admin')) {
                    return;
                }

                $query->where(function ($accessible) use ($user) {
                    $accessible->where('created_by', $user->id)
                        ->orWhereHas('permissions', function ($permissionQuery) use ($user) {
                            $permissionQuery->where('user_id', $user->id);
                        });
                });
            })
            ->get();

        return WorkflowTaskResource::collection($tasks);
    }

    public function store(WorkflowTaskRequest $request): WorkflowTaskResource
    {
        $validated = $request->validated();
        $file = VAPFile::query()->where('lab_id', $this->laboratory->activeLabId())
            ->findOrFail($validated['file_id']);
        abort_unless($file->canBeWrittenBy($request->user()), 403);

        abort_if($request->session()->has('impersonate'), 403);
        if ($file->requires_review || $file->status === 'in_review') {
            throw ValidationException::withMessages(['file_id' => 'Atribua a revisão a partir da ficha do documento.']);
        }

        // A new task starts pending; it is read back so the response carries
        // the status the database gave it.
        $task = WorkflowTask::query()->create($validated)->refresh();

        return new WorkflowTaskResource($task->load(['comments', 'assignee', 'file']));
    }

    public function updateStatus(Request $request, WorkflowTask $task): WorkflowTaskResource
    {
        $file = $task->file;
        abort_unless($file && (int) $file->lab_id === $this->laboratory->activeLabId(), 404);
        $this->authorizeOpinion($request, $task, $file);

        if ($task->version_id || $task->cancelled_at) {
            throw ValidationException::withMessages(['status' => 'Registe o parecer na revisão correspondente.']);
        }

        $validated = $request->validate([
            'status' => 'required|in:pending,in_progress,completed,rejected',
        ]);

        $task->update([
            'status' => $validated['status'],
            'completed_at' => in_array($validated['status'], ['completed', 'rejected'], true) ? now() : null,
        ]);

        return new WorkflowTaskResource($task->load(['comments', 'assignee', 'file']));
    }

    public function addComment(Request $request, WorkflowTask $task): WorkflowTaskResource
    {
        $file = $task->file;
        abort_unless($file && (int) $file->lab_id === $this->laboratory->activeLabId(), 404);
        $this->authorizeOpinion($request, $task, $file);

        $validated = $request->validate([
            'comment' => 'required|string|max:1000',
        ]);

        $task->comments()->create([
            'comment' => $validated['comment'],
            'created_by' => $request->user()->id,
        ]);

        return new WorkflowTaskResource($task->load(['comments.creator', 'assignee']));
    }

    /** The person asked for an opinion gives it, even when they may only read the document. */
    private function authorizeOpinion(Request $request, WorkflowTask $task, VAPFile $file): void
    {
        abort_if($request->session()->has('impersonate'), 403);
        if ($task->version_id !== null) {
            abort_unless($task->isOpen() && $file->status === 'in_review' && ! $file->archived
                && $file->workingVersion()->id === $task->version_id && $task->review_round === $file->workingVersion()->review_round, 403);
        }
        abort_unless($file->canBeWrittenBy($request->user())
            || ($task->assigned_to === $request->user()->id && ($file->canBeReadBy($request->user()) || $file->reviewing($request->user()))), 403);
    }
}
