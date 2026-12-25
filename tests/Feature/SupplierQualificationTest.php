<?php

namespace Tests\Feature;

use App\Jobs\CheckSupplierAssessmentDeadlines;
use App\Models\InventoryItemSupplier;
use App\Models\InventorySupplierAssessment;
use App\Models\Permission;
use App\Models\User;
use App\Models\VAPLab;
use App\Models\VAPNonConformity;
use App\Notifications\OperationalNotification;
use App\Services\SupplierConnections;
use App\Services\SupplierQualification;
use App\Support\QualityAgenda;
use App\Support\SupplierAssessmentNotifier;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class SupplierQualificationTest extends TestCase
{
    use DatabaseTransactions;

    private const ALL = ['view_isuppliers', 'add_isuppliers', 'edit_isuppliers', 'delete_isuppliers', 'restore_isuppliers'];

    private VAPLab $lab;

    private InventoryItemSupplier $supplier;

    private User $author;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->lab = VAPLab::factory()->create();
        $this->supplier = InventoryItemSupplier::create(['name' => fake()->company(), 'address' => 'Luanda', 'currency' => 'AOA']);
        $this->author = $this->member();
        $this->actingAs($this->author)->withSession(['active_lab_id' => $this->lab->id]);
    }

    /** @param list<string> $permissions */
    private function member(array $permissions = self::ALL, ?VAPLab $lab = null): User
    {
        $user = User::factory()->create(['is_active' => true, 'email_verified_at' => now()]);
        foreach ($permissions as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        DB::table('lab_user')->insert(['lab_id' => ($lab ?? $this->lab)->id, 'user_id' => $user->id]);

        return $user;
    }

    private function input(array $changes = []): array
    {
        return [
            'operation' => 'submit', 'context_lab_id' => $this->lab->id,
            'inventory_item_supplier_id' => $this->supplier->id, 'assessment_date' => today()->toDateString(),
            'owner_id' => $this->author->id, 'supply_scopes' => ['supply', 'maintenance'],
            'scope_notes' => 'Consumíveis e reparações de balanças.', 'risk_level' => 'medium', 'status' => 'approved',
            'next_review_at' => today()->addMonths(6)->toDateString(), 'delivery_score' => 3, 'quality_score' => 5,
            'compliance_score' => 4, 'responsiveness_score' => 4, 'evidence_reference' => 'Arquivo 78 · Declaração de conformidade',
            ...$changes,
        ];
    }

    private function submit(array $changes = []): InventorySupplierAssessment
    {
        $this->post(route('supplier-assessments.store'), $this->input($changes))->assertSessionHasNoErrors()->assertRedirect();

        return $this->supplier->assessments()->where('lab_id', $this->lab->id)->latest('id')->firstOrFail();
    }

    private function step(InventorySupplierAssessment $assessment, string $step = 'decide', array $changes = []): TestResponse
    {
        return $this->post(route('supplier-assessments.review', $assessment), [
            'context_lab_id' => $this->lab->id, 'revision' => $assessment->refresh()->revision(),
            'operation' => $step, 'reason' => 'Evidência confirmada pelo responsável.', 'confirmed' => true, ...$changes,
        ]);
    }

    private function card(): array
    {
        return app(SupplierQualification::class)->cards($this->lab->id, [$this->supplier->id])[$this->supplier->id];
    }

    public function test_proposal_return_correction_independent_approval_and_controlled_dossier(): void
    {
        Storage::fake('local');
        $reviewer = $this->member(['view_isuppliers', 'edit_isuppliers']);
        $foreign = $this->member(self::ALL, VAPLab::factory()->create());
        $content = '%PDF-1.4 evidencia de qualificação';
        $assessment = $this->submit([
            'attachments' => [UploadedFile::fake()->createWithContent('origem.pdf', $content)], 'evidence_reference' => null,
            'total_score' => 100, 'is_active' => true, 'approved_supplier' => true, 'reviewed_by_id' => $foreign->id,
        ]);
        $this->assertSame(80, $assessment->total_score);
        $this->assertFalse($assessment->is_active);
        $this->assertFalse($assessment->approved_supplier);
        $this->assertNull($assessment->reviewed_by_id);
        $this->assertSame('pending', $assessment->phase);
        $this->assertNotNull($this->card()['blocked']['supply']);
        Notification::assertSentTo($reviewer, OperationalNotification::class);
        Notification::assertNotSentTo($foreign, OperationalNotification::class);
        $file = $assessment->evidence_snapshot['files'][0];
        $this->get(route('supplier-assessments.evidence', [$assessment, $file['id']]))->assertOk()->assertStreamedContent($content);
        $this->step($assessment)->assertSessionHasErrors('operation');
        $this->post(route('supplier-assessments.store'), $this->input())->assertSessionHasErrors('inventory_item_supplier_id');
        $original = $assessment->revision();
        $this->actingAs($reviewer);
        $this->step($assessment, 'return')->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($this->author);
        $corrected = $this->input(['revision' => $assessment->refresh()->revision(), 'keep_files' => true, 'evidence_reference' => null, 'delivery_score' => 4]);
        $this->put(route('supplier-assessments.update', $assessment), [...$corrected, 'revision' => $original])->assertSessionHasErrors('revision');
        $this->put(route('supplier-assessments.update', $assessment), $corrected)->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($reviewer);
        $this->step($assessment, 'decide', ['confirmed' => false])->assertSessionHasErrors('confirmed');
        $this->step($assessment)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('decided', $assessment->refresh()->phase);
        $this->assertSame($this->author->id, $assessment->assessed_by_user_id);
        $this->assertSame($reviewer->id, $assessment->reviewed_by_id);
        $this->assertTrue($assessment->approved_supplier);
        $this->assertSame($file['id'], $assessment->evidence_snapshot['files'][0]['id']);
        $this->assertSame(['submit', 'return', 'submit', 'decide'], array_column($assessment->history, 'operation'));
        $this->assertSame(85, $this->card()['current']['total_score']);
        $this->assertNull($this->card()['blocked']['maintenance']);
        $this->assertNotNull($this->card()['blocked']['calibration']);
        $this->get(SupplierConnections::url($this->supplier->id, $assessment->id))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('assessments.0.revision', $assessment->revision())->where('assessments.0.history.3.by', $reviewer->name)
            ->where('supplier.qualification.current.id', $assessment->id)->where('can.add', false)->where('can.edit', true));
        $this->get(route('supplier-assessments.pdf', $assessment))->assertOk()->assertDownload();
        $this->step($assessment)->assertSessionHasErrors('operation');
        $this->put(route('supplier-assessments.update', $assessment), $this->input([
            'revision' => $assessment->revision(), 'previous_revision' => $assessment->revision(),
        ]))->assertSessionHasErrors('revision');
        $this->assertDatabaseHas('activity_log', ['subject_id' => $assessment->id, 'log_name' => InventorySupplierAssessment::LOG, 'event' => 'decide']);
    }

    public function test_conditional_follow_up_is_tracked_until_verified_and_a_hold_needs_a_new_decision(): void
    {
        $reviewer = $this->member();
        $assessment = $this->submit(['status' => 'conditional', 'gaps' => 'Documento a renovar',
            'follow_up_actions' => 'Juntar comprovativo actualizado.', 'follow_up_due_at' => today()->toDateString()]);
        $this->actingAs($reviewer);
        $this->step($assessment)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('open', $assessment->refresh()->action_state);
        $this->assertNull($this->card()['blocked']['supply']);
        $this->travel(1)->days();
        $this->assertNotNull($this->card()['blocked']['supply']);
        $this->actingAs($this->author);
        $this->step($assessment, 'implement')->assertRedirect()->assertSessionHasNoErrors();
        $this->step($assessment, 'verify')->assertSessionHasErrors('operation');
        $this->actingAs($reviewer);
        $this->step($assessment, 'revise')->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('open', $assessment->refresh()->action_state);
        $this->actingAs($this->author);
        $this->step($assessment, 'implement')->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($reviewer);
        $this->step($assessment, 'verify')->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('verified', $assessment->refresh()->action_state);
        $this->assertNull($this->card()['blocked']['supply']);
        $this->step($assessment, 'hold')->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNotNull($this->card()['blocked']['supply']);
        $this->actingAs($this->author);
        $next = $this->submit(['previous_revision' => $assessment->refresh()->revision()]);
        $this->assertNotNull($this->card()['blocked']['supply']);
        $this->assertSame($assessment->id, $next->previous_id);
        $this->actingAs($reviewer);
        $this->step($next)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNotNull($assessment->refresh()->held_at);
        $this->assertNull($this->card()['blocked']['supply']);
        $this->assertSame($next->id, $this->card()['current']['id']);
        $this->step($assessment, 'hold')->assertSessionHasErrors('operation');
    }

    public function test_review_rechecks_evidence_supplier_and_validity_and_keeps_stale_entries_pending(): void
    {
        Storage::fake('local');
        $assessment = $this->submit(['attachments' => [UploadedFile::fake()->createWithContent('certificado.pdf', '%PDF-1.4 log')],
            'next_review_at' => today()->addDay()->toDateString()]);
        $file = $assessment->getFirstMedia('attachments');
        Storage::disk('local')->put($file->getPathRelativeToRoot(), '%PDF-1.4 ilegível');
        $this->step($assessment)->assertConflict();
        $this->get(route('supplier-assessments.evidence', [$assessment, $file]))->assertConflict();
        Storage::disk('local')->put($file->getPathRelativeToRoot(), '%PDF-1.4 log');
        $this->supplier->update(['name' => 'Novo nome']);
        $this->get(SupplierConnections::url($this->supplier->id))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('decisionIssue', fn (string $issue): bool => str_contains($issue, 'mudaram')));
        $this->step($assessment)->assertSessionHasErrors('operation');
        $this->supplier->update(['name' => $assessment->evidence_snapshot['name']]);
        $this->travel(1)->days();
        $this->step($assessment)->assertSessionHasErrors('operation');
        $this->assertSame('pending', $assessment->refresh()->phase);
    }

    public function test_new_submissions_validate_scope_scores_owner_restrictions_and_lab_and_block_impersonation(): void
    {
        $other = VAPLab::factory()->create();
        $foreign = $this->member(self::ALL, $other);
        $url = route('supplier-assessments.store');
        $this->post($url, $this->input(['supply_scopes' => ['unknown'], 'delivery_score' => 6, 'responsiveness_score' => null,
            'assessment_date' => today()->addDay()->toDateString(), 'next_review_at' => today()->toDateString(),
            'context_lab_id' => $other->id, 'scope_notes' => '', 'status' => 'conditional',
        ]))->assertSessionHasErrors(['supply_scopes.0', 'delivery_score', 'responsiveness_score', 'assessment_date', 'next_review_at', 'scope_notes',
            'context_lab_id', 'gaps', 'follow_up_actions', 'follow_up_due_at']);
        $this->post($url, $this->input(['status' => 'conditional', 'risk_level' => 'critical', 'gaps' => 'Falta técnica',
            'follow_up_due_at' => today()->addWeek()->toDateString(), 'follow_up_actions' => 'Solicitar revisão', 'evidence_reference' => null,
        ]))->assertSessionHasErrors(['status', 'evidence_reference']);
        $this->post($url, $this->input(['corrective_actions' => 'Substituição do artigo.']))->assertSessionHasErrors(['follow_up_actions', 'follow_up_due_at']);
        $this->post($url, $this->input(['owner_id' => $foreign->id]))->assertSessionHasErrors('owner_id');
        $this->post($url, $this->input(['owner_id' => $this->member(['view_isuppliers'])->id]))->assertSessionHasErrors('owner_id');
        $this->withSession(['impersonate' => 7])->post($url, $this->input())->assertForbidden();
        $this->assertSame(0, $this->supplier->assessments()->count());
    }

    public function test_draft_is_inactive_and_can_be_cancelled_but_never_erased_or_approved_directly(): void
    {
        $assessment = $this->submit(['operation' => 'draft', 'next_review_at' => null, 'delivery_score' => null, 'owner_id' => null]);
        $this->assertNull($this->card()['current']);
        $this->step($assessment)->assertSessionHasErrors('operation');
        $this->delete(route('supplier-assessments.destroy', $assessment), [
            'context_lab_id' => $this->lab->id, 'revision' => $assessment->revision(),
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('cancelled', $assessment->refresh()->phase);
        $this->assertFalse($assessment->trashed());
        $this->assertSame(['draft', 'cancel'], array_column($assessment->history, 'operation'));
        $this->put(route('supplier-assessments.update', $assessment), $this->input(['revision' => $assessment->revision()]))
            ->assertSessionHasErrors('revision');
        $this->submit();
        $this->assertSame(2, $this->supplier->assessments()->count());
    }

    public function test_the_same_day_decision_wins_and_a_pending_renewal_neither_supersedes_nor_removes_expiry(): void
    {
        $first = $this->submit(['next_review_at' => today()->addDays(2)->toDateString()]);
        $this->step($first)->assertRedirect()->assertSessionHasNoErrors();
        $first->refresh();
        $this->post(route('supplier-assessments.store'), $this->input())->assertSessionHasErrors('revision');
        $second = $this->submit(['previous_revision' => $first->revision(), 'next_review_at' => today()->addDays(3)->toDateString()]);
        $this->assertSame($first->id, $this->card()['current']['id']);
        $this->step($second)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame($second->id, $this->card()['current']['id']);
        $third = $this->submit(['previous_revision' => $second->refresh()->revision()]);
        Notification::fake();
        app(CheckSupplierAssessmentDeadlines::class)->handle(app(SupplierAssessmentNotifier::class));
        Notification::assertSentToTimes($this->author, OperationalNotification::class, 1);
        $this->travel(3)->days();
        $this->assertNull($this->card()['reason']);
        $this->travel(1)->days();
        $this->assertNotNull($this->card()['reason']);
        $this->assertSame($second->id, $this->card()['current']['id']);
        $this->assertSame('pending', $third->phase);
        $agenda = collect(app(QualityAgenda::class)->items($this->author, $this->lab->id))->where('tool', 'suppliers');
        $this->assertSame($third->reference(), $agenda->sole()['reference']);
        $this->assertSame(SupplierConnections::url($this->supplier->id, $third->id), $agenda->sole()['url']);
    }

    public function test_bookmarks_evidence_and_reviews_are_confined_to_the_active_lab_and_role(): void
    {
        $assessment = $this->submit();
        $reader = $this->member(['view_isuppliers']);
        $this->actingAs($reader);
        $this->get(SupplierConnections::url($this->supplier->id))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('can.add', false)->where('can.edit', false)->where('can.cancel', false)->has('people', 0));
        $this->step($assessment)->assertForbidden();
        $this->actingAs($this->member([]));
        $this->get(SupplierConnections::url($this->supplier->id))->assertForbidden();
        $this->get(route('supplier-assessments.pdf', $assessment))->assertForbidden();
        $other = VAPLab::factory()->create();
        $this->actingAs($this->member(self::ALL, $other))->withSession(['active_lab_id' => $other->id]);
        $this->get(SupplierConnections::url($this->supplier->id))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('assessments', 0)->where('supplier.qualification.pending', null));
        $this->get(SupplierConnections::url($this->supplier->id, $assessment->id))->assertNotFound();
        $this->get(route('supplier-assessments.pdf', $assessment))->assertNotFound();
        $this->get(route('supplier-assessments.evidence', [$assessment, 1]))->assertNotFound();
        $this->step($assessment)->assertNotFound();
    }

    public function test_directory_can_open_a_qualification_and_cannot_archive_unfinished_work_or_be_changed_via_get(): void
    {
        $name = 'Fornecedor '.fake()->uuid();
        $this->post(route('isuppliers.store'), ['name' => $name, 'address' => 'Luanda', 'qualify' => true])
            ->assertRedirect()->assertSessionHasNoErrors();
        $supplier = InventoryItemSupplier::where('name', $name)->sole();
        $gate = app(SupplierQualification::class);
        $this->assertNotNull($gate->cards($this->lab->id, [$supplier->id])[$supplier->id]['reason']);
        $this->assertNull($this->card()['reason']);
        $this->get(route('isuppliers.index', ['search' => $name]))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('record.data.0.qualification.url', SupplierConnections::url($supplier->id)));
        $this->submit();
        $archive = route('isuppliers.destroy');
        $this->get($archive)->assertStatus(405);
        $this->delete($archive, ['recordIds' => [$supplier->id, $this->supplier->id]])->assertSessionHasErrors('recordIds');
        $this->assertFalse($supplier->refresh()->trashed());
        $this->delete($archive, ['recordIds' => [$supplier->id]])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertTrue($supplier->refresh()->trashed());
        $this->post(route('isuppliers.restore'), ['recordIds' => [$supplier->id]])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertFalse($supplier->refresh()->trashed());
        $this->withSession(['impersonate' => 87])->delete($archive, ['recordIds' => [$supplier->id]])->assertForbidden();
    }

    public function test_a_change_of_identity_requires_reassessment_and_keeps_the_signed_name(): void
    {
        $assessment = $this->submit();
        $this->step($assessment)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNull($this->card()['reason']);
        $this->put(route('isuppliers.update', $this->supplier), ['name' => fake()->uuid(), 'address' => 'Nova morada'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNotNull($this->card()['reason']);
        $this->assertSame($this->supplier->name, $assessment->refresh()->evidence_snapshot['name']);
        $renewed = $this->submit(['previous_revision' => $assessment->revision()]);
        $this->step($renewed)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNull($this->card()['reason']);
    }

    public function test_delayed_alerts_follow_the_correct_person_permission_and_current_decision(): void
    {
        $reviewer = $this->member(['view_isuppliers', 'edit_isuppliers']);
        $buyer = $this->member(['view_iorders']);
        $assessment = $this->submit(['next_review_at' => today()->addDays(3)->toDateString()]);
        $review = Notification::sent($reviewer, OperationalNotification::class)->sole();
        $this->assertTrue($review->shouldSend($reviewer, 'database'));
        Notification::assertNotSentTo($buyer, OperationalNotification::class);
        $reviewer->revokePermissionTo('edit_isuppliers');
        $this->assertFalse($review->shouldSend($reviewer, 'database'));
        $reviewer->givePermissionTo('edit_isuppliers');
        $this->actingAs($reviewer);
        $this->step($assessment, 'return')->assertRedirect()->assertSessionHasNoErrors();
        $this->assertFalse($review->shouldSend($reviewer, 'database'));
        $feedback = Notification::sent($this->author, OperationalNotification::class)->sole();
        $this->assertTrue($feedback->shouldSend($this->author, 'database'));
        $this->assertSame('A corrigir', $feedback->payload['context']['status']);
        $this->actingAs($this->author)->put(route('supplier-assessments.update', $assessment), $this->input([
            'revision' => $assessment->refresh()->revision(), 'next_review_at' => today()->addDays(3)->toDateString(),
        ]))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertFalse($feedback->shouldSend($this->author, 'database'));
        $this->actingAs($reviewer);
        $this->step($assessment)->assertRedirect()->assertSessionHasNoErrors();
        $decision = Notification::sent($this->author, OperationalNotification::class)->last();
        $this->assertTrue($decision->shouldSend($this->author, 'database'));
        $this->assertSame('Aprovado', $decision->payload['context']['status']);
        app(CheckSupplierAssessmentDeadlines::class)->handle(app(SupplierAssessmentNotifier::class));
        $due = Notification::sent($buyer, OperationalNotification::class)->sole();
        $this->assertTrue($due->shouldSend($buyer, 'database'));
        $this->assertSame(route('vap-inventory.orders.index', ['supplier_id' => $this->supplier->id]), $due->payload['context']['document_url']);
        $this->actingAs($this->author);
        $renewal = $this->submit(['previous_revision' => $assessment->refresh()->revision()]);
        $this->assertTrue($due->shouldSend($buyer, 'database'));
        $this->actingAs($reviewer);
        $this->step($renewal)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertFalse($due->shouldSend($buyer, 'database'));
        $this->assertFalse($decision->shouldSend($this->author, 'database'));
    }

    public function test_a_resolved_case_still_needs_verification_and_legacy_closed_cases_do_not_block_renewal(): void
    {
        $decision = $this->submit(['status' => 'conditional', 'gaps' => 'Verificar embalagem',
            'follow_up_actions' => 'Rever acondicionamento', 'follow_up_due_at' => today()->addDays(3)->toDateString()]);
        $this->step($decision)->assertRedirect()->assertSessionHasNoErrors();
        $case = VAPNonConformity::create([
            'lab_id' => $this->lab->id, 'nc_number' => fake()->uuid(), 'title' => 'Dano na recepção', 'description' => 'Acondicionamento deficiente',
            'reported_by' => $this->author->name, 'reported_at' => now(), 'status' => 'resolved', 'severity' => 'critical', 'category' => 'quality',
        ]);
        $case->qualification_supplier_id = $this->supplier->id;
        $case->supplier_assessment_id = $decision->id;
        $case->save();
        $this->step($decision, 'implement')->assertRedirect()->assertSessionHasNoErrors();
        $this->get(SupplierConnections::url($this->supplier->id))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('awaitingCases', [$decision->id])->where('activity.cases', []));
        $this->step($decision, 'verify')->assertSessionHasErrors('operation');
        $this->assertNotNull($this->card()['blocked']['maintenance']);
        $this->assertSame('verification', $decision->refresh()->action_state);
        $case->update(['verified_at' => now()]);
        $this->step($decision, 'verify')->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNull($this->card()['blocked']['maintenance']);
        $case->update(['status' => 'in_progress', 'severity' => 'high', 'verified_at' => null]);
        $this->assertNotNull($this->card()['warning']);
        $renew = $this->submit(['previous_revision' => $decision->refresh()->revision()]);
        $this->get(SupplierConnections::url($this->supplier->id))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('decisionIssue', fn (string $issue): bool => str_contains($issue, 'graves')));
        $this->step($renew)->assertSessionHasErrors('operation');
        $case->update(['status' => 'closed', 'severity' => 'critical']);
        $this->assertNull($this->card()['blocked']['maintenance']);
        $this->step($renew)->assertSessionHasErrors('operation');
        $this->step($renew, 'return')->assertRedirect()->assertSessionHasNoErrors();
        $this->put(route('supplier-assessments.update', $renew), $this->input([
            'revision' => $renew->refresh()->revision(), 'previous_revision' => $decision->revision(),
        ]))->assertRedirect()->assertSessionHasNoErrors();
        $this->get(SupplierConnections::url($this->supplier->id))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('decisionIssue', null)->where('awaitingCases', []));
        $this->step($renew)->assertRedirect()->assertSessionHasNoErrors();
    }

    public function test_losing_authority_during_a_save_rolls_back_the_decision_events_files_and_notifications(): void
    {
        Storage::fake('local');
        $reviewer = $this->member();
        $record = $this->submit();
        $before = $record->getRawOriginal();
        $event = 'eloquent.updated: '.InventorySupplierAssessment::class;
        Notification::fake();
        $this->actingAs($reviewer);
        Event::listen($event, function () use ($reviewer): void {
            DB::table('lab_user')->where('lab_id', $this->lab->id)->where('user_id', $reviewer->id)->delete();
        });
        try {
            $this->step($record)->assertForbidden();
        } finally {
            Event::forget($event);
        }
        $this->assertSame($before, $record->refresh()->getRawOriginal());
        $this->assertDatabaseHas('lab_user', ['lab_id' => $this->lab->id, 'user_id' => $reviewer->id]);
        Notification::assertNothingSent();

        $this->step($record)->assertRedirect()->assertSessionHasNoErrors();
        $before = $record->refresh()->getRawOriginal();
        Notification::fake();
        Event::listen($event, function () use ($reviewer): void {
            DB::table('lab_user')->where('lab_id', $this->lab->id)->where('user_id', $reviewer->id)->delete();
        });
        try {
            $this->step($record, 'hold', ['attachments' => [UploadedFile::fake()->createWithContent('aviso.pdf', '%PDF-1.4 aviso')]])->assertForbidden();
        } finally {
            Event::forget($event);
        }
        $this->assertSame($before, $record->refresh()->getRawOriginal());
        $this->assertCount(0, $record->media);
        $this->assertSame([], Storage::disk('local')->allFiles('quality-evidence'));
        Notification::assertNothingSent();
    }
}
