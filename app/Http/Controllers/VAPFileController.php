<?php

namespace App\Http\Controllers;

use App\Actions\ControlDocumentRevision;
use App\Http\Requests\ControlDocumentRevisionRequest;
use App\Http\Requests\DocumentQualityRequest;
use App\Http\Resources\VAPFileResource;
use App\Http\Resources\VAPFileVersionResource;
use App\Models\User;
use App\Models\VAPFile;
use App\Models\VAPFilePermission;
use App\Models\VAPFileShare;
use App\Models\VAPFileVersion;
use App\Services\DocumentQualityLinks;
use App\Services\SampleLaboratoryAccess;
use App\Support\NotificationTemplateService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

class VAPFileController extends Controller
{
    public function __construct(private readonly SampleLaboratoryAccess $laboratory) {}

    public function index(Request $request)
    {
        $files = VAPFile::query()
            ->with([
                'versions.creator',
                'permissions.user',
                'shares.sharedWithUser',
                'tags',
                'creator',
                'owner',
                'approver',
                'supersededBy',
            ])
            ->when($request->has('parent_id'), function ($query) use ($request) {
                $query->where('parent_id', $request->parent_id);
            })
            ->when($request->has('archived'), function ($query) use ($request) {
                $query->where('archived', $request->boolean('archived'));
            })
            ->tap(fn ($query) => $this->scopeAccessibleFiles($query, $request->user()))
            ->orderByRaw("case when type = 'folder' then 0 else 1 end")
            ->orderBy('name')
            ->get();

        return VAPFileResource::collection($files);
    }

    public function show(Request $request, VAPFile $file)
    {
        $this->authorizeRead($request, $file);

        return new VAPFileResource($file->load([
            'versions.creator',
            'permissions.user',
            'shares.sharedWithUser',
            'tags',
            'creator',
            'owner',
            'approver',
            'supersededBy',
        ]));
    }

    public function upload(Request $request)
    {
        abort_if($request->session()->has('impersonate'), 403);
        $labId = $this->laboratory->activeLabId();
        $validated = $request->validate([
            'file' => 'required|file',
            'parent_id' => 'nullable|exists:v_files,id',
            'override' => 'nullable|boolean',
            ...DocumentQualityRequest::draftRules(),
            ...$this->revisionGuard(),
            ...$this->documentMetadataRules(),
        ]);

        if (isset($validated['origin'])) {
            if ($request->boolean('override') || ! $request->filled(['context_lab_id', 'document_number', 'document_type'])) {
                throw ValidationException::withMessages(['origin' => 'Identifique o novo documento com número e tipo antes de o associar.']);
            }
            $validated['is_controlled'] = $validated['requires_review'] = true;
        }

        $parentId = $validated['parent_id'] ?? null;
        $parent = $parentId ? VAPFile::query()->findOrFail($parentId) : null;
        if ($parent) {
            $this->authorizeWrite($request, $parent);
            if ($parent->type !== 'folder') {
                throw ValidationException::withMessages(['parent_id' => 'O destino deve ser uma pasta.']);
            }
        }

        $uploadedFile = $request->file('file');
        $fileName = $uploadedFile->getClientOriginalName();
        $existingFile = VAPFile::query()
            ->where('lab_id', $labId)
            ->where('parent_id', $parentId)
            ->where('name', $fileName)
            ->first();

        if ($existingFile) {
            $this->authorizeWrite($request, $existingFile);
            if ($existingFile->archived) {
                throw ValidationException::withMessages(['file' => 'Já existe um documento com este nome no arquivo. Reponha-o ou mude o nome do ficheiro.']);
            }
        }

        if ($existingFile && ! $request->boolean('override')) {
            $this->refuseForPage($request, 'file', 'Já existe um documento com esse nome nesta pasta. Abra-o para preparar uma nova revisão ou escolha outro título.');

            return response()->json([
                'message' => trans('gestlab.general.labels.vap_filemanager.notifications.error_file_already_exists'),
                'existing_file' => new VAPFileResource($existingFile->load(['versions.creator', 'permissions.user'])),
            ], 409);
        }

        if (isset($validated['document_number'])) {
            $this->checkNumber($labId, $parentId, $validated['document_number'], $existingFile?->id);
        }
        $storagePath = $this->storeUploadedFile($uploadedFile, $fileName);
        $checksum = hash_file('sha256', $uploadedFile->getRealPath());
        $changeReason = $validated['change_reason'] ?? ($existingFile ? 'Conteúdo actualizado' : 'Primeira emissão');

        if ($existingFile) {
            $this->addRevision($existingFile, $uploadedFile, $storagePath, $checksum, $changeReason, $validated, $request->user());

            return new VAPFileResource($existingFile->fresh([
                'versions.creator', 'permissions.user', 'shares.sharedWithUser', 'tags', 'creator', 'owner', 'approver',
            ]));
        }

        try {
            $file = DB::transaction(function () use ($fileName, $uploadedFile, $parent, $parentId, $storagePath, $checksum, $validated, $request, $changeReason, $labId) {
                $file = VAPFile::create(array_merge(
                    $this->buildMetadataPayload($validated, $request),
                    [
                        'lab_id' => $labId,
                        'name' => $fileName,
                        'type' => 'file',
                        'size' => $uploadedFile->getSize(),
                        'parent_id' => $parentId,
                        'mime_type' => $uploadedFile->getMimeType(),
                        'content' => $storagePath,
                        'modified_at' => now(),
                        'created_by' => $request->user()->id,
                        'revision_code' => 'R01',
                    ]
                ));

                VAPFileVersion::create([
                    'file_id' => $file->id,
                    'revision_code' => 'R01',
                    'content' => $storagePath,
                    'mime_type' => $uploadedFile->getMimeType(),
                    'size' => $uploadedFile->getSize(),
                    'checksum' => $checksum,
                    'created_by' => $request->user()->id,
                    'comment' => 'Versão inicial',
                    'change_reason' => $changeReason,
                ]);

                $this->grantInitialAccess($file, $parent, $request->user());

                $this->logDocumentEvent($file, 'created', 'Documento controlado criado.', [
                    'revision_code' => 'R01',
                    'checksum' => $checksum,
                    'change_reason' => $changeReason,
                ]);

                if (isset($validated['origin'])) {
                    app(DocumentQualityLinks::class)->openDraft($request->user(), $file, $validated['origin']);
                }

                return $file;
            });
        } catch (Throwable $exception) {
            Storage::delete($storagePath);
            throw $exception;
        }

        if ($request->header('X-Inertia')) {
            return to_route('file-manager.show', $file)->with('success', 'Rascunho guardado.');
        }

        return new VAPFileResource($file->load([
            'versions.creator',
            'permissions.user',
            'shares.sharedWithUser',
            'tags',
            'creator',
            'owner',
            'approver',
        ]));
    }

