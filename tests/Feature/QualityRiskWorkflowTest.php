<?php

namespace Tests\Feature;

use App\Models\AuditCheck;
use App\Models\InternalAudit;
use App\Models\ISOActivityLog;
use App\Models\ManagementReview;
use App\Models\ManagementReviewDecision;
use App\Models\QualityRisk;
use App\Models\QualityRiskMeasure;
use App\Models\Role;
use App\Models\User;
use App\Models\VAPLab;
use App\Models\VAPNonConformity;
use App\Notifications\OperationalNotification;
use App\Services\RiskConnections;
use App\Support\QualityAgenda;
use Database\Seeders\QualityRiskMeasureSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;
use Tests\Concerns\ExercisesCorrectiveActions;
use Tests\TestCase;

class QualityRiskWorkflowTest extends TestCase
{
    use DatabaseTransactions, ExercisesCorrectiveActions {
        ExercisesCorrectiveActions::setUp as protected prepare;
    }

    private User $owner;

    private QualityRisk $risk;

    protected function setUp(): void
    {
        $this->prepare();
        $this->travelTo(Carbon::parse('2026-12-20 11:00:00'));
        Role::findOrCreate('admin', 'web');
        $this->operator->givePermissionTo(Permission::findOrCreate(QualityRisk::MANAGE, 'web'));
        $this->owner = $this->member(['view_occurrences']);
    }

    /** @return array<string,mixed> */
    private function fields(): array
    {
        return [
            'kind' => 'risk', 'area' => 'data', 'title' => 'Circulação de versões obsoletas',
            'likelihood' => 4, 'impact' => 5, 'basis' => 'Foram detectadas duas cópias obsoletas.',
            'target_likelihood' => 1, 'target_impact' => 4, 'treatment' => 'mitigate', 'plan' => 'Rever a distribuição.',
            'criterion' => 'Todas as cópias em uso correspondem à revisão aprovada.', 'owner_id' => $this->owner->id,
            'due_at' => '2026-12-24', 'verify_on' => '2026-12-31', 'review_interval_months' => 3,
        ];
    }

    /** @param array<string,mixed> $values */
    private function createRisk(array $values = []): QualityRisk
    {
        $this->postJson(route('risks.store'), ['context_lab_id' => $this->lab->id, ...$this->fields(), ...$values])->assertRedirect();

        return $this->risk = QualityRisk::query()->where('lab_id', $this->lab->id)->latest('id')->firstOrFail();
    }

    /** @param array<string,mixed> $input */
    private function act(string $operation, array $input = []): TestResponse
    {
        return $this->postJson(route('risks.treatment', $this->risk), [
            'context_lab_id' => $this->lab->id, 'revision' => $this->risk->fresh()->revision(), 'operation' => $operation,
            'note' => 'Conferidas as cópias com a equipa.', ...$input,
        ]);
    }

    /** @param array<string,mixed> $input */
    private function change(array $input): TestResponse
    {
        return $this->putJson(route('risks.update', $this->risk), [
            'context_lab_id' => $this->lab->id, 'revision' => $this->risk->fresh()->revision(),
            ...$this->risk->fresh()->only(['title', 'area', 'kind']), ...$input,
        ]);
    }

    /** @return array<string,mixed> */
    private function page(): array
    {
        return data_get($this->get(route('risks.show', $this->risk))->assertOk()->viewData('page'), 'props');
    }

    /** @return array<string,mixed> */
    private function source(string $type, int $id, bool $required = true): array
    {
        $entry = app(RiskConnections::class)->source($this->operator, $this->lab->id, $type, $id);
        $this->assertNotNull($entry);

        return ['source_type' => $type, 'source_id' => $id, 'source_stamp' => $entry['stamp'], 'await_resolution' => $required];
    }

    /** @param array<string,mixed> $extra */
    private function checkRisk(array $extra = []): TestResponse
    {
        return $this->act('verify', ['likelihood' => 1, 'impact' => 4, ...$extra]);
    }

    public function test_identification_can_precede_the_first_rating_and_every_rating_advances_the_revision(): void
    {
        $body = ['context_lab_id' => $this->lab->id, 'kind' => 'risk', 'title' => 'Alteração de versões', 'area' => 'data'];
        $this->postJson(route('risks.store'), $body)->assertJsonValidationErrors(['likelihood', 'impact']);
        $this->postJson(route('risks.store'), [...$body, 'assess_later' => true, 'impact' => 2])->assertJsonValidationErrors('impact');
        $this->postJson(route('risks.store'), [...$body, 'assess_later' => true])->assertRedirect();
        $this->risk = QualityRisk::query()->where('lab_id', $this->lab->id)->sole();
        $this->assertSame([], $this->page()['ratings']);
        $this->get(route('risks.index', ['queue' => 'assess', 'q' => 'alteracao']))->assertInertia(fn (Assert $p) => $p
            ->where('risks.0.level', 'unrated')->where('risks.0.score', null)->where('risks.0.stage', 'assess'));
        $this->act('implement')->assertJsonValidationErrors('operation');
        $rate = fn (string $revision): TestResponse => $this->postJson(route('risks.rate', $this->risk), [
            'context_lab_id' => $this->lab->id, 'revision' => $revision, 'likelihood' => 5, 'impact' => 4, 'note' => 'Revisão documental.',
        ]);
        $rate($this->risk->revision())->assertRedirect();
        $revision = $this->risk->fresh()->revision();
        $rate($revision)->assertRedirect();
        $rate($revision)->assertJsonValidationErrors('revision');
        $this->assertCount(2, $this->page()['ratings']);
        $this->assertSame('plan', $this->page()['risk']['stage']);
    }

