<?php

namespace Tests\Feature;

use App\Actions\IssuePortalRatingInvitation;
use App\Actions\SubmitRating;
use App\Models\Complaint;
use App\Models\CriteriaRating;
use App\Models\CustomerRequest;
use App\Models\PortalServiceInvitation;
use App\Models\Rating;
use App\Models\RatingRequest;
use App\Models\User;
use App\Models\VAPLab;
use App\Models\Warehouse;
use App\Notifications\OperationalNotification;
use App\Services\ReviewDecisionSources;
use App\Support\QualityAgenda;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Inertia\Inertia;
use Spatie\Permission\Models\Permission;
use Tests\Concerns\ExercisesCorrectiveActions;
use Tests\TestCase;

class SatisfactionWorkflowTest extends TestCase
{
    use DatabaseTransactions, ExercisesCorrectiveActions {
        ExercisesCorrectiveActions::setUp as protected prepare;
    }

    private Warehouse $site;

    private Rating $rating;

    private array $keys;

    protected function setUp(): void
    {
        $this->prepare();
        $this->travelTo(Carbon::parse('2026-12-21 10:00:00'));
        foreach (['view_customer_requests', 'add_ratings', 'view_ratings', 'edit_ratings'] as $ability) {
            $this->operator->givePermissionTo(Permission::findOrCreate($ability, 'web'));
        }
        $this->site = Warehouse::findOrFail(PortalServiceInvitation::factory()->create(['lab_id' => $this->lab->id])->warehouse_id);
        CriteriaRating::query()->whereIn('type', ['service', 'customer_request'])->delete();
        $this->keys = collect(['Comunicação', 'Prazo', 'Atendimento', 'Experiência'])->map(fn (string $name): int => CriteriaRating::create(['name' => $name, 'type' => 'service'])->id)->all();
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

    private function issue(): RatingRequest
    {
        return app(IssuePortalRatingInvitation::class)->execute($this->lab->id, $this->operator->id, [
            'recipient_email' => $this->site->email, 'rateable_type' => 'service', 'rateable_id' => 0,
        ]);
    }

    /** @param list<int> $scores */
    private function rate(array $scores = [5, 2, 5, 5], bool $reply = false): Rating
    {
        return $this->rating = app(SubmitRating::class)->portal($this->issue()->invitation, $this->site->id, [
            'criteria' => array_combine($this->keys, $scores), 'review' => 'A entrega demorou.', 'reply_requested' => $reply,
        ]);
    }

    /** @param array<string,mixed> $fields */
    private function step(string $operation, array $fields = [], ?User $actor = null): TestResponse
    {
        return $this->staff($actor)->postJson(route('ratings.work', $this->rating), [
            'revision' => $this->rating->refresh()->revision(), 'operation' => $operation, ...$fields,
        ]);
    }

    /** @param array<string,mixed> $fields */
    private function answer(string $operation, array $fields = []): TestResponse
    {
        return $this->portal()->postJson(route('portal.ratings.respond', $this->rating), [
            'revision' => $this->rating->refresh()->revision(true), 'operation' => $operation, ...$fields,
        ]);
    }

    private function assignment(): array
    {
        return ['owner_id' => $this->operator->id, 'due_on' => '2026-12-23'];
    }

    private function responseFields(): array
    {
        return ['note' => 'Análise confidencial dos atrasos.', 'message' => 'Reagendámos a entrega para amanhã.', 'due_on' => '2026-12-24'];
    }

    private function complaintFields(): array
    {
        return [
            'body' => 'Ainda não recebi a encomenda.', 'contact' => '923000000', 'title' => 'Atraso na entrega',
            'complaint_category' => 'delay', 'expected_outcome' => 'Confirmar nova data de entrega.',
        ];
    }

    private function details(bool $portal = false): array
    {
        $response = $portal
            ? $this->portal()->get(route('portal.ratings.show', $this->rating))
            : $this->staff()->get(route('ratings.show', $this->rating));

        return data_get($response->assertOk()->viewData('page'), 'props');
    }

    public function test_a_single_low_score_or_a_requested_reply_opens_a_case_but_does_not_file_a_complaint(): void
    {
        $invitation = $this->issue();
        $this->portal()->post(route('portal.rating.store', $invitation->invitation), [
            'criteria' => array_combine($this->keys, [5, 2, 5, 5]), 'review' => 'A entrega demorou.',
        ])->assertSessionHasNoErrors()->assertRedirect(route('portal.home'))->assertSessionHas('submitted_rating_id')->assertSessionMissing('toast');
        $this->rating = Rating::query()->customers($this->lab->id)->sole();
        $this->assertSame(4.25, $this->rating->average());
        $this->assertSame('open', $this->rating->follow_up_status);
        $this->assertSame('2026-12-28', $this->rating->due_on->toDateString());
        Notification::assertSentTo($this->operator, OperationalNotification::class, fn ($notice): bool => $notice->payload['key'] === 'quality.rating.follow_up'
            && $notice->payload['context']['document_url'] === route('ratings.show', $this->rating));
        $this->assertSame('logged', $this->rate([4, 4, 4, 4])->follow_up_status);
        $this->assertSame('open', $this->rate([4, 4, 4, 4], true)->follow_up_status);
        $this->assertSame(0, Complaint::where('lab_id', $this->lab->id)->count());
        $this->assertCount(2, collect(app(QualityAgenda::class)->items($this->operator, $this->lab->id))->where('tool', 'ratings'));
        $this->assertSame('2026-12-28', $this->details()['rating']['due_on']);
        $this->assertTrue($this->details(true)['rating']['reply_requested']);
        $this->portal()->get(route('portal.ratings.index'))->assertOk()->assertInertia(fn ($p) => $p->has('responses.data', 3));
    }

    public function test_assignment_private_analysis_reply_acceptance_verification_and_reopening_preserve_evidence(): void
    {
        $this->rate();
        $revision = $this->rating->revision();
        $this->step('reply', $this->responseFields())->assertJsonValidationErrors('operation');
        $this->step('assign', $this->assignment())->assertRedirect();
        $this->step('note', ['revision' => $revision, 'note' => 'Stale'])->assertJsonValidationErrors('revision');
        $this->step('assign', [...$this->assignment(), 'due_on' => '2026-12-25'])->assertJsonValidationErrors('note');
        $this->step('close', ['note' => 'Sem resposta.'])->assertJsonValidationErrors('operation');
        $this->answer('accept')->assertJsonValidationErrors('operation');
        $this->step('reply', $this->responseFields(), $this->member(['view_ratings', 'edit_ratings']))->assertJsonValidationErrors('owner_id');
        $this->step('reply', $this->responseFields())->assertRedirect();
        $message = Notification::sent($this->site, OperationalNotification::class)->first(fn ($notice) => $notice->payload['key'] === 'quality.rating.reply');
        $this->assertTrue($message->shouldSend($this->site, 'mail'));
        $this->assertStringNotContainsString('confidencial', json_encode($message->payload));
        $publicRevision = $this->rating->refresh()->revision(true);
        $this->step('note', ['note' => 'Análise confidencial.'])->assertRedirect();
        $page = $this->details(true);
        $this->assertSame($publicRevision, $page['rating']['revision']);
        $this->assertSame('2026-12-24', $page['rating']['follow_up_on']);
        $this->assertCount(1, $page['rating']['events']);
        $this->assertSame($this->responseFields()['message'], $page['rating']['events'][0]['message']);
        $this->assertStringNotContainsString('confidencial', json_encode($page));
        $this->assertArrayNotHasKey('owner_id', $page['rating']);
        $this->assertArrayNotHasKey('team', $page);
        $this->step('close', ['note' => 'Revisto', 'contact_attempt' => 'Tentativa'])->assertJsonValidationErrors('contact_attempt');
        $this->answer('accept')->assertRedirect();
        $this->assertFalse($message->shouldSend($this->site, 'mail'));
        $this->answer('request', ['body' => 'Atraso', 'revision' => $publicRevision])->assertJsonValidationErrors('revision');
        $this->step('close', ['note' => 'Entrega e recepção confirmadas.'])->assertRedirect();
        $this->assertSame('closed', $this->rating->refresh()->follow_up_status);
        $this->answer('request', ['body' => 'Faltou o comprovativo.'])->assertRedirect();
        $this->assertSame('active', $this->rating->refresh()->follow_up_status);
        $this->assertNull($this->rating->closed_at);
        $this->assertSame('A entrega demorou.', $this->rating->review);
        $this->assertSame(2, $this->rating->criteria[$this->keys[1]]);
        $this->assertSame(['assign', 'reply', 'note', 'accept', 'close', 'request'], array_column($this->rating->follow_up_events, 'operation'));
    }

    public function test_follow_up_without_a_reply_requires_documented_contact_and_is_overdue_after_its_due_date(): void
    {
        $this->rate();
        $this->step('assign', $this->assignment())->assertRedirect();
        $this->step('reply', $this->responseFields())->assertRedirect();
        $this->step('assign', [...$this->assignment(), 'due_on' => '2026-12-21'])->assertJsonValidationErrors('due_on');
        $this->travel(4)->days();
        $this->get(route('ratings.index', ['scope' => 'overdue']))->assertOk()->assertInertia(fn ($p) => $p->where('queues.overdue', 1)->where('ratings.data.0.id', $this->rating->id));
        $this->step('close', ['note' => 'Revisto'])->assertJsonValidationErrors('contact_attempt');
        $this->step('close', ['note' => 'Evidência verificada', 'contact_attempt' => 'Telefone sem resposta'])->assertRedirect();
        $this->assertStringNotContainsString('Telefone sem resposta', json_encode($this->details(true)));
    }

    public function test_a_survey_can_become_one_portal_complaint_and_only_current_closure_can_be_verified(): void
    {
        $this->rate();
        $this->answer('complaint', ['lab_id' => 999, ...$this->complaintFields()])->assertJsonValidationErrors('lab_id');
        $this->answer('complaint', $this->complaintFields())->assertRedirect();
        $case = Complaint::where('lab_id', $this->lab->id)->sole();
        $this->assertSame($this->rating->refresh()->complaint_id, $case->id);
        $this->assertSame($this->site->id, $case->warehouse_id);
        $this->assertSame($this->site->customer_id, $case->customer_id);
        $this->assertTrue($case->from_portal);
        $this->assertSame($this->rating->reference(), $case->subject_reference);
        $this->assertSame($this->complaintFields()['expected_outcome'], $case->expected_outcome);
        $this->answer('complaint', $this->complaintFields())->assertJsonValidationErrors('operation');
        $this->assertSame(1, CustomerRequest::where('lab_id', $this->lab->id)->count());
        $this->assertSame(route('portal.requests.conversation', $case->related_request_id), $this->details(true)['rating']['complaint']['url']);
        $this->get(route('portal.requests.conversation', $case->related_request_id))->assertOk()->assertInertia(fn ($p) => $p
            ->where('ticket.feedback.url', route('portal.ratings.show', $this->rating)));
        $this->staff()->get(route('complaints.show', $case))->assertOk()->assertInertia(fn ($p) => $p
            ->where('feedback.url', route('ratings.show', $this->rating)));
        $this->step('assign', $this->assignment())->assertRedirect();
        $this->step('close', ['note' => 'Tentativa'])->assertJsonValidationErrors('complaint_revision');
        $step = fn (string $operation, array $fields, ?User $actor = null): TestResponse => $this->staff($actor)->postJson(route('complaints.work', $case), [
            'operation' => $operation, 'revision' => $case->refresh()->revision(), ...$fields,
        ]);
        $reviewer = $this->member(['view_occurrences', 'edit_occurrences']);
        $step('acknowledge', ['assigned_to_id' => $this->operator->id, 'category' => 'delay', 'severity' => 'high', 'response_due_on' => '2026-12-24'])->assertRedirect();
        $step('propose', [
            'investigation' => 'Registos de expedição.', 'outcome' => 'upheld', 'root_cause' => 'Calendário desactualizado.',
            'corrective_action' => 'Alerta diário.', 'response' => 'Confirmamos a entrega.', 'reviewer_id' => $reviewer->id,
        ])->assertRedirect();
        $step('approve', ['independent' => true, 'follow_up_on' => '2026-12-28'], $reviewer)->assertRedirect();
        $this->portal()->postJson(route('portal.requests.complaint', $case->related_request_id), [
            'operation' => 'accept', 'revision' => $case->refresh()->conversationRevision(),
        ])->assertRedirect();
        $step('close', ['closure_basis' => 'accepted', 'reason' => 'Confirmação recebida.'])->assertRedirect();
        $this->step('close', ['note' => 'Recebido.', 'complaint_revision' => str_repeat('0', 64)])->assertJsonValidationErrors('complaint_revision');
        $this->step('close', ['note' => 'Recebido.', 'complaint_revision' => $this->details()['dependency']['revision']])->assertRedirect();
        $source = fn () => app(ReviewDecisionSources::class)->one($this->operator, $this->lab->id, 'rating', $this->rating->id);
        $this->assertTrue($source()['ready']);
        $step('reopen', ['reason' => 'Outro motivo para analisar.', 'response_due_on' => '2026-12-28'])->assertRedirect();
        $this->assertFalse($source()['ready']);
        $this->assertSame('escalated', $this->details(true)['rating']['status']);
        $this->assertTrue($this->details(true)['rating']['linked']);
        $this->staff();
        $this->get(route('ratings.index', ['scope' => 'recheck']))->assertOk()->assertInertia(fn ($p) => $p
            ->where('queues.recheck', 1)->where('ratings.data.0.outdated', true));
        $this->step('reopen', ['note' => 'Reaberta a reclamação', 'due_on' => '2026-12-30'])->assertRedirect();
        $this->assertSame('escalated', $this->rating->refresh()->follow_up_status);
    }

    public function test_account_lab_permissions_and_impersonation_boundaries_are_rechecked(): void
    {
        $this->rate();
        $viewer = $this->member(['view_ratings']);
        $peer = VAPLab::factory()->create();
        $other = $this->member(['view_ratings', 'edit_ratings'], $peer);
        $this->step('assign', $this->assignment(), $viewer)->assertForbidden();
        $this->step('assign', [...$this->assignment(), 'owner_id' => $other->id])->assertJsonValidationErrors('owner_id');
        $this->step('assign', [...$this->assignment(), 'owner_id' => $viewer->id])->assertJsonValidationErrors('owner_id');
        $this->staff($other)->withSession(['active_lab_id' => $peer->id])->get(route('ratings.show', $this->rating))->assertNotFound();
        $this->postJson(route('ratings.work', $this->rating), ['revision' => $this->rating->revision(), 'operation' => 'assign', ...$this->assignment()])->assertNotFound();
        $another = Warehouse::findOrFail(PortalServiceInvitation::factory()->create(['customer_id' => $this->site->customer_id])->warehouse_id);
        $this->portal($another)->get(route('portal.ratings.show', $this->rating))->assertNotFound();
        $this->postJson(route('portal.ratings.respond', $this->rating), ['operation' => 'request', 'body' => 'x', 'revision' => $this->rating->revision(true)])->assertNotFound();
        $this->portal()->withSession(['impersonate' => true])->get(route('portal.ratings.show', $this->rating))->assertForbidden();
        $this->answer('request', ['body' => 'Pedido indevido.'])->assertForbidden();
        $this->step('assign', $this->assignment())->assertForbidden();
        $this->assertSame(0, $this->rating->refresh()->workflow_revision);
        session()->forget('impersonate');
        $this->site->update(['customer_id' => PortalServiceInvitation::factory()->create()->customer_id]);
        $this->portal()->get(route('portal.ratings.show', $this->rating))->assertNotFound();
        $this->get(route('portal.ratings.index'))->assertOk()->assertInertia(fn ($p) => $p->has('responses.data', 0));
    }

    public function test_completed_requests_can_be_invited_once_and_only_by_the_owning_lab(): void
    {
        $ticket = CustomerRequest::create([
            'lab_id' => $this->lab->id, 'customer_id' => $this->site->customer_id, 'warehouse_id' => $this->site->id,
            'reference' => 'REQ-2026-X', 'request_type' => 'general_support', 'title' => 'Envio', 'description' => 'Confirmar envio.',
            'status' => 'pending', 'contact' => '900000000', 'email' => $this->site->email,
        ]);
        $url = route('ratings.requests.invite', $ticket);
        $this->post($url)->assertNotFound();
        $ticket->update(['status' => 'completed']);
        $this->get(route('customerrequests.conversation', $ticket))->assertOk()->assertInertia(fn ($p) => $p->where('ticket.feedback.state', 'invite'));
        $this->postJson(route('ratings.subjects'), ['type' => 'customer_request', 'email' => $this->site->email, 'search' => 'REQ-2026'])->assertOk()->assertJsonPath('0.id', $ticket->id);
        $this->post($url)->assertSessionHasNoErrors()->assertRedirect();
        $this->post($url)->assertSessionHasNoErrors()->assertRedirect();
        $invite = RatingRequest::where('lab_id', $this->lab->id)->sole();
        $this->portal()->get(route('portal.requests.conversation', $ticket))->assertOk()->assertInertia(fn ($p) => $p
            ->where('ticket.feedback.url', route('portal.rating.create', $invite->invitation)));
        $this->get(route('portal.ratings.index'))->assertOk()->assertInertia(fn ($p) => $p->where('invitations.data.0.rateable_id', $ticket->id)
            ->where('invitations.data.0.subject', 'Pedido de serviço · REQ-2026-X'));
        $this->post(route('portal.rating.store', $invite->invitation), ['criteria' => array_fill_keys($this->keys, 2)])->assertSessionHasNoErrors();
        $this->rating = $invite->response;
        $this->assertSame('Pedido de serviço · REQ-2026-X', $this->details(true)['rating']['subject']);
        $this->assertSame('Pedido de serviço · REQ-2026-X', $this->details()['rating']['subject']);
        $this->staff()->get(route('ratings.index', ['search' => $this->site->customer->name]))->assertOk()
            ->assertInertia(fn ($p) => $p->where('ratings.total', 1)->where('ratings.data.0.id', $this->rating->id));
        $this->staff()->get(route('ratings.index', ['search' => $this->site->name]))->assertOk()
            ->assertInertia(fn ($p) => $p->where('ratings.data.0.recipient', $this->site->name)->where('ratings.data.0.minimum', 2)
                ->where('ratings.data.0.subject', 'Pedido de serviço · REQ-2026-X')
                ->where('ratings.data.0.low_criteria.0', 'Comunicação · 2/5'));
        $this->staff($this->member(['view_ratings']))->get(route('ratings.show', $this->rating))->assertOk()
            ->assertInertia(fn ($p) => $p->where('rating.request_url', null)->where('rating.subject', 'Pedido de serviço #'.$ticket->id));
        $this->staff()->post($url)->assertSessionHasErrors('rateable_id');
        $this->portal()->post(route('portal.request.store'), [
            'invitation' => PortalServiceInvitation::where('warehouse_id', $this->site->id)->sole()->token,
            'request_type' => 'complaint', 'title' => 'Anexo em falta', 'description' => 'Não recebi o anexo.',
            'email' => $this->site->email, 'contact' => '900000001', 'complaint_category' => 'report',
            'subject_request_id' => $ticket->id,
        ])->assertSessionHasNoErrors();
        $existing = Complaint::where('subject_request_id', $ticket->id)->sole();
        $this->assertSame([[
            'title' => 'Anexo em falta', 'reference' => $existing->reference(),
            'url' => route('portal.requests.conversation', $existing->related_request_id),
        ]], $this->details(true)['rating']['existing_complaints']);
        $this->assertNull($this->rating->refresh()->complaint_id);
        $this->answer('complaint', $this->complaintFields())->assertRedirect();
        $this->assertSame($ticket->id, $this->rating->refresh()->complaint->subject_request_id);
        $this->assertNotSame($existing->id, $this->rating->complaint_id);
        $this->assertSame([], $this->details(true)['rating']['existing_complaints']);
    }

    public function test_linking_existing_complaints_checks_both_permissions_the_site_current_version_and_unique_association(): void
    {
        $this->rate();
        $submit = function (PortalServiceInvitation $invite): Complaint {
            $this->portal(Warehouse::findOrFail($invite->warehouse_id))->post(route('portal.request.store'), [
                'invitation' => $invite->token, 'request_type' => 'complaint', 'title' => 'Atraso na entrega',
                'description' => 'Não recebi o anexo.', 'email' => 'contacto@example.org', 'contact' => '900000001',
                'complaint_category' => 'delay',
            ])->assertSessionHasNoErrors();

            return Complaint::where('related_request_id', $invite->fresh()->customer_request_id)->sole();
        };
        $same = $submit(PortalServiceInvitation::where('warehouse_id', $this->site->id)->sole());
        $other = $submit(PortalServiceInvitation::factory()->create(['lab_id' => $this->lab->id, 'customer_id' => $this->site->customer_id]));
        $foreign = $submit(PortalServiceInvitation::factory()->create(['warehouse_id' => $this->site->id, 'customer_id' => $this->site->customer_id]));
        $fields = fn (Complaint $case): array => ['note' => 'Conferência interna do mesmo assunto.', 'complaint_id' => $case->id, 'complaint_revision' => $case->revision()];
        $choices = fn (string $term = '', ?User $reader = null): TestResponse => $this->staff($reader)->get(route('ratings.show', [$this->rating, 'term' => $term]), [
            'X-Inertia' => 'true', 'X-Inertia-Version' => Inertia::getVersion(),
            'X-Inertia-Partial-Component' => 'Ratings/Show', 'X-Inertia-Partial-Data' => 'candidates',
        ]);
        $this->assertTrue($this->details()['hasCandidates']);
        $this->assertArrayNotHasKey('candidates', $this->details());
        $choices('Atraso')->assertOk()->assertJsonCount(1, 'props.candidates')->assertJsonPath('props.candidates.0.id', $same->id)
            ->assertJsonMissingPath('props.rating')->assertJsonMissingPath('props.team');
        $choices($same->reference())->assertJsonPath('props.candidates.0.id', $same->id);
        $choices('Entrega urgente')->assertJsonCount(0, 'props.candidates');
        $choices('', $this->member(['view_ratings', 'edit_ratings']))->assertJsonCount(0, 'props.candidates');
        $this->step('link', $fields($same), $this->member(['view_ratings', 'edit_ratings', 'view_occurrences']))->assertForbidden();
        $this->step('link', $fields($other))->assertJsonValidationErrors('complaint_id');
        $this->step('link', $fields($foreign))->assertJsonValidationErrors('complaint_id');
        $this->step('link', [...$fields($same), 'complaint_revision' => str_repeat('0', 64)])->assertJsonValidationErrors('complaint_id');
        $this->step('link', $fields($same))->assertRedirect();
        $card = $this->details(true)['rating'];
        $this->assertSame('escalated', $card['status']);
        $this->assertSame($same->reference(), $card['complaint']['reference']);
        $this->assertStringNotContainsString('Conferência interna', json_encode($card, JSON_UNESCAPED_UNICODE));
        $this->answer('complaint', $this->complaintFields())->assertJsonValidationErrors('operation');
        $this->rate();
        $this->assertFalse($this->details()['hasCandidates']);
        $choices()->assertJsonCount(0, 'props.candidates');
        $this->step('link', $fields($same))->assertJsonValidationErrors('complaint_id');
    }

    public function test_only_integer_scores_can_open_a_case_and_moved_sites_cannot_receive_an_answer(): void
    {
        $invitation = $this->issue();
        foreach ([true, 2.4, ['3'], '3e0'] as $invalid) {
            $this->portal()->postJson(route('portal.rating.store', $invitation->invitation), [
                'criteria' => array_combine($this->keys, [$invalid, 4, 5, 5]),
            ])->assertJsonValidationErrors('criteria.'.$this->keys[0]);
        }
        $this->assertSame('pending', $invitation->refresh()->status);
        $this->rate();
        $revision = $this->rating->revision(true);
        $this->step('assign', $this->assignment())->assertRedirect();
        $this->assertSame($revision, $this->details(true)['rating']['revision']);
        $this->site->forceFill(['email_verified_at' => null])->save();
        $this->assertFalse($this->details()['rating']['can_reply']);
        $this->assertFalse($this->details()['canLink']);
        $this->step('reply', $this->responseFields())->assertJsonValidationErrors('message');
        $this->assertSame('active', $this->rating->refresh()->follow_up_status);
    }

    public function test_staff_and_portal_notices_expire_on_handovers_and_new_responses_but_private_notes_do_not_suppress_delivery(): void
    {
        $this->rate();
        $work = fn (int $revision): OperationalNotification => new OperationalNotification([
            'key' => 'quality.rating.follow_up',
            'context' => ['lab_id' => $this->lab->id, 'rating_id' => $this->rating->id, 'revision' => $revision],
        ]);
        $notice = $work(0);
        $this->assertTrue($notice->shouldSend($this->operator, 'database'));
        $this->step('assign', $this->assignment())->assertRedirect();
        $this->assertFalse($notice->shouldSend($this->operator, 'database'));
        $assignment = $work(1);
        $this->step('note', ['note' => 'Verificar prazo'])->assertRedirect();
        $this->assertTrue($assignment->shouldSend($this->operator, 'database'));
        $other = $this->member(['view_ratings', 'edit_ratings']);
        $this->assertFalse($assignment->shouldSend($other, 'database'));
        $this->step('reply', $this->responseFields())->assertRedirect();
        $reply = Notification::sent($this->site, OperationalNotification::class)->first(fn ($notice) => $notice->payload['key'] === 'quality.rating.reply');
        $this->assertFalse($assignment->shouldSend($this->operator, 'database'));
        $this->assertTrue($reply->shouldSend($this->site, 'mail'));
        $this->step('reply', [...$this->responseFields(), 'message' => 'Nova resposta.'])->assertRedirect();
        $this->assertFalse($reply->shouldSend($this->site, 'mail'));
        $this->answer('request', ['body' => 'Problema ainda presente.'])->assertRedirect();
        $this->step('assign', [...$this->assignment(), 'owner_id' => $other->id])->assertRedirect();
        $notice = $work($this->rating->refresh()->workflow_revision);
        $this->assertTrue($notice->shouldSend($other, 'broadcast'));
        $this->assertFalse($notice->shouldSend($this->operator, 'broadcast'));
        $other->revokePermissionTo('edit_ratings');
        $this->assertFalse($notice->shouldSend($other, 'broadcast'));
    }

    public function test_first_invitation_queue_is_scoped_searchable_and_never_resurfaces_revocations(): void
    {
        $url = route('ratings.index', ['tab' => 'eligible']);
        $ticket = fn (string $suffix, array $fields = []): CustomerRequest => CustomerRequest::create([
            'reference' => 'REQ-2026-'.$suffix, 'lab_id' => $this->lab->id, 'customer_id' => $this->site->customer_id,
            'warehouse_id' => $this->site->id, 'request_type' => 'general_support', 'title' => 'Reenvio de relatório',
            'description' => 'Envio', 'status' => 'completed', 'contact' => '900000000', 'email' => $this->site->email, ...$fields,
        ]);
        $ready = $ticket('029329');
        $ticket('029330', ['status' => 'pending']);
        $ticket('029331', ['request_type' => 'complaint']);
        $ticket('029332', ['lab_id' => VAPLab::factory()->create()->id]);
        $this->get($url)->assertOk()->assertInertia(fn ($p) => $p->has('eligible.data', 1)
            ->where('eligible.data.0.id', $ready->id)->missing('eligible.data.0.email')->missing('eligible.data.0.description'));
        $this->get($url.'&search=029329')->assertOk()->assertInertia(fn ($p) => $p->where('eligible.total', 1));
        $this->get($url.'&search=029330')->assertOk()->assertInertia(fn ($p) => $p->where('eligible.total', 0));
        $this->staff($this->member(['view_ratings', 'add_ratings']))->get($url)->assertForbidden();
        $this->staff($this->member(['view_ratings', 'view_customer_requests']))->get($url)->assertForbidden();
        $this->staff()->post(route('ratings.requests.invite', $ready), ['return_to' => 'eligible', 'search' => '029329'])
            ->assertRedirect($url.'&search=029329');
        $this->get($url)->assertOk()->assertInertia(fn ($p) => $p->where('eligible.total', 0));
        $invitation = RatingRequest::where('lab_id', $this->lab->id)->sole();
        $this->post(route('ratings.invitations.revoke', $invitation->invitation), ['return_to' => 'invitations'])
            ->assertRedirect(route('ratings.index', ['tab' => 'invitations']));
        $this->get($url)->assertOk()->assertInertia(fn ($p) => $p->where('eligible.total', 0));
        $this->portal()->get(route('portal.ratings.index'))->assertOk()->assertInertia(fn ($p) => $p->where('invitations.total', 0));
    }

    public function test_upgrade_rebuilds_scores_from_historical_answers_and_protects_follow_up_history(): void
    {
        $this->travelTo(Carbon::parse('2026-03-26 13:15'));
        $low = $this->rate();
        $happy = $this->rate([4, 4, 4, 5]);
        $internal = app(SubmitRating::class)->internal($this->lab->id, $this->operator->id, 'service', 0, [
            'criteria' => array_fill_keys($this->keys, 1),
        ]);
        $this->travelTo(Carbon::parse('2026-12-21 10:00'));
        $migration = require database_path('migrations/2026_12_21_230728_extend_ratings_for_customer_satisfaction.php');
        $migration->down();
        $migration->up();
        $this->assertSame(4.25, $low->refresh()->average());
        $this->assertSame('open', $low->follow_up_status);
        $this->assertSame(2, $low->lowest_score);
        $this->assertSame('2026-04-02', $low->due_on->toDateString());
        $this->assertSame('logged', $happy->refresh()->follow_up_status);
        $this->assertSame('logged', $internal->refresh()->follow_up_status);
        $this->assertNull($internal->due_on);
        $this->assertSame(1.0, $internal->average());
        $this->assertSame('A entrega demorou.', $low->review);
        $this->rating = $low;
        $this->answer('request', ['body' => 'Ainda aguardo uma resposta.'])->assertRedirect();
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Retain customer follow-up history');
        $migration->down();
    }
}