    public function uploadFolder(Request $request)
    {
        $labId = $this->laboratory->activeLabId();
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'parent_id' => 'nullable|exists:v_files,id',
            ...$this->documentMetadataRules(),
        ]);

        $parentId = $validated['parent_id'] ?? null;
        $parent = $parentId ? VAPFile::query()->findOrFail($parentId) : null;
        if ($parent) {
            $this->authorizeWrite($request, $parent);
            if ($parent->type !== 'folder') {
                throw ValidationException::withMessages(['parent_id' => 'O destino deve ser uma pasta.']);
            }
        }

        $existingFolder = VAPFile::query()
            ->where('lab_id', $labId)
            ->where('parent_id', $parentId)
            ->where('name', $validated['name'])
            ->where('type', 'folder')
            ->first();

        if ($existingFolder) {
            $this->refuseForPage($request, 'name', trans('gestlab.general.labels.vap_filemanager.notifications.error_folder_already_exists'));

            return response()->json([
                'message' => trans('gestlab.general.labels.vap_filemanager.notifications.error_folder_already_exists'),
                'existing_folder' => new VAPFileResource($existingFolder),
            ], 409);
        }

        $folder = DB::transaction(function () use ($validated, $request, $labId, $parent, $parentId) {
            $folder = VAPFile::create(array_merge(
                $this->buildMetadataPayload($validated, $request),
                [
                    'lab_id' => $labId,
                    'name' => $validated['name'],
                    'type' => 'folder',
                    'parent_id' => $parentId,
                    'modified_at' => now(),
                    'created_by' => $request->user()->id,
                    'status' => 'effective',
                ]
            ));

            $this->grantInitialAccess($folder, $parent, $request->user());

            $this->logDocumentEvent($folder, 'created', 'Pasta documental criada.', [
                'type' => 'folder',
            ]);

            return $folder;
        });

        return $this->respond($request, $folder->load(['permissions.user', 'creator', 'owner']), 'Pasta criada.');
    }

    /** A new revision of one document, whatever the name of the file that carries it. */
    public function revise(Request $request, VAPFile $file)
    {
        $this->authorizeWrite($request, $file);
        abort_unless($file->type === 'file' && ! $file->archived, 422);
        $validated = $request->validate(['file' => 'required|file', 'change_reason' => 'required|string|max:1000', ...$this->revisionGuard()]);
        $uploadedFile = $request->file('file');
        $checksum = hash_file('sha256', $uploadedFile->getRealPath());
        if ($file->versions()->where('revision_code', $file->revision_code)->value('checksum') === $checksum) {
            throw ValidationException::withMessages(['file' => 'Este ficheiro é igual à revisão actual.']);
        }

        $this->addRevision($file, $uploadedFile, $this->storeUploadedFile($uploadedFile, $uploadedFile->getClientOriginalName()), $checksum, $validated['change_reason'], $validated, $request->user());

        return $this->respond($request, $file->fresh(['versions.creator', 'permissions.user', 'creator', 'owner']), "Revisão {$file->revision_code} carregada como rascunho.");
    }

    public function rename(Request $request, VAPFile $file)
    {
        $this->authorizeWrite($request, $file);

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'change_reason' => 'nullable|string|max:1000',
            ...$this->revisionGuard(),
        ]);

        $exists = VAPFile::query()
            ->where('lab_id', $file->lab_id)
            ->where('parent_id', $file->parent_id)
            ->where('name', $validated['name'])
            ->where('id', '!=', $file->id)
            ->exists();

        if ($exists) {
            $this->refuseForPage($request, 'name', trans('gestlab.general.labels.vap_filemanager.notifications.error_file_or_folder_already_exists_in_this_location'));

            return response()->json([
                'message' => trans('gestlab.general.labels.vap_filemanager.notifications.error_file_or_folder_already_exists_in_this_location'),
            ], 409);
        }

        DB::transaction(function () use ($validated, $request, $file): void {
            if ($file->type === 'file') {
                $this->lockDraft($file, $request->user(), $validated);
                if ($file->requires_review && $file->state() !== 'draft') {
                    throw ValidationException::withMessages(['name' => 'Crie um rascunho para mudar o nome desta revisão.']);
                }
            }
            $file->update([
                'name' => $validated['name'],
                'modified_at' => now(),
                'change_reason' => $validated['change_reason'] ?? 'Documento renomeado',
            ]);
        });

        $this->logDocumentEvent($file, 'renamed', 'Documento renomeado.', [
            'new_name' => $validated['name'],
            'change_reason' => $validated['change_reason'] ?? null,
        ]);

        return $this->respond($request, $file->fresh(['permissions.user', 'creator', 'owner']), 'Nome alterado.');
    }

    public function move(Request $request, VAPFile $file)
    {
        $this->authorizeWrite($request, $file);

        $validated = $request->validate([
            'parent_id' => 'nullable|exists:v_files,id',
            'change_reason' => 'nullable|string|max:1000',
        ]);

        $newParentId = $validated['parent_id'] ?? null;

        if ($newParentId) {
            $targetFolder = VAPFile::query()->findOrFail($newParentId);
            $this->authorizeWrite($request, $targetFolder);

            if ($targetFolder->type !== 'folder') {
                return response()->json([
                    'message' => trans('gestlab.general.labels.vap_filemanager.notifications.error_target_location_not_folder'),
                ], 400);
            }

            if ($file->type === 'folder') {
                $ancestor = $targetFolder;
                $visited = [];

                while ($ancestor) {
                    if ($ancestor->is($file) || isset($visited[$ancestor->id])) {
                        throw ValidationException::withMessages(['parent_id' => 'Uma pasta não pode ser movida para dentro de si própria.']);
                    }

                    $visited[$ancestor->id] = true;
                    $ancestor = $ancestor->parent_id
                        ? VAPFile::query()->where('lab_id', $file->lab_id)->findOrFail($ancestor->parent_id)
                        : null;
                }
            }
        }

        $exists = VAPFile::query()
            ->where('lab_id', $file->lab_id)
            ->where('parent_id', $newParentId)
            ->where('name', $file->name)
            ->where('id', '!=', $file->id)
            ->exists();

        if ($exists) {
            $this->refuseForPage($request, 'parent_id', trans('gestlab.general.labels.vap_filemanager.notifications.error_file_or_folder_already_exists_in_this_location'));

            return response()->json([
                'message' => trans('gestlab.general.labels.vap_filemanager.notifications.error_file_or_folder_already_exists_in_this_location'),
            ], 409);
        }

        if ($file->document_number) {
            $this->checkNumber($file->lab_id, $newParentId, $file->document_number, $file->id);
        }
        $file->update([
            'parent_id' => $newParentId,
            'modified_at' => now(),
            'change_reason' => $validated['change_reason'] ?? 'Documento movido',
        ]);

        $this->logDocumentEvent($file, 'moved', 'Documento movido.', [
            'new_parent_id' => $newParentId,
            'change_reason' => $validated['change_reason'] ?? null,
        ]);

        return $this->respond($request, $file->fresh(['permissions.user', 'creator', 'owner']), 'Documento movido.');
    }

    public function archive(Request $request, VAPFile $file)
    {
        $this->authorizeWrite($request, $file);

        $guard = $request->validate($this->revisionGuard());
        DB::transaction(function () use ($file, $request, $guard): void {
            $ids = $this->withContents($file);
            $records = VAPFile::query()->with(['versions', 'permissions'])->where('lab_id', $file->lab_id)->whereKey($ids)->where('archived', false)->orderBy('id')->lockForUpdate()->get();
            if ($records->contains(fn (VAPFile $record): bool => in_array($record->state(), ['approved', 'in_review'], true))
                || DB::table('v_file_quality_links')->whereIn('file_id', $ids)->whereIn('purpose', DocumentQualityLinks::REQUESTS)->whereNull('outcome')->exists()) {
                throw ValidationException::withMessages(['file' => 'Conclua os pedidos e as revisões em curso antes de arquivar.']);
            }
            $this->assertRevision($records->firstWhere('id', $file->id) ?? $file, $guard);
            $records->each(function (VAPFile $record) use ($request): void {
                $this->authorizeWrite($request, $record);
                if ($record->requires_review && $record->versionInForce()) {
                    $this->authorizeApprove($request, $record);
                }
                ControlDocumentRevision::cancelTasks($record, 'Documento arquivado.');
            });
            VAPFile::query()->whereKey($records->modelKeys())->update(['archived' => true, 'archived_at' => now(),
                'status' => 'archived', 'control_revision' => DB::raw('control_revision + 1')]);
        });
        $file->refresh();

        $this->logDocumentEvent($file, 'archived', 'Documento arquivado.');

        return $this->respond($request, $file->fresh(['permissions.user', 'creator', 'owner', 'approver']), $file->type === 'folder' ? 'Pasta arquivada com o que tinha dentro.' : 'Documento arquivado.');
    }

    public function restore(Request $request, VAPFile $file)
    {
        $this->authorizeWrite($request, $file);

        // Each document returns to where it was, not to the state of the folder that holds it.
        // The moment is the application's, which is how the dates were written, not the database clock's.
        $now = now()->toDateTimeString();
        $guard = $request->validate($this->revisionGuard());
        DB::transaction(function () use ($file, $request, $guard, $now): void {
            $records = VAPFile::query()->with(['versions', 'permissions'])->where('lab_id', $file->lab_id)
                ->whereKey($this->withContents($file))->where('archived', true)->orderBy('id')->lockForUpdate()->get();
            $this->assertRevision($records->firstWhere('id', $file->id) ?? $file, $guard);
            foreach ($records as $record) {
                $this->authorizeWrite($request, $record);
                if ($record->requires_review && $record->versions->whereNotNull('approved_at')->isNotEmpty()) {
                    $this->authorizeApprove($request, $record);
                }
            }
            VAPFile::query()->whereKey($records->modelKeys())->update([
                'archived' => false, 'archived_at' => null, 'control_revision' => DB::raw('control_revision + 1'),
                'status' => DB::raw("CASE WHEN obsolete_at IS NOT NULL THEN 'obsolete' WHEN type = 'folder' OR (approved_at IS NOT NULL AND effective_at <= '{$now}') THEN 'effective' WHEN approved_at IS NOT NULL THEN 'approved' ELSE 'draft' END"),
            ]);
        });
        $file->refresh();
        if ($file->parent_id && VAPFile::query()->whereKey($file->parent_id)->where('archived', true)->exists()) {
            $file->update(['parent_id' => null]);
        }

        $this->logDocumentEvent($file, 'restored', 'Documento restaurado do arquivo.');

        return $this->respond($request, $file->fresh(['permissions.user', 'creator', 'owner', 'approver']), 'Reposto na biblioteca.');
    }

    public function destroy(Request $request, VAPFile $file)
    {
        $this->authorizeApprove($request, $file);

        // Deleting a folder never deletes what is inside it: each document is
        // deleted, or moved, on its own, so each leaves its own record.
        if ($file->type === 'folder' && VAPFile::withoutGlobalScopes()->where('parent_id', $file->id)->exists()) {
            $this->refuseForPage($request, 'file', 'A pasta ainda tem documentos ou pastas, incluindo os arquivados. Mova-os ou elimine-os primeiro.');

            return response()->json([
                'message' => 'A pasta ainda tem documentos ou pastas, incluindo os arquivados. Mova-os ou elimine-os primeiro.',
            ], 422);
        }
        if ($file->retainedUntil()?->isFuture()) {
            throw ValidationException::withMessages(['file' => 'Este documento tem de ser conservado até '.$file->retainedUntil()->format('d/m/Y').'.']);
        }

        $guard = $request->validate($this->revisionGuard());
        $paths = DB::transaction(function () use ($file, $request, $guard): array {
            $current = VAPFile::query()->where('lab_id', $file->lab_id)->lockForUpdate()->findOrFail($file->id);
            $this->authorizeApprove($request, $current);
            if ($current->retainedUntil()?->isFuture() || VAPFile::query()->whereKey($current->id)->preservingEvidence()->exists()) {
                throw ValidationException::withMessages(['file' => 'O documento conserva pareceres, aprovações, distribuições ou registos da qualidade. Mantenha-o no arquivo.']);
            }
            $this->assertRevision($current, $guard);
            $paths = $current->versions()->pluck('content')->push($current->content)->filter()->unique()->values()->all();
            $this->logDocumentEvent($current, 'deleted', 'Documento eliminado permanentemente.');
            abort_unless($current->delete(), 409);

            return $paths;
        });
        if ($paths) {
            Storage::delete($paths);
        }

        if ($request->header('X-Inertia')) {
            return redirect()->route('file-manager', array_filter(['folder' => $file->parent_id]))->with('success', 'Eliminado em definitivo.');
        }

        return response()->json([
            'message' => trans('gestlab.general.labels.vap_filemanager.notifications.file_deleted'),
        ]);
    }

    public function share(Request $request, VAPFile $file, NotificationTemplateService $templates)
    {
        $this->authorizeApprove($request, $file);

        $validated = $request->validate([
            'user_id' => 'required|exists:users,id',
            'access_level' => 'required|in:read,write,admin',
        ]);

        $recipient = User::query()->findOrFail($validated['user_id']);
        if (! $recipient->is_active || ! $recipient->hasVerifiedEmail()
            || ! DB::table('lab_user')->where('lab_id', $file->lab_id)->where('user_id', $recipient->id)->exists()) {
            throw ValidationException::withMessages(['user_id' => 'O destinatário deve pertencer directamente ao laboratório deste documento.']);
        }

        DB::transaction(function () use ($file, $validated) {
            VAPFilePermission::query()->updateOrCreate(
                ['file_id' => $file->id, 'user_id' => $validated['user_id']],
                ['access_level' => $validated['access_level']]
            );

            VAPFileShare::query()->firstOrCreate([
                'file_id' => $file->id,
                'shared_with' => $validated['user_id'],
            ]);
        });

        $this->logDocumentEvent($file, 'shared', 'Permissão documental actualizada.', [
            'shared_with' => $validated['user_id'],
            'access_level' => $validated['access_level'],
        ]);

        if (! $recipient->is($request->user())) {
            $templates->notify([$recipient], 'documents.controlled_file.shared', [
                'lab_id' => $file->lab_id,
                'actor_name' => $request->user()->name,
                'access_level' => $validated['access_level'],
                'document_label' => $file->name,
                'document_url' => route('file-manager.show', $file),
            ]);
        }

        return $this->respond($request, $file->fresh(['permissions.user', 'shares.sharedWithUser', 'creator', 'owner']), 'Acesso concedido.');
    }

    public function revokeAccess(Request $request, VAPFile $file, User $user)
    {
        $this->authorizeApprove($request, $file);
        abort_if($user->is($request->user()) || (int) $file->created_by === $user->id, 422);

        DB::transaction(function () use ($file, $user): void {
            VAPFilePermission::query()->where('file_id', $file->id)->where('user_id', $user->id)->delete();
            VAPFileShare::query()->where('file_id', $file->id)->where('shared_with', $user->id)->delete();
            $this->logDocumentEvent($file, 'access_revoked', 'Acesso ao documento retirado.', ['user_id' => $user->id]);
        });

        return $this->respond($request, $file->fresh(['permissions.user', 'creator', 'owner']), 'Acesso retirado.');
    }

    public function versions(Request $request, VAPFile $file)
    {
        $this->authorizeRead($request, $file);

        return VAPFileVersionResource::collection($file->versions()->with('creator')->latest()->get());
    }

    public function compareVersions(Request $request, VAPFile $file, string $older, string $newer)
    {
        $this->authorizeOwnedLaboratory($file);
        abort_unless($file->canBeReadBy($request->user()) || $file->reviewing($request->user()), 403);
        abort_unless($file->type === 'file', 404);

        $versions = $file->versions()->whereKey([$older, $newer])->get()->keyBy('id');
        abort_unless($older !== $newer && $versions->has($older) && $versions->has($newer), 404);

        abort_unless($versions->every(fn (VAPFileVersion $v): bool => $file->allowsRevision($request->user(), $v)), 403);
        $readText = function (VAPFileVersion $version): string {
            $mimeType = (string) $version->mime_type;
            abort_unless(str_starts_with($mimeType, 'text/') || in_array($mimeType, ['application/json', 'application/xml', 'application/javascript'], true), 415);
            abort_unless($version->content && Storage::exists($version->content), 404);
            abort_if((int) $version->size > 1048576 || Storage::size($version->content) > 1048576, 413);

            $content = Storage::get($version->content);
            abort_unless(mb_check_encoding($content, 'UTF-8'), 422);

            return $content;
        };

        return response()->json([
            'older' => [
                'id' => $older,
                'revision_code' => $versions[$older]->revision_code,
                'text' => $readText($versions[$older]),
            ],
            'newer' => [
                'id' => $newer,
                'revision_code' => $versions[$newer]->revision_code,
                'text' => $readText($versions[$newer]),
            ],
        ])->header('Cache-Control', 'private, no-store');
    }

    public function restoreVersion(Request $request, VAPFile $file, string $version)
    {
        $this->authorizeWrite($request, $file);

        $guard = $request->validate([...$this->revisionGuard(), 'change_reason' => ['sometimes', 'required', 'string', 'max:1000']]);
        $restoredVersion = $file->versions()->with('creator')->findOrFail($version);
        if (! $restoredVersion->intact()) {
            throw ValidationException::withMessages(['file' => 'Não foi possível verificar a cópia a repor.']);
        }

        DB::transaction(function () use ($file, $restoredVersion, $request, $guard) {
            $this->lockDraft($file, $request->user(), $guard);
            ControlDocumentRevision::cancelTasks($file, 'Revisão reposta a partir do histórico.');
            $revisionCode = $this->nextRevisionCode($file);

            VAPFileVersion::create([
                'file_id' => $file->id,
                'revision_code' => $revisionCode,
                'content' => $restoredVersion->content,
                'mime_type' => $restoredVersion->mime_type,
                'size' => $restoredVersion->size,
                'checksum' => $restoredVersion->checksum,
                'created_by' => $request->user()->id,
                'comment' => 'Versão restaurada a partir da revisão '.$restoredVersion->revision_code,
                'change_reason' => $request->input('change_reason', 'Versão restaurada para uso controlado'),
            ]);

            $file->update([
                'content' => $restoredVersion->content,
                'mime_type' => $restoredVersion->mime_type,
                'size' => $restoredVersion->size,
                'modified_at' => now(),
                'revision_code' => $revisionCode,
                'change_reason' => $request->input('change_reason', 'Versão restaurada para uso controlado'),
                // Like any new revision, a restored one is a draft until it is approved again.
                'status' => 'draft',
                'effective_at' => null,
                'approved_at' => null,
                'approved_by' => null,
            ]);
        });

        $this->logDocumentEvent($file, 'version_restored', 'Versão documental restaurada.', [
            'restored_from' => $restoredVersion->revision_code,
        ]);

        return $this->respond($request, $file->fresh(['versions.creator', 'permissions.user', 'creator', 'owner']), "Revisão {$restoredVersion->revision_code} reposta como {$file->revision_code}, em rascunho.");
    }

    public function download(Request $request, VAPFile $file)
    {
        $this->authorizeOwnedLaboratory($file);
        $reader = $request->user();
        abort_unless($file->canBeConsultedBy($reader), 403);
        abort_unless($file->type === 'file', 404);
        $request->validate(['version' => ['nullable', 'uuid']]);
        $version = $request->filled('version') ? $file->versions()->findOrFail($request->query('version'))
            : ($file->versionInForce() ?? $file->workingVersion());
        abort_unless($file->allowsRevision($reader, $version), 403);
        abort_unless($version->content && Storage::exists($version->content), 404);
        abort_unless($version->intact(), 409);
        $file->recordControl('downloaded', 'Documento descarregado.', ['revision_code' => $version->revision_code]);

        return Storage::download($version->content, $version->issue['name'] ?? $file->name, ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function updateMetadata(Request $request, VAPFile $file)
    {
        $this->authorizeWrite($request, $file);

        $validated = $request->validate([...$this->documentMetadataRules(), ...$this->revisionGuard()]);
        DB::transaction(function () use ($validated, $request, $file): void {
            if ($file->type === 'file') {
                $this->lockDraft($file, $request->user(), $validated);
            }
            $validated = Arr::except($validated, ['context_lab_id', 'version_id', 'control_revision']);
            if ($file->versionInForce()) {
                unset($validated['review_due_at']);
                if ($file->requires_review && $file->state() === 'effective') {
                    foreach (['document_number', 'document_type', 'category', 'confidentiality_level', 'is_controlled', 'requires_periodic_review'] as $field) {
                        if (array_key_exists($field, $validated) && $file->getAttribute($field) != $validated[$field]) {
                            throw ValidationException::withMessages(['file' => 'Crie um rascunho para mudar a identificação ou o controlo da revisão em vigor.']);
                        }
                    }
                }
            }
            if (isset($validated['document_number']) && $validated['document_number'] !== $file->document_number) {
                $this->checkNumber($file->lab_id, $file->parent_id, $validated['document_number'], $file->id);
            }
            if (array_key_exists('requires_review', $validated) && (bool) $validated['requires_review'] !== $file->requires_review) {
                $this->authorizeApprove($request, $file);
                if ($file->requires_review || $file->status === 'in_review') {
                    throw ValidationException::withMessages(['requires_review' => 'Não pode retirar a revisão independente de um documento controlado.']);
                }
            }
            if (array_key_exists('lab_access', $validated) && (bool) $validated['lab_access'] !== $file->lab_access) {
                $this->authorizeApprove($request, $file);
            }

            // Only what was sent changes; the state of a document moves through review and approval.
            $file->update([...Arr::except($validated, ['effective_at', 'change_reason']), 'modified_at' => now()]);

            $this->logDocumentEvent($file, 'metadata_updated', 'Metadados documentais actualizados.', [
                'change_reason' => $validated['change_reason'] ?? null,
            ]);

        });

        return $this->respond($request, $file->fresh([
            'versions.creator',
            'permissions.user',
            'shares.sharedWithUser',
            'tags',
            'creator',
            'owner',
            'approver',
        ]), 'Dados do documento guardados.');
    }

    public function control(ControlDocumentRevisionRequest $request, VAPFile $file, ControlDocumentRevision $action): VAPFileResource|RedirectResponse|JsonResponse
    {
        [$current, $message] = $action->execute($request, $file);
        if ($request->header('X-Inertia')) {
            if (! $current->canBeConsultedBy($request->user())) {
                return to_route('file-manager', ['state' => 'mine'])->with('success', $message);
            }
            if (in_array($request->route()->getName(), ['files.opinion', 'files.send-back'], true)
                && ! $current->canBeReadBy($request->user())) {
                return to_route('file-manager.show', $current)->with('success', $message);
            }

            return back()->with('success', $message);
        }

        return $current->canBeReadBy($request->user())
            ? new VAPFileResource($current->load(['permissions.user', 'creator', 'owner', 'approver']))
            : response()->json(['message' => $message]);
    }

    public function markObsolete(Request $request, VAPFile $file)
    {
        $this->authorizeApprove($request, $file);

        $validated = $request->validate([
            ...$this->revisionGuard(),
            'superseded_by' => ['nullable', 'uuid', Rule::exists('v_files', 'id')->where('lab_id', $file->lab_id)],
            'change_reason' => 'required|string|max:1000',
        ]);

        if (! empty($validated['superseded_by']) && $validated['superseded_by'] === $file->id) {
            $this->refuseForPage($request, 'superseded_by', 'Um documento não pode substituir a si mesmo.');

            return response()->json([
                'message' => 'Um documento não pode substituir a si mesmo.',
            ], 422);
        }

        DB::transaction(function () use ($request, $file, $validated): void {
            $replacementId = $validated['superseded_by'] ?? null;
            $files = VAPFile::query()->where('lab_id', $file->lab_id)->whereKey(array_filter([$file->id, $replacementId]))
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $current = $files->get($file->id) ?? abort(404);
            $this->authorizeApprove($request, $current);
            $this->assertRevision($current, $validated);
            if ($replacementId) {
                $replacement = $files->get($replacementId) ?? abort(404);
                abort_unless($replacement->canBeConsultedBy($request->user()), 403);
                if ($replacement->type !== 'file' || ! $replacement->versionInForce()) {
                    throw ValidationException::withMessages(['superseded_by' => 'O documento substituto tem de estar em vigor.']);
                }
            }
            if ($current->archived || $current->obsolete_at || $current->type !== 'file'
                || in_array($current->state(), ['approved', 'in_review'], true)
                || ($current->requires_review && $current->state() !== 'effective')
                || DB::table('v_file_quality_links')->where('file_id', $current->id)->whereIn('purpose', DocumentQualityLinks::REQUESTS)->whereNull('outcome')->exists()) {
                throw ValidationException::withMessages(['change_reason' => 'Conclua os pedidos e a revisão pendente antes de retirar o documento.']);
            }
            $current->update([
                'status' => 'obsolete', 'obsolete_at' => now(), 'superseded_by' => $replacementId,
                'change_reason' => $validated['change_reason'], 'modified_at' => now(),
            ]);
            $this->logDocumentEvent($current, 'obsolete', 'Documento marcado como obsoleto.', [
                'superseded_by' => $replacementId, 'change_reason' => $validated['change_reason'],
            ]);
        });

        return $this->respond($request, $file->fresh(['permissions.user', 'creator', 'owner', 'approver', 'supersededBy']), 'Documento obsoleto: deixou de poder ser usado.');
    }

    public function search(Request $request)
    {
        $this->laboratory->activeLabId();
        $validated = $request->validate([
            'query' => 'nullable|string|max:255',
        ]);

        $query = trim((string) ($validated['query'] ?? ''));

        if ($query === '') {
            return response()->json([]);
        }

        $files = VAPFile::query()
            ->where(function ($builder) use ($query) {
                $builder->whereLike('name', '%'.$query.'%')
                    ->orWhereLike('document_number', '%'.$query.'%')
                    ->orWhereLike('category', '%'.$query.'%')
                    ->orWhereLike('document_type', '%'.$query.'%')
                    ->orWhereHas('tags', function ($tagQuery) use ($query) {
                        $tagQuery->whereLike('name', '%'.$query.'%');
                    });
            })
            ->tap(fn ($builder) => $this->scopeAccessibleFiles($builder, $request->user()))
            ->where('archived', false)
            ->with(['permissions.user', 'tags', 'creator', 'owner', 'approver'])
            ->orderByRaw('CASE 
                WHEN name = ? THEN 1
                WHEN document_number = ? THEN 2
                WHEN name LIKE ? THEN 3
                ELSE 4
            END', [$query, $query, $query.'%'])
            ->orderBy('modified_at', 'desc')
            ->get();

        return response()->json(VAPFileResource::collection($files)->resolve());
    }

    public function getBreadcrumbs(Request $request, $folderId = null)
    {
        $this->laboratory->activeLabId();
        $breadcrumbs = [];
        $currentId = $folderId;

        while ($currentId) {
            $folder = VAPFile::query()->find($currentId);
            if (! $folder) {
                break;
            }

            $this->authorizeRead($request, $folder);

            array_unshift($breadcrumbs, [
                'id' => $folder->id,
                'name' => $folder->name,
            ]);

            $currentId = $folder->parent_id;
        }

        return response()->json($breadcrumbs);
    }

    public function getFolders(Request $request)
    {
        $query = VAPFile::query()->where('type', 'folder');
        $this->scopeAccessibleFiles($query, $request->user());

        if ($request->filled('q')) {
            $query->whereLike('name', '%'.$request->q.'%');
        }

        return response()->json($query->orderBy('name')->get(['id', 'name', 'parent_id', 'type']));
    }

    /** A page that made the change goes back to itself; anything else gets the document. */
    private function respond(Request $request, VAPFile $file, string $message): VAPFileResource|RedirectResponse
    {
        return $request->header('X-Inertia') ? back()->with('success', $message) : new VAPFileResource($file);
    }

    private function refuseForPage(Request $request, string $field, string $message): void
    {
        if ($request->header('X-Inertia')) {
            throw ValidationException::withMessages([$field => $message]);
        }
    }

    /** @param array<string, mixed> $validated */
    private function addRevision(VAPFile $file, UploadedFile $upload, string $path, string $checksum, string $reason, array $validated, User $author): void
    {
        try {
            DB::transaction(function () use ($file, $upload, $path, $checksum, $reason, $validated, $author): void {
                $this->lockDraft($file, $author, $validated);
                if ($file->requires_review && $file->workingVersion()->checksum === $checksum) {
                    throw ValidationException::withMessages(['file' => 'Este ficheiro é igual à revisão actual.']);
                }
                $contents = ['content' => $path, 'mime_type' => $upload->getMimeType(), 'size' => $upload->getSize(), 'revision_code' => $this->nextRevisionCode($file), 'change_reason' => $reason];
                $file->versions()->create($contents + ['checksum' => $checksum, 'created_by' => $author->id, 'comment' => 'Ficheiro actualizado']);
                // A document keeps its name; only the kind of file may change with the revision.
                $extension = pathinfo($upload->getClientOriginalName(), PATHINFO_EXTENSION);
                $file->update([
                    ...$this->revisionMetadataPayload($validated), ...$contents, 'modified_at' => now(),
                    'name' => $extension !== '' && strcasecmp(pathinfo($file->name, PATHINFO_EXTENSION), $extension) !== 0
                        ? pathinfo($file->name, PATHINFO_FILENAME).'.'.$extension : $file->name,
                ]);
                ControlDocumentRevision::cancelTasks($file, 'Nova revisão carregada.');

                $this->logDocumentEvent($file, 'updated', 'Documento actualizado com nova revisão.', [
                    'revision_code' => $contents['revision_code'], 'checksum' => $checksum, 'change_reason' => $reason,
                ]);
            });
        } catch (Throwable $exception) {
            Storage::delete($path);
            throw $exception;
        }
    }

    /** Whoever works in a folder goes on seeing what others put there. */
    private function grantInitialAccess(VAPFile $file, ?VAPFile $folder, User $creator): void
    {
        $access = ($folder?->permissions()->pluck('access_level', 'user_id') ?? collect())->put($creator->id, 'admin');
        $access->each(fn (string $level, int $userId) => $file->permissions()->create(['user_id' => $userId, 'access_level' => $level]));
        if ($folder?->lab_access) {
            $file->update(['lab_access' => true]);
        }
    }

    /** @return array<int, string> The record and, for a folder, everything below it. */
    private function withContents(VAPFile $file): array
    {
        $found = [$file->id];
        for ($level = [$file->id]; $level !== [];) {
            $level = VAPFile::query()->where('lab_id', $file->lab_id)->whereIn('parent_id', $level)->whereNotIn('id', $found)->pluck('id')->all();
            $found = [...$found, ...$level];
        }

        return $found;
    }

    private function authorizeRead(Request $request, VAPFile $file): void
    {
        $this->authorizeOwnedLaboratory($file);
        abort_unless($file->canBeReadBy($request->user()), 403);
    }

    private function authorizeWrite(Request $request, VAPFile $file): void
    {
        abort_if($request->session()->has('impersonate'), 403);
        $this->authorizeOwnedLaboratory($file);
        abort_unless($file->canBeWrittenBy($request->user()), 403);
    }

    private function authorizeApprove(Request $request, VAPFile $file): void
    {
        abort_if($request->session()->has('impersonate'), 403);
        $this->authorizeOwnedLaboratory($file);
        abort_unless($file->canBeApprovedBy($request->user()), 403);
    }

    private function authorizeOwnedLaboratory(VAPFile $file): void
    {
        abort_unless((int) $file->lab_id === $this->laboratory->activeLabId(), 404);
    }

    private function scopeAccessibleFiles($query, $user): void
    {
        $query->where('lab_id', $this->laboratory->activeLabId());

        if (! $user) {
            $query->whereRaw('1 = 0');

            return;
        }

        if (method_exists($user, 'hasRole') && $user->hasRole('admin')) {
            return;
        }

        $query->where(function ($scopedQuery) use ($user) {
            $scopedQuery->where('created_by', $user->id)
                ->orWhereHas('permissions', function ($permissionQuery) use ($user) {
                    $permissionQuery->where('user_id', $user->id);
                });
        });
    }

    /**
     * What a new revision changes on its document. The document keeps its
     * number, type and the rest of its control data unless the upload states
     * them again. The revision itself is a draft: not yet effective, and
     * without the approval given to the revision before it.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function revisionMetadataPayload(array $validated): array
    {
        $stated = array_intersect_key($validated, array_flip([
            'document_number', 'document_type', 'category', 'confidentiality_level', 'is_controlled',
            'requires_periodic_review', 'retention_period_days', 'review_due_at', 'owner_id', 'meta',
        ]));

        return array_merge($stated, [
            'status' => 'draft',
            'effective_at' => null,
            'obsolete_at' => null,
            'superseded_by' => null,
            'approved_at' => null,
            'approved_by' => null,
            'change_reason' => $validated['change_reason'] ?? null,
        ]);
    }

    private function buildMetadataPayload(array $validated, Request $request): array
    {
        return [
            'document_number' => $validated['document_number'] ?? null,
            'document_type' => $validated['document_type'] ?? null,
            'category' => $validated['category'] ?? null,
            'status' => 'draft',
            'confidentiality_level' => $validated['confidentiality_level'] ?? 'internal',
            'requires_review' => $validated['requires_review'] ?? false,
            'is_controlled' => $validated['is_controlled'] ?? true,
            'requires_periodic_review' => $validated['requires_periodic_review'] ?? true,
            'retention_period_days' => $validated['retention_period_days'] ?? null,
            'review_due_at' => $validated['review_due_at'] ?? null,
            'lab_access' => $validated['lab_access'] ?? false,
            'requires_acknowledgement' => $validated['requires_acknowledgement'] ?? false,
            'review_interval_months' => $validated['review_interval_months'] ?? null,
            'owner_id' => $validated['owner_id'] ?? $request->user()?->id,
            'change_reason' => $validated['change_reason'] ?? null,
            'meta' => $validated['meta'] ?? [],
        ];
    }

    /** @return array<string, mixed> */
    private function documentMetadataRules(): array
    {
        return [
            'document_number' => 'nullable|string|max:255',
            'document_type' => 'nullable|string|max:255',
            'category' => 'nullable|string|max:255',
            'confidentiality_level' => 'nullable|in:public,internal,confidential,restricted',
            'is_controlled' => 'nullable|boolean',
            'requires_review' => 'sometimes|boolean',
            'requires_periodic_review' => 'nullable|boolean',
            'retention_period_days' => 'nullable|integer|min:1|max:3650',
            'effective_at' => 'nullable|date',
            'review_due_at' => 'nullable|date|after_or_equal:effective_at',
            'owner_id' => [
                'nullable',
                'integer',
                Rule::exists('users', 'id'),
                Rule::exists('lab_user', 'user_id')->where('lab_id', $this->laboratory->activeLabId()),
            ],
            'change_reason' => 'nullable|string|max:1000',
            'meta' => 'nullable|array',
            'lab_access' => 'sometimes|boolean',
            'requires_acknowledgement' => 'sometimes|boolean',
            'review_interval_months' => 'nullable|integer|min:1|max:120',
        ];
    }

    /** @param array<string,mixed> $values */
    private function lockDraft(VAPFile $file, User $author, array $values): void
    {
        $current = VAPFile::query()->where('lab_id', $file->lab_id)->whereKey($file->id)->lockForUpdate()->firstOrFail();
        abort_unless($current->canBeWrittenBy($author), 403);
        if ($current->type !== 'file' || $current->archived || $current->obsolete_at || in_array($current->state(), ['approved', 'in_review'], true)) {
            throw ValidationException::withMessages(['file' => 'Devolva a revisão em análise ou aguarde a sua entrada em vigor antes de criar outra.']);
        }
        if ($current->control_revision !== $file->control_revision) {
            throw ValidationException::withMessages(['version_id' => 'O documento mudou. Actualize a página.']);
        }
        $this->assertRevision($current, $values);

        // Preserve the last issued details of legacy files before the first edit.
        $issued = $current->versionInForce();
        if ($issued && $issued->issue === null) {
            $issued->update(['issue' => $current->issueMetadata()]);
        }
    }

    /** @param array<string,mixed> $values */
    private function assertRevision(VAPFile $current, array $values): void
    {
        if ($current->type !== 'file') {
            return;
        }
        if (($current->requires_review && ! isset($values['version_id'], $values['control_revision']))
            || (isset($values['version_id']) && $values['version_id'] !== $current->workingVersion()->id)
            || (isset($values['control_revision']) && (int) $values['control_revision'] !== $current->control_revision)) {
            throw ValidationException::withMessages(['version_id' => 'O documento mudou. Actualize a página antes de continuar.']);
        }
    }

    /** @return array<string,array<int, string>> */
    private function revisionGuard(): array
    {
        return ['context_lab_id' => ['sometimes', 'integer', Rule::in([$this->laboratory->activeLabId()])], 'version_id' => ['sometimes', 'uuid'], 'control_revision' => ['sometimes', 'integer', 'min:0']];
    }

    private function checkNumber(int $lab, ?string $parent, string $number, ?string $except): void
    {
        if (VAPFile::query()->where('lab_id', $lab)->where('parent_id', $parent)
            ->when($except, fn ($query) => $query->whereKeyNot($except))->where('document_number', $number)->exists()) {
            throw ValidationException::withMessages(['document_number' => 'Já existe um documento com este número na pasta. Abra o documento para criar uma nova revisão ou escolha outro número.']);
        }
    }

    private function nextRevisionCode(VAPFile $file): string
    {
        $nextNumber = $file->versions()->count() + 1;

        return 'R'.str_pad((string) $nextNumber, 2, '0', STR_PAD_LEFT);
    }

    private function storeUploadedFile($uploadedFile, string $fileName): string
    {
        $storagePath = 'files/'.Str::uuid().'/'.$fileName;
        if (! Storage::put($storagePath, $uploadedFile->getContent())) {
            throw ValidationException::withMessages(['file' => 'Não foi possível guardar o ficheiro.']);
        }

        return $storagePath;
    }

    private function logDocumentEvent(VAPFile $file, string $event, string $description, array $properties = []): void
    {
        $file->recordControl($event, $description, $properties);
    }
}