    public function test_implementation_and_verification_have_separate_evidence_and_respect_roles_and_the_target(): void
    {
        $reviewer = $this->member([QualityRisk::MANAGE]);
        $this->createRisk(['reviewer_id' => $reviewer->id]);
        $this->assertSame($this->fields()['basis'], $this->page()['ratings'][0]['note']);
        $this->checkRisk()->assertJsonValidationErrors('operation');
        $this->act('implement', ['note' => ' '])->assertJsonValidationErrors('note');
        $this->actingAs($this->member(['view_occurrences']))->act('implement')->assertForbidden();
        $this->actingAs($this->owner)->act('implement')->assertRedirect();
        $this->assertSame('verify', $this->page()['risk']['stage']);
        $this->assertNull($this->risk->fresh()->verified_at);
        $this->checkRisk()->assertForbidden();
        $this->actingAs($this->operator)->checkRisk()->assertForbidden();
        $this->actingAs($reviewer)->checkRisk(['likelihood' => 3, 'close' => true])->assertJsonValidationErrors('impact');
        $this->assertCount(1, $this->page()['ratings']);
        $this->checkRisk()->assertRedirect();
        $this->assertSame('monitor', $this->page()['risk']['stage']);
        $this->assertSame('2027-03-20', $this->page()['risk']['next_review_at']);
        $this->assertSame(['verify', 'implement'], array_column($this->page()['risk']['events'], 'operation'));
        $this->assertSame([20, 4], [$this->page()['risk']['before'], $this->page()['risk']['score']]);
        $this->act('implement')->assertJsonValidationErrors('operation');
        $this->postJson(route('risks.rate', $this->risk), [
            'revision' => $this->risk->fresh()->revision(), 'context_lab_id' => $this->lab->id, 'likelihood' => 4, 'impact' => 4, 'note' => 'Recorrência.',
        ])->assertRedirect();
        $this->assertSame('rework', $this->page()['risk']['stage']);
        $this->assertNull($this->risk->fresh()->verified_at);
    }

    public function test_a_failed_effectiveness_check_reschedules_treatment_and_cannot_be_closed_by_rating(): void
    {
        $this->createRisk();
        $this->act('implement')->assertRedirect();
        $retry = ['likelihood' => 4, 'impact' => 4, 'due_at' => '2026-12-28', 'verify_on' => '2027-01-03'];
        $this->act('rework', [...$retry, 'verify_on' => '2026-12-26'])->assertJsonValidationErrors('verify_on');
        $this->act('rework', $retry)->assertRedirect();
        $this->assertNull($this->risk->fresh()->plan_done_at);
        $this->assertSame('2026-12-28', $this->page()['risk']['deadline']);
        $this->get(route('risks.index', ['queue' => 'rework']))->assertInertia(fn (Assert $p) => $p->has('risks', 1));
        $this->postJson(route('risks.rate', $this->risk), [
            'revision' => $this->risk->fresh()->revision(), 'context_lab_id' => $this->lab->id,
            'likelihood' => 1, 'impact' => 1, 'note' => 'Reavaliação', 'close' => true, 'plan_done' => true,
        ])->assertJsonValidationErrors(['close', 'plan_done']);
        $this->checkRisk()->assertJsonValidationErrors('operation');
        $this->act('implement')->assertRedirect();
        $this->checkRisk(['close' => true])->assertRedirect();
        $this->assertSame('closed', $this->risk->fresh()->status);
        $this->act('note')->assertJsonValidationErrors('revision');
        $this->postJson(route('risks.reopen', $this->risk), [
            'revision' => $this->risk->fresh()->revision(), 'context_lab_id' => $this->lab->id, 'note' => 'Nova evidência.',
        ])->assertRedirect();
        $this->assertSame('verify', $this->page()['risk']['stage']);
        $this->assertCount(3, $this->page()['ratings']);
        $this->assertNull($this->risk->fresh()->verified_at);
    }

    public function test_opportunities_use_a_benefit_floor_and_declining_or_accepting_is_not_a_positive_verification(): void
    {
        $this->createRisk(['kind' => 'opportunity', 'treatment' => 'pursue', 'likelihood' => 2, 'impact' => 2,
            'target_likelihood' => 4, 'target_impact' => 4]);
        $this->act('implement')->assertRedirect();
        $this->checkRisk()->assertJsonValidationErrors('impact');
        $this->checkRisk(['likelihood' => 4, 'impact' => 5])->assertRedirect();
        $this->assertSame(20, $this->page()['risk']['score']);
        foreach (['opportunity' => 'decline', 'risk' => 'accept'] as $kind => $choice) {
            $this->createRisk(['kind' => $kind, 'treatment' => $choice, 'review_interval_months' => null]);
            $this->assertNull($this->page()['risk']['target']);
            $this->assertNull($this->page()['risk']['verify_on']);
            $this->assertNull($this->page()['risk']['criterion']);
            $this->act('implement')->assertJsonValidationErrors('operation');
            $this->act('decide', ['note' => ''])->assertJsonValidationErrors('note');
            $this->act('decide')->assertJsonValidationErrors('next_review_at');
            $this->act('decide', ['close' => true])->assertRedirect();
            $this->assertSame($kind === 'risk' ? 'accepted' : 'declined', $this->risk->fresh()->outcome);
            $this->assertNull($this->risk->fresh()->verified_at);
            $this->assertNull($this->risk->fresh()->plan_done_at);
        }
    }

    public function test_the_plan_cannot_be_completed_until_every_measure_is_done_and_owners_can_only_work_their_own_tasks(): void
    {
        $this->createRisk();
        $worker = $this->member(['view_occurrences']);
        $measure = ['description' => 'Conferir cópias da recepção.', 'due_on' => '2026-12-22', 'owner_id' => $worker->id];
        $this->act('add', [...$measure, 'due_on' => '2026-12-26'])->assertJsonValidationErrors('due_on');
        $this->act('add', [...$measure, 'owner_id' => $this->member([], VAPLab::factory()->create())->id])->assertJsonValidationErrors('owner_id');
        $this->act('add', $measure)->assertRedirect();
        $first = $this->risk->measures()->sole();
        $this->change(['due_at' => '2026-12-21'])->assertJsonValidationErrors('due_at');
        $this->act('implement')->assertJsonValidationErrors('operation');
        $this->act('complete', ['measure_id' => QualityRiskMeasure::factory()->create(['lab_id' => $this->lab->id])->id])->assertNotFound();
        $this->actingAs($this->owner)->act('complete', ['measure_id' => $first->id])->assertForbidden();
        $this->actingAs($worker)->get(route('risks.index', ['queue' => 'mine']))->assertInertia(fn (Assert $p) => $p
            ->where('risks.0.task', 'measure')->where('risks.0.deadline', '2026-12-22')->missing('people'));
        $this->act('edit', ['measure_id' => $first->id, ...$measure])->assertForbidden();
        $this->act('complete', ['measure_id' => $first->id])->assertRedirect();
        $this->act('complete', ['measure_id' => $first->id])->assertJsonValidationErrors('operation');
        $this->assertSame($worker->id, $first->fresh()->completed_by_id);
        $this->actingAs($this->operator)->act('undo', ['measure_id' => $first->id])->assertRedirect();
        $this->act('edit', ['measure_id' => $first->id, ...$measure, 'owner_id' => $this->owner->id])->assertRedirect();
        $this->actingAs($worker)->act('complete', ['measure_id' => $first->id])->assertForbidden();
        $this->actingAs($this->owner)->act('complete', ['measure_id' => $first->id])->assertRedirect();
        $this->act('implement')->assertRedirect();
        $this->actingAs($this->operator)->act('remove', ['measure_id' => $first->id])->assertJsonValidationErrors('operation');
        $this->act('revise')->assertRedirect();
        $this->act('undo', ['measure_id' => $first->id])->assertRedirect();
        $this->act('remove', ['measure_id' => $first->id, 'note' => ' '])->assertJsonValidationErrors('note');
        $this->act('remove', ['measure_id' => $first->id])->assertRedirect();
        $this->assertSoftDeleted($first);
        $this->assertCount(0, $this->page()['risk']['measures']);
    }

