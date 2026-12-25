<?php

namespace Tests\Feature;

use App\Http\Requests\ComplaintWorkRequest;
use App\Models\Complaint;
use App\Models\Customer;
use App\Models\CustomerRequest;
use App\Models\PortalServiceInvitation;
use App\Models\User;
use App\Models\VAPLab;
use App\Models\Warehouse;
use App\Notifications\OperationalNotification;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\View;
use Illuminate\Testing\TestResponse;
use Illuminate\View\View as RenderedView;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;
use Tests\Concerns\ExercisesCorrectiveActions;
use Tests\TestCase;

class PortalComplaintWorkflowTest extends TestCase
{
    use DatabaseTransactions, ExercisesCorrectiveActions {
        ExercisesCorrectiveActions::setUp as protected prepare;
    }

    private User $reviewer;

    private Warehouse $site;

    private PortalServiceInvitation $invite;

    private CustomerRequest $ticket;

    private Complaint $case;

    protected function setUp(): void
    {
        $this->prepare();
        $this->travelTo(Carbon::parse('2026-12-21 10:00:00'));
        Storage::fake('local');
        $this->operator->givePermissionTo(...array_map(fn (string $ability) => Permission::findOrCreate($ability, 'web'),
            ['view_customer_requests', 'edit_customer_requests', 'delete_customer_requests']));
        $this->reviewer = $this->member(['view_occurrences', 'edit_occurrences']);
        $this->invite = PortalServiceInvitation::factory()->create(['lab_id' => $this->lab->id]);
        $this->site = Warehouse::findOrFail($this->invite->warehouse_id);
    }

    private function staff(?User $user = null): static
    {
        inertia()->flushShared();

        return $this->actingAs($user ?? $this->operator, 'web')->withSession(['active_lab_id' => $this->lab->id]);
    }

    private function portal(?Warehouse $site = null): static
    {
        inertia()->flushShared();

        return $this->actingAs($site ?? $this->site, 'portal');
    }

    /** @param array<string,mixed> $values */
    private function submit(array $values = []): TestResponse
    {
        return $this->portal()->post(route('portal.request.store'), [
            'invitation' => $this->invite->token, 'request_type' => 'complaint', 'title' => 'Relatório incompleto',
            'description' => 'Não recebi o anexo.', 'email' => 'contacto@example.org', 'contact' => '900000001',
            'complaint_category' => 'report', 'subject_reference' => 'REL-229', 'expected_outcome' => 'Enviar o anexo.',
            ...$values,
        ]);
    }

    private function register(array $values = []): void
    {
        $response = $this->submit($values)->assertSessionHasNoErrors();
        $this->ticket = CustomerRequest::findOrFail($this->invite->fresh()->customer_request_id);
        $response->assertRedirect(route('portal.requests.conversation', $this->ticket));
        $this->case = Complaint::query()->forTicket($this->ticket)->sole();
    }

    private function details(): array
    {
        return data_get($this->portal()->get(route('portal.requests.conversation', $this->ticket))->assertOk()->viewData('page'), 'props');
    }

    private function recordStep(string $operation, array $fields = [], ?User $actor = null): TestResponse
    {
        return $this->staff($actor)->postJson(route('complaints.work', $this->case), [
            'revision' => $this->case->refresh()->revision(), 'operation' => $operation, ...$fields,
        ]);
    }

    private function reply(string $operation, array $fields = []): TestResponse
    {
        return $this->portal()->postJson(route('portal.requests.complaint', $this->ticket), [
            'revision' => $this->case->refresh()->conversationRevision(), 'operation' => $operation, ...$fields,
        ]);
    }

    private function triage(): array
    {
        return ['assigned_to_id' => $this->operator->id, 'severity' => 'high', 'category' => 'report', 'response_due_on' => '2026-12-24'];
    }

    private function proposal(): array
    {
        return [
            'investigation' => 'Registo privado de expedição.', 'outcome' => 'upheld',
            'root_cause' => 'Falha interna no arquivo.', 'corrective_action' => 'Corrigir a rotina interna.',
            'response' => 'O anexo foi enviado por correio.', 'reviewer_id' => $this->reviewer->id,
        ];
    }

    private function publish(): void
    {
        $this->recordStep('propose', $this->proposal())->assertRedirect();
        $this->recordStep('approve', ['independent' => true, 'follow_up_on' => '2026-12-28'], $this->reviewer)->assertRedirect();
    }

