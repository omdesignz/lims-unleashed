<?php

namespace App\Http\Controllers;

use App\Http\Requests\ComplaintWorkRequest;
use App\Http\Requests\Portal\StorePortalCustomerRequest;
use App\Http\Requests\StoreCustomerRequestMessage;
use App\Models\Complaint;
use App\Models\Customer;
use App\Models\CustomerRequest;
use App\Models\CustomerRequestMessage;
use App\Models\Matrix;
use App\Models\PackagingCategory;
use App\Models\Product;
use App\Models\Profile;
use App\Models\VAPLab;
use App\Models\VAPSampleEntry;
use App\Models\Warehouse;
use App\Services\AnalysisCatalogue;
use App\Services\ComplaintConversation;
use App\Services\LaboratoryWorkflowMutationAccess;
use App\Services\PortalDocumentAccess;
use App\Services\SampleLaboratoryAccess;
use App\Services\SatisfactionRegister;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class CustomerRequestConversationController extends Controller
{
    public function __construct(
        private readonly SampleLaboratoryAccess $access,
        private readonly ComplaintConversation $conversation,
        private readonly LaboratoryWorkflowMutationAccess $mutationAccess,
    ) {}

    public function show(Request $request, int $id, PortalDocumentAccess $documents): Response
    {
        $portal = $request->routeIs('portal.*');
        $record = $this->visibleRequests($request)->with('lab:id,name', 'warehouse:id,name')->findOrFail($id);
        $complaint = $record->isComplaint() ? Complaint::query()->forTicket($record)->first() : null;
        $canViewCase = ! $portal && $request->user('web')->can('view_occurrences');
        $canDownload = $portal ? ! $request->session()->has('impersonate') : $canViewCase;
        $messages = $record->messages()->latest('id')->simplePaginate(25);
        $entries = VAPSampleEntry::query()->forCustomerRequest($record);
        $canRespond = ! $request->session()->has('impersonate') && ($portal || $request->user('web')->can('edit_customer_requests'));
        $details = $record->serviceDetails();

        return Inertia::render($portal ? 'ClientPortal/Requests/Conversation' : 'CustomerRequests/Conversation', [
            'ticket' => [
                ...$record->only('id', 'reference', 'title', 'description', 'request_type', 'preferred_date', 'resolved_at'),
                'submitted_at' => $record->submitted_at ?? $record->created_at,
                'status' => $record->portal_status,
                'intake' => $record->intakeProgress(),
                'complaint' => $complaint ? [
                    ...$this->conversation->progress($complaint, $portal, $canDownload),
                    ...($canViewCase ? ['url' => route('complaints.show', $complaint)] : []),
                ] : null,
                'feedback' => $request->session()->has('impersonate') ? null : ($complaint
                    ? (($portal || $request->user('web')->can('view_ratings')) ? app(SatisfactionRegister::class)->forComplaint($complaint, $portal) : null)
                    : app(SatisfactionRegister::class)->conversation($record, $portal, $request->user('web'))),
                'can_register' => ! $complaint && $record->isComplaint() && $canViewCase && $request->user('web')->can('add_occurrences')
                    && ! $request->session()->has('impersonate') && in_array($record->portal_status, ['pending', 'in_progress'], true),
                'can_revise' => $portal && $canRespond && $record->canReviseAnalysis(),
                'version' => $record->analysisVersion(),
                'revised_at' => $record->extra_data['revised_at'] ?? null,
                'approved_analysis' => $this->approvedAnalysis($record),
                'can_review' => ! $portal && $record->request_type === 'analysis_request' && $request->user('web')->can('add_samples'),
                'details' => $details,
                'laboratory' => $record->lab->name,
                'site' => $record->warehouse->name,
                'contact' => $portal ? null : $record->contact,
                'email' => $portal ? null : $record->email,
            ],
            'submission' => fn (): array => $this->submission($record, $details),
            'complaintUploads' => $complaint && $portal ? ComplaintWorkRequest::uploadLimits() : null,
            'relatedComplaints' => fn (): array => $this->conversation->about($record),
            'messages' => $this->conversation->messages($messages->getCollection()->reverse(), $portal, $complaint, $canDownload),
            'older' => $messages->nextPageUrl(),
            'newer' => $messages->previousPageUrl(),
            'canRespond' => $canRespond,
            'samples' => fn () => $entries->clone()->whereNotNull('received_at')->orderBy('received_at')
                ->toBase()->get(['code', 'received_at', 'client_submitted_info->batch_sample_index as batch_index']),
            'certificates' => fn () => $portal ? $documents->releasedCertificates($request->user('portal'))
                ->whereIn('collection_id', $entries->clone()->select('collection_product_id'))
                ->get(['id', 'code']) : [],
        ]);
    }

    /** @return array{product_name:string,matrix:string,profiles:list<array{name:string,parameters:list<string>}>}|null */
    private function approvedAnalysis(CustomerRequest $record): ?array
    {
        $scope = data_get($record->extra_data, 'intake_approval.scope');
        if ($record->request_type !== 'analysis_request' || ! $scope) {
            return null;
        }

        return [
            'product_name' => $scope['product_name'],
            'matrix' => $scope['matrix'],
            'profiles' => array_map(fn (array $profile): array => [
                'name' => $profile['name'],
                'parameters' => array_column($profile['parameters'], 'name'),
            ], $scope['profiles']),
        ];
    }

    /**
     * Resolve catalogue labels once when opening a conversation, outside the message poll.
     *
     * @param  array<string, mixed>  $details
     * @return array<string, mixed>
     */
    private function submission(CustomerRequest $record, array $details): array
    {
        if ($record->request_type === 'collection_request') {
            return ['rows' => $record->submittedRows('items')];
        }
        if ($record->request_type !== 'analysis_request') {
            return [];
        }

        $profiles = $details['requested_profiles'] ?? [];
        $names = collect(data_get($record->extra_data, 'submitted_scope.profiles'))->pluck('name', 'id');
        if ($names->isEmpty()) {
            $names = Profile::query()->whereKey($profiles)->pluck('name', 'id');
        }
        $data = [
            'profile_names' => array_map(fn (int $id): string => $names->get($id) ?? 'Perfil #'.$id, $profiles),
            'rows' => $record->submittedRows('samples'),
        ];
        if (is_string($record->extra_data['notes'] ?? null)) {
            $data['notes'] = $record->extra_data['notes'];
        }
        foreach ([
            ['product_id', 'product_name', Product::class, 'name'],
            ['matrix_id', 'matrix', Matrix::class, 'description'],
            ['packaging_id', 'packaging', PackagingCategory::class, 'name'],
        ] as [$key, $field, $model, $column]) {
            $id = $record->extra_data[$key] ?? null;
            if (is_numeric($id) && blank($details[$field] ?? null)) {
                $data[$field] = $model::query()->whereKey((int) $id)->value($column);
            }
        }

        return $data;
    }

    public function store(StoreCustomerRequestMessage $request, int $id): RedirectResponse
    {
        $portal = $request->routeIs('portal.*');
        DB::transaction(function () use ($request, $id, $portal): void {
            $record = $this->visibleRequests($request, true)->lockForUpdate()->findOrFail($id);
            if ($record->isComplaint() && Complaint::query()->forTicket($record)->exists()) {
                throw ValidationException::withMessages(['body' => 'Use o acompanhamento da reclamação para responder.']);
            }
            if (! in_array($record->portal_status, ['pending', 'in_progress'], true)) {
                throw ValidationException::withMessages(['body' => 'Este pedido está encerrado. Abra um novo pedido para continuar.']);
            }

            $correction = $request->validated('correction');
            if ($correction !== null) {
                abort_unless(! $portal && $request->user('web')->can('add_samples'), 403);
                if (! $record->canReviseAnalysis() || $record->pendingCorrection()
                    || ($correction['revision'] ?? null) !== $record->analysisRevision()) {
                    throw ValidationException::withMessages(['correction' => 'O pedido mudou ou já aguarda correcção. Actualize a página.']);
                }
                if (isset($correction['row']) && ! isset($record->extra_data['samples'][(int) $correction['row']])) {
                    throw ValidationException::withMessages(['correction.row' => 'Esta amostra não pertence ao pedido.']);
                }
            }

            $message = new CustomerRequestMessage([
                'body' => $request->validated('body'),
                'staff_id' => $portal ? null : $request->user('web')->id,
            ]);
            abort_unless($record->messages()->save($message), 409);
            if ($correction !== null) {
                $record->extra_data = collect($record->extra_data)->put('correction_request', [
                    'message_id' => $message->id,
                    'row' => isset($correction['row']) ? (int) $correction['row'] : null,
                    'body' => $message->body,
                ])->all();
            }
            $record->messages()->unreadFor($portal)->whereKey($request->validated('seen', []))->update(['read_at' => now()]);
            if (! $portal && $record->portal_status === 'pending') {
                $record->status = 'in_progress';
            }
            $record->updated_at = now();
            abort_unless($record->save(), 409);
        }, 3);

        if ($request->validated('correction') !== null) {
            Inertia::flash('intake', [
                'id' => $id,
                'title' => 'Correcção solicitada', 'message' => 'O cliente pode corrigir o pedido na conversa do portal.',
            ]);

            return to_route('vap_samples.review', $id);
        }

        return to_route($portal ? 'portal.requests.conversation' : 'customerrequests.conversation', $id);
    }

    public function revise(StorePortalCustomerRequest $request, int $id, AnalysisCatalogue $catalogue): RedirectResponse
    {
        DB::transaction(function () use ($request, $id, $catalogue): void {
            $record = $this->visibleRequests($request, true)->where('request_type', 'analysis_request')->lockForUpdate()->findOrFail($id);
            if (! $record->canReviseAnalysis() || $record->analysisRevision() !== $request->validated('revision')) {
                throw ValidationException::withMessages([
                    'revision' => 'O pedido mudou ou já foi aprovado. Consulte a versão actual na conversa.',
                ]);
            }

            $details = $catalogue->submission($request->validated('details'));
            $details['submission_history'] = [...($record->extra_data['submission_history'] ?? []), $record->analysisSubmission()];
            $details['revised_at'] = now()->toIso8601String();
            abort_unless($record->update([
                ...$request->safe()->only(['title', 'description', 'email', 'contact', 'category_id', 'priority', 'preferred_date']),
                'extra_data' => $details,
            ]), 409);

            abort_unless($record->messages()->save(new CustomerRequestMessage([
                'body' => 'Dados das amostras e análises actualizados pelo cliente. Versão '.$record->analysisVersion().'.',
            ])), 409);
        }, 3);

        return to_route('portal.requests.conversation', $id)->with('toast', [
            'title' => 'Correcção enviada', 'message' => 'O laboratório recebeu a versão actualizada do pedido.',
        ]);
    }

    public function read(Request $request, int $id): RedirectResponse
    {
        $input = $request->validate([
            'ids' => ['required', 'array', 'max:25'],
            'ids.*' => ['integer', 'min:1'],
        ]);
        DB::transaction(function () use ($request, $id, $input): void {
            $record = $this->visibleRequests($request, true)->lockForUpdate()->findOrFail($id);
            $record->messages()->unreadFor($request->routeIs('portal.*'))->whereKey($input['ids'])
                ->update(['read_at' => now()]);
        }, 3);

        return back();
    }

    private function visibleRequests(Request $request, bool $writing = false): Builder
    {
        abort_if($writing && $request->session()->has('impersonate'), 403);
        if ($request->routeIs('portal.*')) {
            $site = Warehouse::query()->whereNotNull('email_verified_at')->whereHas('customer')
                ->when($writing, fn (Builder $query): Builder => $query->lockForUpdate())
                ->findOrFail($request->user('portal')->id);
            if ($writing) {
                Customer::query()->lockForUpdate()->findOrFail($site->customer_id);
            }

            $query = CustomerRequest::query()->forPortal($site)->whereHas('lab');
            if ($writing) {
                $laboratory = (clone $query)->whereKey($request->route('id'))->value('lab_id');
                VAPLab::query()->lockForUpdate()->findOrFail($laboratory);
            }

            return $query;
        }

        abort_unless($request->user('web')->can('view_customer_requests'), 403);
        $labId = $this->access->activeLabId();
        if ($writing) {
            $this->mutationAccess->operator($request->user('web')->id, $labId, 'edit_customer_requests');
        }

        return CustomerRequest::query()->where('lab_id', $labId)->contactable();
    }
}