    public function test_updates_preserve_omitted_fields_and_changing_the_confirmed_plan_requires_new_evidence(): void
    {
        $this->createRisk();
        $this->change(['kind' => 'opportunity'])->assertJsonValidationErrors('kind');
        $this->change(['verify_on' => '2026-12-21'])->assertJsonValidationErrors('verify_on');
        $this->change(['reviewer_id' => $this->owner->id])->assertJsonValidationErrors('reviewer_id');
        $this->change(['owner_id' => $this->member([])->id])->assertJsonValidationErrors('owner_id');
        $this->act('implement')->assertRedirect();
        $this->checkRisk()->assertRedirect();
        $this->change(['next_review_at' => '2027-01-03'])->assertRedirect();
        $this->assertSame('effective', $this->risk->fresh()->outcome);
        $this->assertNotNull($this->risk->fresh()->plan_done_at);
        $this->change(['criterion' => 'Comparar as versões 6.'])->assertJsonValidationErrors('reason');
        $this->change(['criterion' => 'Comparar as versões 6.', 'reason' => 'Nova edição.'])->assertRedirect();
        $this->assertNull($this->risk->fresh()->plan_done_at);
        $this->assertNull($this->risk->fresh()->verified_at);
        $this->assertSame('implement', $this->page()['risk']['stage']);
        $this->assertSame($this->fields()['criterion'], $this->page()['risk']['events'][2]['criterion']);
    }

    public function test_assignment_notifications_expire_after_reassignment_completion_or_revocation(): void
    {
        $this->createRisk(['reviewer_id' => $this->operator->id]);
        $notification = Notification::sent($this->owner, OperationalNotification::class)->first();
        $this->assertTrue($notification->shouldSend($this->owner, 'database'));
        $other = $this->member(['view_occurrences']);
        $this->change(['owner_id' => $other->id])->assertRedirect();
        $this->assertFalse($notification->shouldSend($this->owner, 'database'));
        $this->act('add', ['description' => 'Conferir o modelo.', 'due_on' => '2026-12-21', 'owner_id' => $this->owner->id])->assertRedirect();
        $assigned = Notification::sent($this->owner, OperationalNotification::class)->last();
        $this->assertTrue($assigned->shouldSend($this->owner, 'database'));
        $this->act('complete', ['measure_id' => $this->risk->measures()->sole()->id])->assertRedirect();
        $this->assertFalse($assigned->shouldSend($this->owner, 'database'));
        $this->act('implement')->assertRedirect();
        $verify = Notification::sent($this->operator, OperationalNotification::class)->last();
        $this->assertTrue($verify->shouldSend($this->operator, 'database'));
        $this->operator->revokePermissionTo(QualityRisk::MANAGE);
        $this->assertFalse($verify->shouldSend($this->operator, 'database'));
        $this->checkRisk()->assertForbidden();
        $this->get(route('risks.index', ['queue' => 'unassigned']))->assertInertia(fn (Assert $p) => $p->has('risks', 1));
    }