    public function test_a_single_submission_creates_one_scoped_case_and_coordinated_inboxes(): void
    {
        $this->register(['priority' => 'high', 'root_cause' => 'Ignorar', 'assigned_to_id' => $this->reviewer->id]);
        $this->assertSame('open', $this->case->status);
        $this->assertSame('report', $this->case->category);
        $this->assertSame('high', $this->case->severity);
        $this->assertSame('confidential', $this->case->confidentiality_level);
        $this->assertNull($this->case->root_cause);
        $this->assertNull($this->case->assigned_to_id);
        $this->submit()->assertSessionHasErrors('invitation');
        $this->assertSame(1, Complaint::where('lab_id', $this->lab->id)->count());
        $this->assertSame('Enviar o anexo.', $this->details()['ticket']['complaint']['expected_outcome']);
        $this->get(route('portal.requests.index', ['search' => $this->case->reference]))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('record.data.0.complaint.reference', $this->case->reference)->missing('record.data.0.complaint.url'));
        Notification::assertSentTo($this->operator, OperationalNotification::class, fn ($notice) => $notice->payload['key'] === 'quality.complaint.created');
        $this->staff()->get(route('complaints.index', ['scope' => 'portal', 'search' => $this->ticket->reference]))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('queues.portal', 1)->where('board.open.records.0.reference', $this->case->reference));
        $this->get(route('customerrequests.index', ['search' => $this->case->reference]))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('record.data.0.complaint.url', route('complaints.show', $this->case)));
        $this->recordStep('acknowledge', $this->triage())->assertRedirect();
        $this->assertSame('in_progress', $this->ticket->refresh()->status);
        $this->assertSame('2026-12-24', $this->details()['ticket']['complaint']['response_due_on']);
        $this->assertTrue($this->details()['messages'][0]['unread']);
        $this->recordStep('ask', ['body' => 'Qual foi a referência?'])->assertRedirect();
        $this->recordStep('propose', $this->proposal())->assertJsonValidationErrors('operation');
        $this->assertTrue($this->details()['ticket']['complaint']['awaiting_customer']);
        $this->portal()->get(route('portal.home'))->assertOk()->assertInertia(fn (Assert $page) => $page->where('complaints_to_answer', 1));
        $this->get(route('portal.requests.index', ['status_filter' => 'reply']))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('record.data.0.complaint.reference', $this->case->reference));
        $this->reply('comment', ['body' => 'Anexo B.', 'seen' => $this->ticket->messages->modelKeys()])->assertRedirect();
        $this->assertNull($this->case->refresh()->awaiting_customer_since);
        $this->get(route('portal.requests.index', ['status_filter' => 'reply']))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('record.data', 0));
        $this->staff()->get(route('complaints.index', ['scope' => 'unread']))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('queues.unread', 1)->where('board.in_review.records.0.has_unread', true)->where('complaints.data.0.has_unread', true));
        $this->staff()->get(route('complaints.show', $this->case))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('thread.messages.2.body', 'Anexo B.')->where('thread.messages.2.unread', true));
        $this->recordStep('read', ['seen' => [$this->ticket->messages()->max('id')]])->assertRedirect();
        $this->assertFalse($this->ticket->messages()->whereNull('read_at')->exists());
        $this->get(route('complaints.index', ['scope' => 'unread']))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('queues.unread', 0)->has('complaints.data', 0));
    }

    public function test_review_is_independent_and_intervening_customer_evidence_invalidates_a_proposal(): void
    {
        $this->register();
        $this->recordStep('propose', $this->proposal())->assertJsonValidationErrors('operation');
        $this->recordStep('acknowledge', $this->triage())->assertRedirect();
        $this->recordStep('propose', [...$this->proposal(), 'reviewer_id' => $this->operator->id])->assertJsonValidationErrors('reviewer_id');
        $this->recordStep('propose', $this->proposal())->assertRedirect();
        $this->assertStringNotContainsString('correio', json_encode($this->details()));
        $notice = Notification::sent($this->reviewer, OperationalNotification::class)->first(fn ($notice) => $notice->payload['context']['operation'] === 'propose');
        $this->assertTrue($notice->shouldSend($this->reviewer, 'database'));
        $pending = $this->case->refresh()->revision();
        $approval = ['independent' => true, 'follow_up_on' => '2026-12-28'];
        $this->recordStep('approve', $approval)->assertForbidden();
        $this->recordStep('approve', ['follow_up_on' => '2026-12-28'], $this->reviewer)->assertJsonValidationErrors('independent');
        $this->recordStep('draft', ['response' => 'Trocar'])->assertJsonValidationErrors('operation');
        $this->reply('comment', ['body' => 'Outro relatório.'])->assertRedirect();
        $this->assertFalse($this->case->refresh()->inApproval());
        $this->assertFalse($notice->shouldSend($this->reviewer, 'database'));
        $this->recordStep('approve', [...$approval, 'revision' => $pending], $this->reviewer)->assertJsonValidationErrors('revision');
        $this->recordStep('propose', $this->proposal())->assertRedirect();
        $this->recordStep('return', ['reason' => 'Justificar melhor.'], $this->reviewer)->assertRedirect();
        $this->publish();
        $props = $this->details();
        $this->assertSame('resolved', $props['ticket']['complaint']['status']);
        $this->assertSame($this->proposal()['response'], $props['ticket']['complaint']['response']);
        foreach (['rotina interna', 'arquivo', 'Justificar melhor', 'privado', 'reviewer_id', 'approved_by', 'root_cause', 'corrective_action'] as $private) {
            $this->assertStringNotContainsString($private, json_encode([$props['ticket'], $props['messages']]));
        }
    }

    public function test_a_previous_author_cannot_approve_after_reassignment(): void
    {
        $this->register();
        $this->recordStep('acknowledge', $this->triage())->assertRedirect();
        $this->recordStep('draft', ['investigation' => 'Primeira avaliação.'])->assertRedirect();
        $this->recordStep('assign', [...$this->triage(), 'assigned_to_id' => $this->reviewer->id])->assertRedirect();
        $this->recordStep('propose', [...$this->proposal(), 'reviewer_id' => $this->operator->id], $this->reviewer)
            ->assertJsonValidationErrors('reviewer_id');
        $independent = $this->member(['view_occurrences', 'edit_occurrences']);
        $this->recordStep('propose', [...$this->proposal(), 'reviewer_id' => $independent->id], $this->reviewer)->assertRedirect();
        $this->recordStep('approve', ['independent' => true, 'channel' => 'letter', 'follow_up_on' => '2026-12-28'], $independent)
            ->assertJsonValidationErrors('channel');
        $this->recordStep('approve', ['independent' => true, 'follow_up_on' => '2026-12-28'], $independent)->assertRedirect();
        $this->assertSame([$this->reviewer->id, $this->operator->id], $this->case->refresh()->authors());
        $this->assertSame('resolved', $this->case->status);
    }

    public function test_dispute_reopens_the_same_case_and_acceptance_is_specific_to_the_published_answer(): void
    {
        $this->register();
        $this->recordStep('acknowledge', $this->triage())->assertRedirect();
        $this->reply('accept')->assertJsonValidationErrors('operation');
        $this->publish();
        $first = $this->details()['ticket']['complaint']['revision'];
        $this->recordStep('close', ['closure_basis' => 'accepted', 'reason' => 'Sem confirmação'])->assertJsonValidationErrors('closure_basis');
        $this->reply('dispute')->assertJsonValidationErrors('body');
        $this->reply('dispute', ['body' => 'Ainda falta o anexo B.'])->assertRedirect();
        $this->assertSame('in_review', $this->case->refresh()->status);
        $this->assertNull($this->case->resolved_at);
        $this->assertNull($this->details()['ticket']['complaint']['response']);
        $this->recordStep('assign', $this->triage())->assertRedirect();
        $this->publish();
        $this->reply('accept', ['revision' => $first])->assertJsonValidationErrors('revision');
        $this->portal()->post(route('portal.requests.messages.read', $this->ticket), ['ids' => $this->ticket->messages()->pluck('id')->all()])->assertRedirect();
        $this->get(route('portal.home'))->assertOk()->assertInertia(fn (Assert $page) => $page->where('complaints_to_answer', 1));
        $this->reply('accept', ['body' => 'Recebido.'])->assertRedirect();
        $this->get(route('portal.home'))->assertOk()->assertInertia(fn (Assert $page) => $page->where('complaints_to_answer', 0));
        $this->assertSame('accepted', $this->case->refresh()->feedback);
        $this->recordStep('close', ['closure_basis' => 'accepted', 'reason' => 'Verificado com o cliente.'])->assertRedirect();
        $this->assertSame('completed', $this->ticket->refresh()->status);
        $this->assertSame('closed', $this->details()['ticket']['complaint']['status']);
        $this->reply('dispute', ['body' => 'Erro detectado novamente.'])->assertRedirect();
        $this->assertSame(2, $this->case->refresh()->reopen_count);
        $this->assertSame('in_progress', $this->ticket->refresh()->status);
        $this->assertFalse((bool) $this->ticket->answered);
        $this->assertNull($this->case->closed_at);
        $this->assertSame(1, Complaint::where('lab_id', $this->lab->id)->count());
    }

    public function test_reviewers_can_attach_only_explicitly_shared_documents_to_the_approved_reply(): void
    {
        $this->register();
        $this->recordStep('acknowledge', $this->triage())->assertRedirect();
        $this->recordStep('propose', [...$this->proposal(), 'attachment_files' => [
            UploadedFile::fake()->createWithContent('analise.txt', 'Registo interno.'),
        ]])->assertRedirect();
        $approval = ['independent' => true, 'follow_up_on' => '2026-12-28',
            'attachment_files' => [UploadedFile::fake()->createWithContent('anexo.txt', 'Documento revisto.')]];
        $this->recordStep('approve', $approval, $this->reviewer)->assertJsonValidationErrors('share_files');
        $this->assertSame([], $this->details()['ticket']['complaint']['response_files']);
        $this->recordStep('approve', [...$approval, 'share_files' => true], $this->reviewer)->assertRedirect();
        $props = $this->details();
        $files = $props['ticket']['complaint']['response_files'];
        $this->assertSame(['anexo.txt'], array_column($files, 'name'));
        $this->assertSame($files, collect($props['messages'])->last()['files']);
        $this->assertStringNotContainsString('analise.txt', json_encode($props));
        $this->get($files[0]['url'])->assertOk()->assertStreamedContent('Documento revisto.');
        $this->reply('dispute', ['body' => 'Verifiquem o ano.'])->assertRedirect();
        $this->assertSame([], $this->details()['ticket']['complaint']['response_files']);
    }

    public function test_customer_receipt_preserves_the_submission_and_includes_only_the_shared_conversation(): void
    {
        $this->register(['attachment_files' => [UploadedFile::fake()->createWithContent('pedido.txt', 'O pedido original.')]]);
        $url = route('portal.requests.complaint.receipt', $this->ticket);
        $receipt = $this->portal()->get($url)->assertOk()->assertHeader('Content-Type', 'application/pdf')
            ->assertDownload($this->case->reference.'-comprovativo.pdf');
        $this->assertTrue($receipt->headers->hasCacheControlDirective('no-store'));
        $this->assertStringStartsWith('%PDF-', $receipt->getContent());

        $this->recordStep('acknowledge', [...$this->triage(), 'category' => 'service'])->assertRedirect();
        $this->recordStep('note', ['reason' => 'Parecer confidencial',
            'attachment_files' => [UploadedFile::fake()->createWithContent('interno.txt', 'Só para o laboratório.')]])->assertRedirect();
        $this->assertSame('service', $this->case->refresh()->category);
        $this->assertSame(Complaint::CATEGORIES['report'], $this->details()['ticket']['complaint']['category']);
        $this->publish();
        $this->reply('accept')->assertRedirect();
        $this->recordStep('close', ['closure_basis' => 'accepted', 'reason' => 'Acta interna'])->assertRedirect();

        $content = null;
        View::composer('PDFs.complaint-receipt', function (RenderedView $view) use (&$content): void {
            $content = json_encode($view->getData(), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        });
        $this->portal()->get($url)->assertOk()->assertDownload();
        $this->assertNotNull($content);
        foreach (['pedido.txt', 'Relatório ou certificado', 'Aceito a resposta', 'O anexo foi enviado', 'encerrou a reclamação'] as $shared) {
            $this->assertStringContainsString($shared, $content);
        }
        foreach (['interno.txt', 'Acta interna', 'Parecer confidencial', 'Falha interna', 'Registo privado', 'reviewer_id', 'root_cause'] as $private) {
            $this->assertStringNotContainsString($private, $content);
        }

        $other = PortalServiceInvitation::factory()->create(['customer_id' => $this->site->customer_id]);
        $this->portal(Warehouse::findOrFail($other->warehouse_id))->get($url)->assertNotFound();
        $attachment = $this->details()['ticket']['complaint']['files'][0]['url'];
        $this->withSession(['impersonate' => $this->operator->id])->get($url)->assertForbidden();
        $this->get($attachment)->assertForbidden();
        $this->assertSame([], $this->details()['ticket']['complaint']['files']);
    }

    public function test_private_evidence_never_appears_in_the_portal_including_when_publishing_closure(): void
    {
        $file = fn (string $name) => UploadedFile::fake()->createWithContent($name.'.txt', 'Documento de acompanhamento '.$name);
        $this->register(['attachment_files' => [$file('anexo')]]);
        $initial = $this->details()['ticket']['complaint']['files'][0];
        $this->get($initial['url'])->assertOk()->assertStreamedContent('Documento de acompanhamento anexo');
        $this->recordStep('acknowledge', $this->triage())->assertRedirect();
        $this->recordStep('note', ['reason' => 'Análise confidencial', 'attachment_files' => [$file('interno')]])->assertRedirect();
        $hidden = $this->case->refresh()->manifest()->last();
        $this->get(route('complaints.file', [$this->case, $hidden['id']]))->assertOk()->assertStreamedContent('Documento de acompanhamento interno');
        $this->recordStep('ask', ['body' => 'Confirme o pedido.', 'attachment_files' => [$file('pedido')]])->assertJsonValidationErrors('share_files');
        $this->recordStep('ask', ['body' => 'Confirme o pedido.', 'attachment_files' => [$file('pedido')], 'share_files' => true])->assertRedirect();
        $shared = collect($this->details()['messages'])->last();
        $this->get($shared['files'][0]['url'])->assertOk()->assertStreamedContent('Documento de acompanhamento pedido');
        $this->reply('comment', ['body' => 'Confirmado', 'attachment_files' => [$file('resposta')]])->assertRedirect();
        $this->assertSame('resposta.txt', collect($this->details()['messages'])->last()['files'][0]['name']);
        $inboxReader = $this->member(['view_customer_requests']);
        $this->staff($inboxReader)->get(route('customerrequests.conversation', $this->ticket))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->missing('ticket.complaint.url')->where('ticket.complaint.files', [])->where('messages.1.files', []));
        $this->get(route('complaints.file', [$this->case, $hidden['id']]))->assertForbidden();
        $this->publish();
        $this->reply('accept')->assertRedirect();
        $this->recordStep('close', ['closure_basis' => 'accepted', 'reason' => 'Análise interna', 'attachment_files' => [$file('conclusao')]])->assertRedirect();
        $closing = $this->case->refresh()->manifest()->last();
        $this->assertSame(5, $this->case->manifest()->count());
        $this->assertSame(3, $this->case->manifest(true)->count());
        $props = $this->details();
        $this->assertSame([], collect($props['messages'])->last()['files']);
        $this->assertStringNotContainsString('interno.txt', json_encode($props));
        foreach ([$closing, $hidden] as $entry) {
            $this->get(route('portal.requests.complaint.file', [$this->ticket, $entry['id']]))->assertNotFound();
        }
        $other = PortalServiceInvitation::factory()->create(['customer_id' => $this->site->customer_id]);
        $this->portal(Warehouse::findOrFail($other->warehouse_id))->get($initial['url'])->assertNotFound();
        $media = $this->case->media()->findOrFail($hidden['id']);
        Storage::disk('local')->put($media->getPathRelativeToRoot(), 'Conflito');
        $this->staff()->get(route('complaints.file', [$this->case, $hidden['id']]))->assertStatus(409);
    }

    public function test_assignment_deadlines_and_documented_follow_up_prevent_silent_closure(): void
    {
        $this->register();
        $this->recordStep('acknowledge', [...$this->triage(), 'assigned_to_id' => $this->member()->id])->assertJsonValidationErrors('assigned_to_id');
        $this->recordStep('acknowledge', [...$this->triage(), 'response_due_on' => '2026-12-20'])->assertJsonValidationErrors('response_due_on');
        $this->recordStep('acknowledge', $this->triage())->assertRedirect();
        $this->recordStep('assign', [...$this->triage(), 'response_due_on' => '2026-12-25'])->assertJsonValidationErrors('reason');
        $this->recordStep('ask', ['body' => 'Que dia foi?'])->assertRedirect();
        $this->recordStep('resume', ['reason' => 'Registos localizados.'])->assertRedirect();
        $this->travel(4)->days();
        $this->get(route('complaints.index', ['scope' => 'overdue']))->assertInertia(fn (Assert $p) => $p
            ->where('queues.overdue', 1)->where('complaints.data.0.overdue', true));
        $this->publish();
        $close = ['closure_basis' => 'no_reply', 'reason' => 'Tentativa registada.'];
        $this->recordStep('close', $close)->assertJsonValidationErrors('closure_basis');
        $this->recordStep('follow_up', ['body' => 'Recebeu o anexo?', 'follow_up_on' => '2026-12-30'])->assertRedirect();
        $this->recordStep('close', $close)->assertJsonValidationErrors('closure_basis');
        $this->travel(6)->days();
        $this->get(route('complaints.index', ['scope' => 'follow_up']))->assertInertia(fn (Assert $p) => $p
            ->where('queues.overdue', 1)->where('queues.follow_up', 1)->has('complaints.data', 1));
        $this->recordStep('close', $close)->assertRedirect();
        $this->assertNull($this->case->refresh()->feedback);
        $this->assertSame('no_reply', $this->case->closure_basis);
    }

    public function test_the_origin_picker_only_offers_this_sites_requests_in_the_chosen_lab_and_flags_active_conversations(): void
    {
        $other = PortalServiceInvitation::factory()->create(['customer_id' => $this->site->customer_id, 'lab_id' => $this->lab->id]);
        $fields = [...$this->invite->only('customer_id', 'warehouse_id', 'lab_id'), 'request_type' => 'analysis_request',
            'title' => 'Entrega urgente', 'description' => 'Reservado.', 'extra_data' => ['lot' => 'P-322'], 'submitted_at' => now()->subWeek()];
        $origin = CustomerRequest::create([...$fields, 'reference' => 'REQ-'.fake()->uuid()]);
        CustomerRequest::create([...$fields, 'warehouse_id' => $other->warehouse_id]);
        CustomerRequest::create([...$fields, 'lab_id' => VAPLab::factory()->create()->id]);
        $this->register(['subject_request_id' => $origin->id]);
        $this->recordStep('acknowledge', $this->triage())->assertRedirect();
        $this->recordStep('draft', $this->proposal())->assertRedirect();
        $url = route('portal.requests.complaint.origins', ['laboratory' => $this->lab->id]);
        $response = $this->portal()->getJson($url)->assertOk()->assertJsonCount(1)
            ->assertJsonPath('0.id', $origin->id)->assertJsonPath('0.active_complaint.ticket_id', $this->ticket->id)
            ->assertJsonMissingPath('0.description')->assertJsonMissingPath('0.extra_data')
            ->assertJsonMissingPath('0.active_complaint.response')->assertJsonMissingPath('0.active_complaint.investigation');
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
        $this->getJson($url.'&search=p-322')->assertOk()->assertJsonCount(1);
        $this->getJson($url.'&search=entrega')->assertOk()->assertJsonCount(1);
        $this->getJson($url.'&search=ausente')->assertOk()->assertJsonCount(0);
        $this->getJson(route('portal.requests.complaint.origins'))->assertJsonValidationErrors('laboratory');
        $this->get(route('portal.requests.index', ['about' => $origin->id]))->assertInertia(fn (Assert $p) => $p
            ->where('prefill.about.active_complaint.ticket_id', $this->ticket->id));
        $this->publish();
        $this->reply('accept')->assertRedirect();
        $this->recordStep('close', ['closure_basis' => 'accepted', 'reason' => 'Confirmação recebida.'])->assertRedirect();
        $this->portal()->getJson($url)->assertOk()->assertJsonPath('0.active_complaint', null);
        $this->withSession(['impersonate' => $this->operator->id])->getJson($url)->assertForbidden();
    }

    public function test_invalid_submission_and_wrong_origin_leave_no_partial_records_or_consumed_invitation(): void
    {
        $other = PortalServiceInvitation::factory()->create(['customer_id' => $this->site->customer_id, 'lab_id' => $this->lab->id]);
        $foreign = CustomerRequest::create([...$other->only('customer_id', 'warehouse_id', 'lab_id'), 'request_type' => 'analysis_request']);
        $this->portal()->get(route('portal.requests.index', ['about' => $foreign->id]))->assertNotFound();
        $this->submit(['subject_request_id' => $foreign->id])->assertSessionHasErrors('subject_request_id');
        $this->submit(['attachment_files' => [UploadedFile::fake()->create('script.exe', 1, 'application/x-dosexec')]])->assertSessionHasErrors('attachment_files.0');
        $this->assertNull($this->invite->fresh()->customer_request_id);
        $this->assertFalse(CustomerRequest::query()->forPortal($this->site)->exists());
        $this->assertFalse(Complaint::query()->where('lab_id', $this->lab->id)->exists());
        $origin = CustomerRequest::create([...$this->invite->only('customer_id', 'warehouse_id', 'lab_id'),
            'request_type' => 'analysis_request', 'reference' => 'REQ-'.fake()->uuid(), 'title' => 'Amostra de água']);
        $this->get(route('portal.requests.index', ['about' => $origin->id]))->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('prefill.about.id', $origin->id)->where('prefill.open_form', true)->where('prefill.lab', $this->lab->id));
        $this->register(['subject_request_id' => $origin->id]);
        $this->assertSame($origin->reference, $this->details()['ticket']['complaint']['subject']['reference']);
        $this->get(route('portal.requests.conversation', $origin))->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('relatedComplaints.0.reference', $this->case->reference)->where('relatedComplaints.0.ticket_id', $this->ticket->id)
            ->missing('relatedComplaints.0.investigation'));
        $this->portal(Warehouse::findOrFail($other->warehouse_id))->get(route('portal.requests.conversation', $origin))->assertNotFound();
        $this->staff()->get(route('complaints.index', ['search' => $origin->reference]))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->where('complaints.data.0.reference', $this->case->reference));
    }

    public function test_upload_limits_match_the_server_and_a_rejected_batch_keeps_the_invitation_available(): void
    {
        $limits = ComplaintWorkRequest::uploadLimits();
        $this->portal()->get(route('portal.requests.index', ['service' => 'complaint', 'new' => 1]))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('complaintUploads', $limits));
        $this->assertLessThanOrEqual(10 * 1024 * 1024, $limits['bytes']);
        $this->assertLessThanOrEqual($limits['count'] * $limits['bytes'], $limits['total']);
        $files = array_map(fn (int $number): UploadedFile => UploadedFile::fake()->createWithContent('anexo'.$number.'.txt', 'Documento')
            ->size((int) ceil(($limits['total'] + 1) / $limits['count'] / 1024)), range(1, $limits['count']));
        $this->submit(['attachment_files' => $files])->assertSessionHasErrors('attachment_files');
        $this->assertNull($this->invite->fresh()->customer_request_id);
        $this->assertFalse(Complaint::query()->where('lab_id', $this->lab->id)->exists());
    }

    public function test_cancelling_the_original_service_keeps_its_reference_but_removes_unavailable_links(): void
    {
        $origin = CustomerRequest::create([...$this->invite->only('customer_id', 'warehouse_id', 'lab_id'),
            'request_type' => 'general_support', 'reference' => 'REQ-'.fake()->uuid(), 'title' => 'Pedido arquivado']);
        $this->register(['subject_request_id' => $origin->id]);
        $this->assertSame($origin->id, $this->details()['ticket']['complaint']['subject']['id']);
        $this->delete(route('portal.request.destroy', $origin))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSoftDeleted($origin);
        $this->assertSame(['id' => null, 'reference' => $origin->reference], $this->details()['ticket']['complaint']['subject']);
        $this->get(route('portal.requests.conversation', $origin))->assertNotFound();
        $this->staff()->get(route('complaints.index', ['search' => $origin->reference]))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->where('complaints.data.0.id', $this->case->id));
        $this->get(route('complaints.show', $this->case))->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('thread.subject.id', null)->where('events.0.origin_reference', $origin->reference)
            ->where('events.0.ticket_reference', $this->ticket->reference));
    }

    public function test_retrying_the_same_complaint_reuses_the_ticket_even_after_an_invitation_is_consumed(): void
    {
        $key = fake()->uuid();
        $payload = fn (string $content): array => ['complaint_submission' => $key,
            'attachment_files' => [UploadedFile::fake()->createWithContent('recibo.txt', $content)]];
        $this->register($payload('Documento inicial.'));
        $this->submit($payload('Documento inicial.'))->assertSessionHasNoErrors()->assertRedirect(route('portal.requests.conversation', $this->ticket));
        $this->submit($payload('Outro documento.'))->assertSessionHasErrors('complaint_submission');
        $this->assertSame(1, $this->case->manifest()->count());
        $this->assertSame(1, CustomerRequest::query()->forPortal($this->site)->count());
        $this->assertSame(1, Complaint::where('lab_id', $this->lab->id)->count());
        $this->assertSame(1, Notification::sent($this->operator, OperationalNotification::class)->count());
        $this->assertStringNotContainsString($key, json_encode($this->details()));
        $direct = ['complaint_submission' => fake()->uuid(), 'invitation' => null, 'destination_lab_id' => $this->lab->id];
        $this->submit($direct)->assertSessionHasNoErrors()->assertRedirect();
        $this->submit($direct)->assertSessionHasNoErrors()->assertRedirect();
        $this->submit([...$direct, 'description' => 'Outro assunto.'])->assertSessionHasErrors('complaint_submission');
        $this->assertSame(2, Complaint::where('lab_id', $this->lab->id)->count());
        $this->assertSame(2, CustomerRequest::query()->forPortal($this->site)->count());
    }

    public function test_general_service_endpoints_cannot_destroy_or_override_the_quality_record(): void
    {
        $this->register();
        $this->post(route('portal.request.markAsDone', $this->ticket))->assertSessionHasErrors('delivery');
        $this->delete(route('portal.request.destroy', $this->ticket))->assertSessionHasErrors('delivery');
        $this->postJson(route('portal.requests.messages.store', $this->ticket), ['body' => 'Bypass'])->assertJsonValidationErrors('body');
        $this->staff()->postJson(route('customerrequests.messages.store', $this->ticket), ['body' => 'Bypass'])->assertJsonValidationErrors('body');
        $this->putJson(route('complaints.update', $this->case), ['status' => 'closed', 'root_cause' => 'x', 'corrective_action' => 'y'])->assertJsonValidationErrors('status');
        $this->deleteJson(route('customerrequests.destroy', ['recordIds' => [$this->ticket->id]]))->assertStatus(409);
        $this->assertSame('pending', $this->ticket->refresh()->status);
        $this->assertSame('open', $this->case->refresh()->status);
        $this->assertSame(0, $this->ticket->messages()->count());
        $this->recordStep('acknowledge', $this->triage(), $this->member(['view_occurrences']))->assertForbidden();
        $this->withSession(['impersonate' => 1]);
        $this->recordStep('acknowledge', $this->triage())->assertForbidden();
        $this->reply('comment', ['body' => 'Bypass'])->assertForbidden();
    }

    public function test_portal_alerts_and_mutations_recheck_the_account_before_using_a_linked_site(): void
    {
        $this->register();
        $this->recordStep('acknowledge', $this->triage())->assertRedirect();
        $notice = Notification::sent($this->site, OperationalNotification::class)->sole();
        $this->assertTrue($notice->shouldSend($this->site, 'mail'));
        $this->assertStringNotContainsString('anexo', json_encode($notice->payload));
        $this->site->update(['customer_id' => Customer::create(['name' => 'Outra empresa'])->id]);
        $this->assertFalse($notice->shouldSend($this->site, 'mail'));
        $this->reply('comment', ['body' => 'Outra conta'])->assertNotFound();
        $this->recordStep('ask', ['body' => 'Confirme os dados.'])->assertJsonValidationErrors('operation');
        $this->assertNull($this->case->refresh()->awaiting_customer_since);
        $this->assertCount(1, $this->ticket->messages);
        $this->get(route('complaints.show', $this->case))->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('thread', null)->where('complaint.from_portal', true));
        $this->portal()->get(route('portal.requests.complaint.receipt', $this->ticket))->assertNotFound();
    }

    public function test_earlier_service_tickets_are_converted_only_once_with_the_original_conversation(): void
    {
        $ticket = CustomerRequest::create([...$this->invite->only('customer_id', 'warehouse_id', 'lab_id'),
            'request_type' => 'complaint', 'status' => 'in_progress', 'title' => 'Pedido pendente',
            'description' => 'Relatório incompleto.', 'submitted_at' => now()->subDays(8)]);
        $ticket->messages()->create(['body' => 'Mensagem anterior.']);
        $this->staff()->get(route('customerrequests.conversation', $ticket))->assertInertia(fn (Assert $p) => $p->where('ticket.can_register', true));
        $this->post(route('complaints.from-request', $ticket))->assertRedirect();
        $item = Complaint::query()->forTicket($ticket)->sole();
        $this->post(route('complaints.from-request', $ticket))->assertRedirect(route('complaints.show', $item));
        $this->assertSame(1, Complaint::query()->forTicket($ticket)->count());
        $this->get(route('complaints.show', $item))->assertInertia(fn (Assert $p) => $p
            ->where('complaint.is_late', true)->where('thread.messages.0.body', 'Mensagem anterior.'));
    }
}