    public function test_evidence_is_private_checked_against_the_event_and_scoped_to_its_lab_and_risk(): void
    {
        Storage::fake('local');
        $this->createRisk();
        $this->act('implement', ['attachment_files' => [UploadedFile::fake()->createWithContent('copia.txt', 'Cópia revista')]])->assertRedirect();
        $file = $this->page()['risk']['events'][0]['files'][0];
        $this->assertSame('copia.txt', $file['name']);
        $this->assertArrayNotHasKey('sha256', $file);
        $this->assertSame('Cópia revista', $this->get($file['url'])->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff')->streamedContent());
        $original = $this->risk->getMedia('attachments')->sole();
        $other = QualityRisk::factory()->create(['lab_id' => $this->lab->id]);
        $this->get(route('risks.files', [$other, $original->id]))->assertNotFound();
        $this->actingAs($this->member([]))->get($file['url'])->assertForbidden();
        $this->actingAs($this->operator);
        Storage::disk('local')->put($original->getPathRelativeToRoot(), 'Alteração');
        $this->get($file['url'])->assertConflict();
        $this->checkRisk(['attachment_files' => [UploadedFile::fake()->create('script.exe', 1, 'application/x-dosexec')]])->assertUnprocessable();
        $this->assertSame('verify', $this->risk->fresh()->stage());
        $another = VAPLab::factory()->create();
        $this->actingAs($this->member(['view_occurrences'], $another))->withSession(['active_lab_id' => $another->id])->get($file['url'])->assertNotFound();
    }

    public function test_a_failed_history_write_rolls_back_the_rating_and_evidence(): void
    {
        Storage::fake('local');
        $this->createRisk();
        $this->act('implement')->assertRedirect();
        $before = $this->risk->fresh()->revision();
        Notification::fake();
        ISOActivityLog::creating(function (ISOActivityLog $log): void {
            if ($log->log_name === QualityRisk::LOG && $log->event === 'verify') {
                $log->properties = collect([]);
            }
        });
        $this->checkRisk(['attachment_files' => [UploadedFile::fake()->createWithContent('copia.txt', 'Cópia revista')]])->assertJsonValidationErrors('history');
        $this->assertSame($before, $this->risk->fresh()->revision());
        $this->assertCount(1, $this->risk->ratings);
        $this->assertCount(0, Storage::disk('local')->allFiles());
        Notification::assertNothingSent();
    }

    public function test_audit_sources_must_be_authorised_current_findings_and_reopened_work_returns_to_the_queue(): void
    {
        $audit = InternalAudit::factory()->create(['lab_id' => $this->lab->id, 'status' => 'closed']);
        $check = AuditCheck::factory()->create(['lab_id' => $this->lab->id, 'audit_id' => $audit->id, 'verdict' => 'observation', 'evidence' => 'Rever a distribuição.']);
        $params = $this->source('audit_check', $check->id);
        $check->update(['evidence' => 'Nenhuma lista de distribuição.']);
        $this->postJson(route('risks.store'), ['context_lab_id' => $this->lab->id, ...$this->fields(), ...$params])->assertJsonValidationErrors('source_id');
        $this->assertSame(0, QualityRisk::query()->where('lab_id', $this->lab->id)->count());
        $this->createRisk($this->source('audit_check', $check->id));
        $this->assertSame($check->id, $this->risk->audit_check_id);
        $this->get($check->findingUrl())->assertInertia(fn (Assert $p) => $p->where('linkedRisks.0.reference', $this->risk->reference()));
        $this->act('link', $this->source('audit_check', $check->id))->assertJsonValidationErrors('source_id');
        $this->act('implement')->assertRedirect();
        $this->checkRisk()->assertJsonValidationErrors('source_revision');
        $check->forceFill(['followed_up_at' => now()])->save();
        $this->checkRisk(['source_revision' => $this->page()['risk']['source_revision'], 'close' => true])->assertRedirect();
        $this->assertSame('closed', $this->page()['risk']['stage']);
        $check->forceFill(['followed_up_at' => null])->save();
        $this->get(route('risks.index', ['queue' => 'verify']))->assertInertia(fn (Assert $p) => $p->where('risks.0.stage', 'recheck')
            ->where('risks.0.outdated', true)->where('risks.0.status', 'open')->where('risks.0.verified_at', null)->where('counts.blocked', 1));
        $this->assertSame(1, app(QualityAgenda::class)->workspace($this->operator, $this->lab->id)['counts']['risks']);
        $this->assertNotNull(collect(app(QualityAgenda::class)->items($this->operator, $this->lab->id))->firstWhere('reference', $this->risk->reference()));
        $this->deleteJson(route('risks.destroy', $this->risk), ['context_lab_id' => $this->lab->id, 'revision' => $this->risk->fresh()->revision()])->assertJsonValidationErrors('revision');
        $this->actingAs($this->member([QualityRisk::MANAGE]));
        $this->assertSame([['await_resolution' => true, 'restricted' => true]], $this->page()['risk']['connections']);
        $this->get(route('risks.index', ['audit_check' => $check->id]))->assertNotFound();
    }

    public function test_disallowed_archived_and_foreign_sources_are_rejected_and_links_can_be_removed_with_a_reason(): void
    {
        $foreign = AuditCheck::factory()->create(['verdict' => 'opportunity']);
        $conforming = AuditCheck::factory()->create(['lab_id' => $this->lab->id, 'verdict' => 'conform']);
        $this->createRisk();
        $this->act('link', ['source_type' => 'audit_check', 'source_id' => $foreign->id, 'source_stamp' => str_repeat('a', 64)])->assertJsonValidationErrors('source_id');
        $this->get(route('risks.index', ['audit_check' => $conforming->id]))->assertNotFound();
        $case = $this->openCase();
        $data = $this->source('non_conformity', $case->id, false);
        $this->act('link', $data)->assertRedirect();
        $this->assertFalse($this->page()['risk']['blocked']);
        $this->act('unlink', [...$data, 'note' => ''])->assertJsonValidationErrors('note');
        $this->act('unlink', $data)->assertRedirect();
        $this->assertSame([], $this->dossier()['linkedRisks']);
        $case->delete();
        $this->act('link', $data)->assertJsonValidationErrors('source_id');
        $this->act('note', ['context_lab_id' => $foreign->lab_id])->assertJsonValidationErrors('context_lab_id');
        $this->withSession(['impersonate' => 1])->act('note')->assertForbidden();
    }

    public function test_an_incident_can_open_a_prefilled_case_without_duplicate_data_entry_and_stale_creation_rolls_back(): void
    {
        $this->createRisk(['effect' => 'O relatório refere uma versão desactualizada.']);
        $open = route('vap_non_conformities.create', ['risk' => $this->risk->id]);
        $this->get($open)->assertInertia(fn (Assert $p) => $p->where('prefill.title', $this->risk->title)
            ->where('prefill.source.kind', 'risk')->where('prefill.source.revision', $this->risk->revision())->where('linkable', null));
        $source = ['kind' => 'risk', 'id' => $this->risk->id, 'revision' => $this->risk->revision()];
        $this->act('note')->assertRedirect();
        $this->postJson(route('vap_non_conformities.store'), [...$this->payload(), 'source' => $source])->assertJsonValidationErrors('source');
        $this->assertFalse(VAPNonConformity::query()->where('lab_id', $this->lab->id)->exists());
        $case = $this->openCase(['source' => [...$source, 'revision' => $this->risk->fresh()->revision()]]);
        $this->assertSame($case->nc_number, $this->page()['risk']['connections'][0]['reference']);
        $this->assertTrue($this->page()['risk']['blocked']);
        $this->assertSame($this->risk->id, $this->dossier()['linkedRisks'][0]['id']);
        $this->actingAs($this->member(['view_occurrences', 'add_occurrences']))->get($open)->assertForbidden();
    }

    public function test_a_case_and_a_corrective_action_can_both_support_one_risk_and_renewed_evidence_requires_a_fresh_verification(): void
    {
        $case = $this->openCase();
        $this->investigate();
        $action = $this->implement();
        $this->createRisk($this->source('non_conformity', $case->id));
        $this->act('link', $this->source('corrective_action', $action->id))->assertRedirect();
        $this->assertCount(2, $this->dossier()['linkedRisks']);
        $this->get(route('risks.index', ['source_type' => 'corrective_action', 'source_id' => $action->id]))->assertInertia(fn (Assert $p) => $p
            ->where('draft.source.id', $action->id)->where('linked.0.id', $this->risk->id));
        $this->act('implement')->assertRedirect();
        $this->transition('resolve')->assertRedirect();
        $this->transition('verify', ['checks' => [$this->assessment($action)]])->assertRedirect();
        $links = collect($this->page()['risk']['connections'])->keyBy('type');
        $this->assertTrue($links['corrective_action']['ready']);
        $this->assertFalse($links['non_conformity']['ready']);
        $stale = $this->page()['risk']['source_revision'];
        $this->transition('close')->assertRedirect();
        $this->checkRisk(['source_revision' => $stale])->assertJsonValidationErrors('source_revision');
        $confirmed = $this->page()['risk']['source_revision'];
        $this->checkRisk(['source_revision' => $confirmed])->assertRedirect();
        $this->transition('reopen')->assertRedirect();
        $this->assertSame('recheck', $this->page()['risk']['stage']);
        $this->implement(['action_id' => $action->id, 'reason' => 'Reavaliar a distribuição.']);
        $this->transition('resolve')->assertRedirect();
        $this->transition('verify', ['checks' => [$this->assessment($action)]])->assertRedirect();
        $this->transition('close')->assertRedirect();
        $row = $this->page()['risk'];
        $this->assertFalse($row['blocked']);
        $this->assertTrue($row['outdated']);
        $this->checkRisk(['source_revision' => $confirmed])->assertJsonValidationErrors('source_revision');
        $this->checkRisk(['source_revision' => $row['source_revision']])->assertRedirect();
        $this->assertSame('monitor', $this->page()['risk']['stage']);
    }

    public function test_management_uses_the_captured_score_while_a_dependent_decision_tracks_current_effectiveness(): void
    {
        $this->createRisk();
        $review = ManagementReview::factory()->create([
            'review_date' => today(), 'lab_id' => $this->lab->id, 'status' => 'in_progress', 'summary' => 'Rever a distribuição.',
            'conducted_by_id' => $this->operator->id, 'approved_by_id' => $this->operator->id,
        ])->refresh();
        $url = route('management-reviews.show', $review);
        $page = fn (): array => data_get($this->get($url)->assertOk()->viewData('page'), 'props');
        $topic = fn (): array => collect($page()['inputs'])->firstWhere('key', 'risks');
        $this->assertSame(1, $topic()['value']);
        $this->assertSame('risk', $topic()['records'][0]['type']);
        $this->get(route('management-reviews.prepare', ['source_type' => 'risk', 'source_id' => $this->risk->id]))->assertInertia(fn (Assert $p) => $p
            ->where('source.reference', $this->risk->reference())->where('source.ready', false));
        $original = $topic()['version'];
        $this->act('note')->assertRedirect();
        $this->assertNotSame($original, $topic()['version']);
        $this->postJson(route('management-reviews.decisions.record', $review), [
            'operation' => 'propose', 'context_lab_id' => $this->lab->id, 'revision' => $review->revision(),
            'decision' => 'Substituir as cópias.', 'criterion' => 'Todas as cópias estão actualizadas.', 'owner_id' => $this->operator->id,
            'category' => 'change', 'due_on' => '2026-12-27', 'verify_on' => '2027-01-03',
            'source_type' => 'risk', 'source_id' => $this->risk->id, 'await_resolution' => true,
        ])->assertRedirect();
        $this->postJson(route('management-reviews.minutes', $review), [
            'operation' => 'submit', 'context_lab_id' => $this->lab->id, 'revision' => $review->fresh()->revision(),
            'input_revision' => $page()['briefing']['fingerprint'],
        ])->assertRedirect();
        $item = $review->commitments()->sole();
        $this->assertSame($item->id, $this->page()['reviewDecisions'][0]['id']);
        $this->assertSame('risks', $item->input_key);
        $decision = fn (string $operation): TestResponse => $this->postJson(route('management-reviews.decisions.record', [$review, $item]), [
            'operation' => $operation, 'note' => 'Conferência das cópias de trabalho.', 'context_lab_id' => $this->lab->id,
            'revision' => $item->fresh()->revision(), 'source_revision' => $page()['commitments'][0]['source']['revision'],
        ]);
        $decision('implement')->assertRedirect();
        $decision('verify')->assertJsonValidationErrors('source_revision');
        $this->act('implement')->assertRedirect();
        $this->checkRisk()->assertRedirect();
        $this->assertStringContainsString('20/25', $topic()['records'][0]['state']);
        $this->assertStringContainsString('4/25', $page()['commitments'][0]['source']['state']);
        $decision('verify')->assertRedirect();
        $this->act('note')->assertRedirect();
        $this->assertFalse($page()['commitments'][0]['outdated']);
        $this->act('revise')->assertRedirect();
        $this->assertTrue($page()['commitments'][0]['outdated']);
        $this->get(route('management-reviews.index', ['queue' => 'blocked']))->assertInertia(fn (Assert $p) => $p->where('followUp.total', 1));
    }

    public function test_reviews_and_approved_decisions_can_start_new_risks_or_link_existing_ones_without_circular_prerequisites(): void
    {
        $review = ManagementReview::factory()->create(['lab_id' => $this->lab->id]);
        $draft = ManagementReviewDecision::factory()->forReview($review)->create();
        $active = ManagementReviewDecision::factory()->forReview($review)->active()->create(['category' => 'improvement', 'owner_id' => $this->owner->id]);
        $this->get(route('risks.index', ['source_type' => 'review_decision', 'source_id' => $draft->id]))->assertNotFound();
        $this->get(route('risks.index', ['source_type' => 'review_decision', 'source_id' => $active->id]))->assertInertia(fn (Assert $p) => $p
            ->where('draft.kind', 'opportunity')->where('draft.source.url', $active->url()));
        $this->createRisk($this->source('management_review', $review->id, false));
        $this->act('link', $this->source('review_decision', $active->id))->assertJsonValidationErrors('await_resolution');
        $this->act('link', $this->source('review_decision', $active->id, false))->assertRedirect();
        $this->get(route('management-reviews.show', $review))->assertInertia(fn (Assert $p) => $p->has('linkedRisks', 2));
        $this->assertCount(2, $this->page()['risk']['connections']);
        $this->assertSame(1, count(app(RiskConnections::class)->search($this->operator, $this->lab->id, 'review_decision', $active->reference())));
    }

    public function test_the_register_keeps_current_revisions_across_handoffs_and_separate_kind_counts(): void
    {
        $first = $this->createRisk();
        $opportunity = $this->createRisk(['kind' => 'opportunity', 'treatment' => 'pursue', 'title' => 'Gestão digital']);
        $this->get(route('risks.index', ['kind' => 'opportunity']))->assertInertia(fn (Assert $p) => $p
            ->has('risks', 1)->where('risks.0.id', $opportunity->id)->where('groupCounts.opportunity', 1)->where('groupCounts.risk', 1));
        $this->get(route('risks.index'))->assertInertia(fn (Assert $p) => $p->has('risks', 2)->where('counts.verify', 0));

        $this->act('implement')->assertRedirect();
        $this->get(route('risks.index', ['queue' => 'verify', 'q' => 'gestao']))->assertInertia(fn (Assert $p) => $p
            ->has('risks', 1)->where('counts.verify', 1)->where('risks.0.revision', $opportunity->fresh()->revision()));
        $this->get(route('risks.index', ['queue' => 'high']))->assertInertia(fn (Assert $p) => $p
            ->has('risks', 1)->where('risks.0.id', $first->id)->where('risks.0.before', null));
    }

    public function test_plan_dates_preserve_an_explicit_review_and_an_empty_date_uses_the_selected_interval(): void
    {
        $this->createRisk(['next_review_at' => '2027-01-03']);
        $this->change(['next_review_at' => '2027-01-03', 'review_interval_months' => 6])->assertRedirect();
        $this->assertSame('2027-01-03', $this->page()['risk']['next_review_at']);
        $this->change(['next_review_at' => null])->assertRedirect();
        $this->assertSame('2027-06-20', $this->page()['risk']['next_review_at']);
        $this->assertSame('2027-06-20', $this->page()['risk']['events'][0]['next_review_at']);
        $this->change(['review_interval_months' => 1])->assertRedirect();
        $this->assertSame('2027-01-20', $this->page()['risk']['next_review_at']);
    }

    public function test_only_required_origins_renew_a_conclusion_and_the_history_does_not_expose_restricted_references(): void
    {
        $review = ManagementReview::factory()->create(['lab_id' => $this->lab->id, 'reference' => 'MR-2026-0028']);
        $reference = $this->source('management_review', $review->id, false);
        $this->createRisk();
        $this->act('implement')->assertRedirect();
        $this->checkRisk()->assertRedirect();
        $this->act('link', $reference)->assertRedirect();
        $this->act('unlink', $reference)->assertRedirect();
        $row = $this->page()['risk'];
        $this->assertSame('effective', $row['outcome']);
        $this->assertStringContainsString('MR-2026-0028', $row['events'][0]['source']);
        $this->assertSame($row['events'][1]['source'], $row['events'][0]['source']);
        $case = $this->openCase();
        $link = $this->source('non_conformity', $case->id);
        $this->act('link', $link)->assertRedirect();
        $this->assertSame('verify', $this->page()['risk']['stage']);
        $this->assertTrue($this->page()['risk']['blocked']);
        $this->act('unlink', [...$link, 'await_resolution' => false])->assertRedirect();
        $this->assertTrue($this->page()['risk']['events'][0]['await_resolution']);
        $this->assertNull($this->risk->fresh()->verified_at);
        $this->actingAs($this->member([QualityRisk::MANAGE]));
        $history = $this->page()['risk']['events'];
        $this->assertNull($history[0]['source']);
        $this->assertStringNotContainsString($case->nc_number, json_encode($history, JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('MR-2026-0028', json_encode($history, JSON_THROW_ON_ERROR));
    }

    public function test_archived_case_actions_and_withdrawn_decisions_are_historical_references_only(): void
    {
        $case = $this->openCase();
        $this->investigate();
        $action = $this->implement();
        $review = ManagementReview::factory()->create(['lab_id' => $this->lab->id]);
        $decision = ManagementReviewDecision::factory()->forReview($review)->active()->create(['owner_id' => $this->owner->id]);
        $first = $this->createRisk();
        $this->act('link', $existing = $this->source('review_decision', $decision->id, false))->assertRedirect();
        $this->act('link', $this->source('corrective_action', $action->id, false))->assertRedirect();
        $case->delete();
        $decision->forceFill(['status' => 'withdrawn'])->save();
        $links = collect($this->page()['risk']['connections'])->keyBy('type');
        $this->assertSame('Revogada', $links['review_decision']['state']);
        $this->assertSame($action->id, $links['corrective_action']['id']);
        $this->assertSame([], app(RiskConnections::class)->search($this->operator, $this->lab->id, 'review_decision', $decision->reference()));
        foreach (['corrective_action' => $action->id, 'review_decision' => $decision->id] as $type => $id) {
            $this->get(route('risks.index', ['source_type' => $type, 'source_id' => $id]))->assertNotFound();
        }
        $this->createRisk();
        $this->act('link', $existing)->assertJsonValidationErrors('source_id');
        $this->assertNotSame($first->id, $this->risk->id);
    }

    public function test_the_private_pdfs_include_the_work_and_assessments_and_exclude_closed_rows_from_the_register(): void
    {
        $risk = $this->createRisk(['title' => 'Distribuição <local> & equipa']);
        $this->act('add', ['description' => 'Conferir a versão no arquivo.', 'owner_id' => $this->owner->id, 'due_on' => '2026-12-22'])->assertRedirect();
        $this->act('complete', ['measure_id' => $risk->measures()->sole()->id])->assertRedirect();
        $this->act('implement')->assertRedirect();
        $this->checkRisk(['note' => 'Revisão sem desvios.'])->assertRedirect();
        $data = $this->page();
        $html = view('PDFs.quality-risk', ['risk' => $data['risk'], 'ratings' => $data['ratings'], 'decisions' => $data['reviewDecisions']])->render();
        foreach (['Distribuição &lt;local&gt; &amp; equipa', '20 / 25', '4 / 25', 'Conferir a versão no arquivo.', 'Eficácia confirmada', 'Revisão sem desvios.'] as $label) {
            $this->assertStringContainsString($label, $html);
        }
        $this->assertStringNotContainsString('<local>', $html);
        $foreign = QualityRisk::factory()->create();
        $this->get(route('risks.report', $foreign))->assertNotFound();
        $this->get(route('risks.report', $risk))->assertOk()->assertHeader('content-type', 'application/pdf')
            ->assertHeader('cache-control', 'no-store, private');
        $this->get(route('risks.pdf'))->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->act('revise')->assertRedirect();
        $this->act('implement')->assertRedirect();
        $this->checkRisk(['close' => true])->assertRedirect();
        $this->get(route('risks.index'))->assertInertia(fn (Assert $p) => $p->where('groupCounts.closed', 1)->where('risks.0.status', 'closed'));
        $this->get(route('risks.report', $risk))->assertOk();
        $this->actingAs($this->member([]))->get(route('risks.report', $risk))->assertForbidden();
    }

    public function test_a_change_of_prerequisites_is_justified_and_invalidates_verification_without_removing_the_link(): void
    {
        $case = $this->openCase();
        $context = $this->source('non_conformity', $case->id, false);
        $this->createRisk($context);
        $this->act('implement')->assertRedirect();
        $this->checkRisk()->assertRedirect();
        $require = [...$context, 'await_resolution' => true];
        $this->act('condition', [...$require, 'note' => ''])->assertJsonValidationErrors('note');
        $this->act('condition', $require)->assertRedirect();
        $row = $this->page()['risk'];
        $this->assertSame('verify', $row['stage']);
        $this->assertTrue($row['blocked']);
        $this->assertNull($row['verified_at']);
        $this->assertSame('condition', $row['events'][0]['operation']);
        $this->assertCount(1, $this->dossier()['linkedRisks']);
        $this->checkRisk(['source_revision' => $row['source_revision']])->assertJsonValidationErrors('source_revision');
        $this->act('condition', $require)->assertJsonValidationErrors('source_id');
        $this->act('condition', $context)->assertRedirect();
        $this->assertFalse($this->page()['risk']['blocked']);
        $this->assertCount(1, $this->page()['risk']['connections']);
        $this->checkRisk()->assertRedirect();
        $this->assertSame('effective', $this->page()['risk']['outcome']);
        $this->act('condition', ['source_type' => 'management_review', 'source_id' => 1, 'await_resolution' => true])->assertJsonValidationErrors('source_type');
        $this->act('condition', ['source_type' => 'audit_check', 'source_id' => 1, 'await_resolution' => true])->assertJsonValidationErrors('source_id');
    }

    public function test_a_recurrence_can_have_new_deadlines_and_rejects_inverted_dates_without_losing_the_existing_check(): void
    {
        $this->createRisk();
        $this->act('implement')->assertRedirect();
        $this->checkRisk()->assertRedirect();
        $rate = fn (string $verify): TestResponse => $this->postJson(route('risks.rate', $this->risk), [
            'revision' => $this->risk->fresh()->revision(), 'context_lab_id' => $this->lab->id,
            'likelihood' => 3, 'impact' => 3, 'note' => 'Recorrência no arquivo.', 'due_at' => '2027-01-03', 'verify_on' => $verify,
        ]);
        $rate('2027-01-02')->assertJsonValidationErrors('verify_on');
        $this->assertNotNull($this->risk->fresh()->verified_at);
        $rate('2027-01-08')->assertRedirect();
        $row = $this->page()['risk'];
        $this->assertSame('rework', $row['stage']);
        $this->assertSame('2027-01-03', $row['deadline']);
        $this->assertSame('2027-01-08', $row['events'][0]['verify_on']);
        $this->assertSame('ineffective', $row['events'][0]['outcome']);
    }

    public function test_the_designated_decision_maker_can_find_their_pending_dispositions(): void
    {
        $reviewer = $this->member([QualityRisk::MANAGE]);
        $this->createRisk(['reviewer_id' => $reviewer->id, 'treatment' => 'accept']);
        $this->act('decide')->assertForbidden();
        $this->actingAs($reviewer);
        foreach (['mine', 'verify'] as $queue) {
            $this->get(route('risks.index', ['queue' => $queue]))->assertInertia(fn (Assert $p) => $p
                ->where('risks.0.stage', 'disposition')->where('counts.verify', 1)->where('risks.0.mine', true));
        }
        $this->act('decide')->assertRedirect();
        $this->get(route('risks.index', ['queue' => 'verify']))->assertInertia(fn (Assert $p) => $p->has('risks', 0)->where('counts.verify', 0));
        $this->assertNull($this->risk->fresh()->verified_at);
    }

    public function test_a_reopened_case_revokes_current_assurance_through_the_audit_risk_and_management_decision(): void
    {
        $this->operator->givePermissionTo(Permission::findOrCreate('manage_audits', 'web'));
        $audit = InternalAudit::factory()->create(['lab_id' => $this->lab->id, 'status' => InternalAudit::RUNNING,
            'lead_auditor_id' => $this->operator->id, 'started_at' => now()]);
        $check = AuditCheck::factory()->create([
            'audit_id' => $audit->id, 'lab_id' => $this->lab->id, 'verdict' => 'nonconform', 'answered_by_id' => $this->operator->id,
            'answered_at' => now(), 'question' => 'A versão em circulação é a actual?', 'evidence' => 'Encontrada cópia antiga.',
        ])->refresh();
        $case = $this->openCase(['source' => ['kind' => 'audit_check', 'id' => $check->id, 'revision' => $check->sourceRevision()]]);
        $this->postJson(route('internal-audits.close', $audit), ['context_lab_id' => $this->lab->id,
            'revision' => $audit->fresh()->revision(), 'conclusion' => 'Rever a distribuição.'])->assertRedirect();
        $this->investigate();
        $action = $this->implement();
        $this->createRisk($this->source('audit_check', $check->id));
        $this->act('link', $this->source('non_conformity', $case->id))->assertRedirect();
        $this->act('link', $this->source('corrective_action', $action->id))->assertRedirect();
        $this->act('implement')->assertRedirect();

        $review = ManagementReview::factory()->create(['lab_id' => $this->lab->id, 'status' => 'completed',
            'review_date' => today(), 'approved_at' => now(), 'conducted_by_id' => $this->operator->id]);
        $item = ManagementReviewDecision::factory()->forReview($review)->active()->create([
            'owner_id' => $this->operator->id, 'source_type' => 'risk', 'source_id' => $this->risk->id, 'input_key' => 'risks', 'await_resolution' => true,
        ]);
        $current = fn (): array => data_get($this->get(route('management-reviews.show', $review))->assertOk()->viewData('page'), 'props.commitments.0');
        $decision = fn (string $operation): TestResponse => $this->postJson(route('management-reviews.decisions.record', [$review, $item]), [
            'operation' => $operation, 'note' => 'Conferência da distribuição.', 'context_lab_id' => $this->lab->id,
            'revision' => $item->fresh()->revision(), 'source_revision' => $current()['source']['revision'],
        ]);
        $decision('implement')->assertRedirect();
        $decision('verify')->assertJsonValidationErrors('source_revision');
        $this->transition('resolve')->assertRedirect();
        $this->transition('verify', ['checks' => [$this->assessment($action)]])->assertRedirect();
        $this->transition('close')->assertRedirect();
        $sources = collect($this->page()['risk']['connections'])->keyBy('type');
        $this->assertTrue($sources['corrective_action']['ready']);
        $this->assertTrue($sources['non_conformity']['ready']);
        $this->assertFalse($sources['audit_check']['ready']);
        $this->checkRisk(['source_revision' => $this->page()['risk']['source_revision']])->assertJsonValidationErrors('source_revision');
        $this->postJson(route('internal-audits.checks.follow-up', [$audit, $check]), [
            'operation' => 'complete', 'note' => 'Verificada a retirada das cópias.', 'context_lab_id' => $this->lab->id,
            'revision' => $check->fresh()->revision(), 'case_revision' => $case->fresh()->workflow_revision,
        ])->assertRedirect();
        $this->checkRisk(['source_revision' => $this->page()['risk']['source_revision'], 'close' => true])->assertRedirect();
        $decision('verify')->assertRedirect();
        $this->assertFalse($current()['outdated']);
        $this->assertSame('closed', $this->page()['risk']['stage']);
        $this->transition('reopen')->assertRedirect();
        $this->assertFalse($this->dossier()['auditFindings'][0]['follow_up']['done']);
        $this->assertSame('recheck', $this->page()['risk']['stage']);
        $this->assertTrue($current()['outdated']);
        $this->assertFalse($current()['source']['ready']);
        $this->get(route('management-reviews.index', ['queue' => 'blocked']))->assertInertia(fn (Assert $p) => $p->where('followUp.total', 1));
        $this->get(route('risks.index', ['queue' => 'blocked']))->assertInertia(fn (Assert $p) => $p
            ->where('risks.0.reference', $this->risk->reference())->where('risks.0.verified_at', null)->where('risks.0.status', 'open'));
    }

    public function test_monitoring_can_end_after_a_current_assessment_without_rewriting_the_signed_result(): void
    {
        $reviewer = $this->member([QualityRisk::MANAGE]);
        $this->createRisk(['reviewer_id' => $reviewer->id]);
        $this->act('close')->assertJsonValidationErrors('operation');
        $this->act('implement')->assertRedirect();
        $this->actingAs($reviewer)->checkRisk(['next_review_at' => '2026-12-24'])->assertRedirect();
        $confirmed = $this->page()['risk'];
        $this->act('close', ['note' => ''])->assertJsonValidationErrors('note');
        $this->actingAs($this->operator)->act('close')->assertForbidden();
        $this->travel(6)->days();
        $this->actingAs($reviewer)->act('close')->assertJsonValidationErrors('operation');
        $this->postJson(route('risks.rate', $this->risk), [
            'revision' => $this->risk->fresh()->revision(), 'context_lab_id' => $this->lab->id,
            'likelihood' => 1, 'impact' => 3, 'note' => 'Mantém-se o resultado positivo.',
        ])->assertRedirect();
        $this->act('close', ['note' => 'O controlo periódico passou para o procedimento geral.'])->assertRedirect();
        $closed = $this->page()['risk'];
        $this->assertSame('closed', $closed['stage']);
        $this->assertSame('close', $closed['events'][0]['operation']);
        $this->assertSame($confirmed['verified_at'], $closed['verified_at']);
        $this->assertSame($confirmed['confirmation'], $closed['confirmation']);
        $this->assertSame('effective', $closed['outcome']);
        $this->assertNull($closed['next_review_at']);
        $this->assertCount(3, $this->page()['ratings']);
        $this->act('close')->assertJsonValidationErrors('revision');
    }

    public function test_qualitative_evidence_can_disprove_effectiveness_even_at_target_but_not_for_a_disposition(): void
    {
        $this->createRisk();
        $this->act('implement')->assertRedirect();
        $this->checkRisk()->assertRedirect();
        $negative = ['likelihood' => 1, 'impact' => 3, 'due_at' => '2027-01-03', 'verify_on' => '2027-01-12',
            'note' => 'A pontuação baixou mas o arquivo continua sem confirmação.'];
        $this->act('rework', $negative)->assertRedirect();
        $this->assertSame('rework', $this->page()['risk']['stage']);
        $this->assertNull($this->risk->fresh()->verified_at);
        $this->act('close')->assertJsonValidationErrors('operation');
        $this->createRisk(['treatment' => 'accept']);
        $this->act('decide')->assertRedirect();
        $this->act('rework', $negative)->assertJsonValidationErrors('operation');
        $this->act('close')->assertRedirect();
        $this->assertSame('accepted', $this->page()['risk']['outcome']);
        $this->assertNull($this->risk->fresh()->verified_at);
    }

    public function test_delayed_notifications_do_not_claim_completion_after_new_work_or_effectiveness_after_a_case_reopens(): void
    {
        $case = $this->openCase();
        $this->investigate();
        $action = $this->implement();
        $this->transition('resolve')->assertRedirect();
        $this->transition('verify', ['checks' => [$this->assessment($action)]])->assertRedirect();
        $this->transition('close')->assertRedirect();
        $this->createRisk($this->source('non_conformity', $case->id));
        $this->act('add', ['description' => 'Reter a versão anterior.', 'due_on' => '2026-12-22', 'owner_id' => $this->owner->id])->assertRedirect();
        $measure = ['measure_id' => $this->risk->measures()->sole()->id];
        $this->act('complete', $measure)->assertRedirect();
        $finished = Notification::sent($this->owner, OperationalNotification::class)->last();
        $this->assertTrue($finished->shouldSend($this->owner, 'database'));
        $this->act('undo', $measure)->assertRedirect();
        $this->assertFalse($finished->shouldSend($this->owner, 'database'));
        $this->act('complete', $measure)->assertRedirect();
        $this->act('implement')->assertRedirect();
        $this->checkRisk(['source_revision' => $this->page()['risk']['source_revision']])->assertRedirect();
        $confirmed = Notification::sent($this->owner, OperationalNotification::class)->last();
        $this->assertTrue($confirmed->shouldSend($this->owner, 'database'));
        $this->act('note')->assertRedirect();
        $this->assertTrue($confirmed->shouldSend($this->owner, 'database'));
        $this->transition('reopen')->assertRedirect();
        $this->assertFalse($confirmed->shouldSend($this->owner, 'database'));
    }

    public function test_demo_data_is_isolated_and_ready_for_execution(): void
    {
        $this->seed(QualityRiskMeasureSeeder::class);
        $measure = QualityRiskMeasure::query()->where('description', 'Rever a lista de distribuição de documentos.')->latest('id')->firstOrFail();
        $this->assertNotSame($this->lab->id, $measure->lab_id);
        $this->assertSame($measure->owner_id, $measure->risk->owner_id);
        $this->assertSame('implement', $measure->risk->stage());
        $this->assertSame(1, $measure->risk->ratings()->count());
    }
}
