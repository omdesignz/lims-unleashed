<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\VAPFile;
use App\Models\VAPLab;
use App\Models\WorkflowTask;
use App\Notifications\OperationalNotification;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

final class DocumentRevisionWorkflowTest extends TestCase
{
    use DatabaseTransactions;

    private VAPLab $lab;

    private VAPFile $file;

    private User $author;

    private User $reviewer;

    private User $approver;

    private User $reader;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-10-04 10:00'));
        $this->lab = VAPLab::factory()->create();
        $this->author = $this->member();
        $this->reviewer = $this->member();
        $this->approver = $this->member();
        $this->reader = $this->member();
        Notification::fake();
        Storage::fake(config('filesystems.default'));
        $upload = $this->as($this->author)->post(route('files.upload'), [
            'file' => UploadedFile::fake()->createWithContent('PT-04 Prazos.txt', 'Confirmar a data.'),
            'document_number' => 'PT-04', 'requires_review' => true, 'review_interval_months' => 6,
        ])->assertCreated();
        $this->file = VAPFile::query()->findOrFail($upload->json('data.id'));
        $this->file->permissions()->create(['user_id' => $this->approver->id, 'access_level' => 'admin']);
    }

    private function member(): User
    {
        $member = User::factory()->create(['is_active' => true, 'email_verified_at' => now()]);
        DB::table('lab_user')->insert(['lab_id' => $this->lab->id, 'user_id' => $member->id]);

        return $member;
    }

    private function as(User $user): static
    {
        inertia()->flushShared();

        return $this->actingAs($user)->withSession(['active_lab_id' => $this->lab->id]);
    }

    /** @return array<string,mixed> */
    private function page(User $user): array
    {
        return $this->as($user)->get(route('file-manager.show', $this->file))->assertOk()->viewData('page')['props'];
    }

    /** @return array<string,mixed> */
    private function guard(bool $issued = false): array
    {
        $this->file->refresh();

        return [
            'context_lab_id' => $this->lab->id, 'control_revision' => $this->file->control_revision,
            'version_id' => ($issued ? $this->file->versionInForce() : $this->file->workingVersion())->id,
        ];
    }

    /** @param array<string,mixed> $values */
    private function move(string $op, User $user, array $values = []): TestResponse
    {
        return $this->as($user)->postJson(route('files.'.$op, $this->file), $values + $this->guard(in_array($op, ['withdraw', 'remind', 'distribute', 'reviewed'], true)));
    }

    /** @param list<int> $reviewers */
    private function submit(array $reviewers = []): TestResponse
    {
        return $this->move('submit-review', $this->author, [
            'reviewer_ids' => $reviewers ?: [$this->reviewer->id], 'due_date' => today()->addWeek()->toDateString(),
            'approver_id' => $this->approver->id, 'change_reason' => 'Conferir prazos.',
        ]);
    }

    private function accept(User $reviewer): void
    {
        $task = $this->file->tasks()->where('assigned_to', $reviewer->id)->whereNull('cancelled_at')->where('status', 'pending')->sole();
        $this->move('opinion', $reviewer, ['task_id' => $task->id, 'comment' => 'Conferi a informação.'])->assertOk();
    }

    private function publish(?string $date = null): void
    {
        $this->submit()->assertOk();
        $this->accept($this->reviewer);
        $this->move('approve', $this->approver, ['change_reason' => 'Aprovado para circulação.', 'effective_at' => $date])->assertOk();
    }

    /** @param array<string,mixed> $values */
    private function draft(string $text, array $values = []): TestResponse
    {
        return $this->as($this->author)->post(route('files.revise', $this->file), [
            'file' => UploadedFile::fake()->createWithContent('Prazos.txt', $text), 'change_reason' => 'Rever datas.',
        ] + $values + $this->guard());
    }

    public function test_a_round_needs_each_persons_own_opinion_and_the_designated_approver(): void
    {
        $approval = ['change_reason' => 'Aprovado.'];
        $this->move('approve', $this->author, $approval)->assertJsonValidationErrors('change_reason');
        $this->submit([$this->author->id])->assertJsonValidationErrors('reviewer_ids');
        $this->submit([$this->approver->id])->assertJsonValidationErrors('reviewer_ids');
        $this->submit([$this->reviewer->id, $this->reader->id])->assertOk();
        $task = $this->file->tasks()->where('assigned_to', $this->reviewer->id)->sole();
        $this->assertSame($this->guard()['version_id'], $task->version_id);
        $this->assertSame([], $this->file->permissions()->where('user_id', $this->reviewer->id)->get()->all());
        $review = $this->page($this->reviewer);
        $this->assertCount(1, $review['tasks']);
        $this->assertArrayNotHasKey('access', $review);
        $this->as($this->author)->putJson(route('workflow.tasks.update-status', $task), ['status' => 'completed'])->assertJsonValidationErrors('status');
        $this->move('opinion', $this->author, ['task_id' => $task->id, 'comment' => 'Por outro.'])->assertForbidden();
        $this->move('approve', $this->approver, $approval)->assertJsonValidationErrors('change_reason');
        $this->accept($this->reviewer);
        $this->as($this->reviewer)->get(route('file-manager.show', $this->file))->assertForbidden();
        $this->move('approve', $this->approver, $approval)->assertJsonValidationErrors('change_reason');
        $this->accept($this->reader);
        $this->as($this->approver)->get(route('file-manager', ['state' => 'approval']))->assertInertia(fn ($p) => $p->where('counts.approval', 1));
        $this->move('approve', $this->author, $approval)->assertForbidden();
        $this->move('approve', $this->approver, $approval)->assertOk();
        $this->assertSame('Aprovado.', $this->file->refresh()->versionInForce()->approval_reason);
        $this->assertSame(2, $this->file->tasks()->where('status', 'completed')->count());
        $this->assertSame('2027-04-04', $this->file->review_due_at->toDateString());
    }

    public function test_return_restart_and_a_new_draft_do_not_reuse_an_old_review(): void
    {
        $this->submit([$this->reviewer->id, $this->reader->id])->assertOk();
        $guard = $this->guard();
        $task = WorkflowTask::where('file_id', $this->file->id)->where('assigned_to', $this->reader->id)->sole();
        $this->draft('Interromper')->assertSessionHasErrors('file');
        $this->assertCount(1, Storage::allFiles('files'));
        $this->as($this->author)->postJson(route('files.archive', $this->file))->assertJsonValidationErrors('file');
        $this->move('send-back', $this->reviewer, ['comment' => 'Falta a data de confirmação.'])->assertOk();
        $this->assertNotNull($task->refresh()->cancelled_at);
        $this->assertNull($task->completed_at);
        $this->move('approve', $this->author, ['change_reason' => 'Ignorar.'])->assertJsonValidationErrors('change_reason');
        $this->draft('Data revista')->assertOk();
        $this->submit()->assertOk();
        $old = ['task_id' => $task->id, 'comment' => 'Antigo'];
        $this->move('opinion', $this->reader, $old + $guard)->assertJsonValidationErrors('version_id');
        $this->move('opinion', $this->reader, $old)->assertForbidden();
        $guard = $this->guard();
        $this->submit([$this->reader->id])->assertOk();
        $this->assertSame(2, $this->file->refresh()->workingVersion()->review_round);
        $this->move('send-back', $this->reviewer, $guard + ['comment' => 'Antigo'])->assertJsonValidationErrors('control_revision');
        $this->accept($this->reader);
        $this->move('approve', $this->approver, ['change_reason' => 'Conferido'])->assertOk();
        $this->assertSame('R02', $this->file->refresh()->versionInForce()->revision_code);
    }

    public function test_named_recipients_only_get_the_distributed_copy_until_replacement_or_withdrawal(): void
    {
        $this->publish();
        $version = $this->file->refresh()->versionInForce();
        $other = $this->member();
        $distribution = ['recipient_ids' => [$this->reader->id, $other->id], 'due_on' => '2026-10-10', 'instructions' => 'Confirmar as alterações.'];
        $this->move('distribute', $this->author, $distribution)->assertOk();
        $this->move('distribute', $this->author, $distribution)->assertJsonValidationErrors('recipient_ids');
        $this->assertSame(2, $this->page($this->author)['reading']['expected']);
        $this->assertSame('2026-10-10', $this->page($this->reader)['reading']['due_on']);
        $notice = Notification::sent($this->reader, OperationalNotification::class)->first(fn ($n): bool => ($n->payload['context']['event'] ?? '') === 'issue');
        $this->assertTrue($notice->shouldSend($this->reader, 'database'));
        $this->move('remind', $this->author)->assertOk();
        $this->move('remind', $this->author)->assertJsonValidationErrors('distribution_id');
        $this->move('acknowledge', $this->reader)->assertOk();
        $this->assertFalse($notice->shouldSend($this->reader, 'database'));
        $copy = collect($this->page($this->author)['distributions'])->firstWhere('user_id', $other->id);
        $this->move('withdraw', $this->author, ['distribution_id' => $copy['id'], 'change_reason' => 'Outra equipa'])->assertOk();
        $this->as($other)->get(route('file-manager.show', $this->file))->assertForbidden();
        $this->draft('Texto confidencial.')->assertOk();
        $this->assertCount(1, $this->page($this->reader)['versions']);
        $this->as($this->reader)->get(route('file-manager', ['state' => 'draft']))->assertInertia(fn ($p) => $p->where('counts.draft', 0)->where('counts.effective', 1));
        $this->assertSame('Confirmar a data.', $this->get(route('files.download', $this->file))->assertOk()->streamedContent());
        $this->get(route('files.download', [$this->file, 'version' => $this->file->refresh()->workingVersion()->id]))->assertForbidden();
        $this->publish('2026-11-02');
        $this->assertSame($version->id, $this->page($this->reader)['versions'][0]['id']);
        $this->travel(32)->days();
        $this->as($this->reader)->get(route('file-manager.show', $this->file))->assertForbidden();
        $this->assertSame('R02', $this->file->refresh()->versionInForce()->revision_code);
        $this->assertCount(2, $this->page($this->author)['distributions']);
        $this->assertSame(1, $this->file->acknowledgements()->count());
        $this->move('send-back', $this->approver, ['comment' => 'Demasiado tarde.'])->assertJsonValidationErrors('comment');
    }

    public function test_stale_content_a_disabled_reviewer_and_other_laboratories_cannot_change_a_release(): void
    {
        $this->reviewer->update(['is_active' => false]);
        $this->submit()->assertJsonValidationErrors('reviewer_ids');
        $this->reviewer->update(['is_active' => true]);
        $this->submit()->assertOk();
        $this->accept($this->reviewer);
        $this->move('approve', $this->approver, ['change_reason' => 'Retroactiva', 'effective_at' => '2026-10-01'])->assertJsonValidationErrors('effective_at');
        $this->move('approve', $this->approver, ['change_reason' => 'Datas', 'effective_at' => '2027-01-02', 'review_due_at' => '2026-11-25'])->assertJsonValidationErrors('review_due_at');
        $this->move('approve', $this->approver, ['context_lab_id' => $this->lab->id + 1, 'change_reason' => 'Outro'])->assertJsonValidationErrors('context_lab_id');
        $this->as($this->author)->putJson(route('files.metadata.update', $this->file), $this->guard() + ['requires_review' => false])->assertUnprocessable();
        Storage::put($this->file->content, 'Ficheiro alterado');
        $this->move('approve', $this->approver, ['change_reason' => 'Inseguro'])->assertJsonValidationErrors('version_id');
        $this->as($this->author)->get(route('files.download', $this->file))->assertStatus(409);
        $this->assertSame('in_review', $this->file->refresh()->status);
        $this->withSession(['impersonate' => true])->move('approve', $this->approver, ['change_reason' => 'Inseguro'])->assertForbidden();
    }

    public function test_browser_drafts_return_to_their_record_and_conflicting_names_do_not_overwrite_a_revision(): void
    {
        $fields = fn (): array => [
            'file' => UploadedFile::fake()->createWithContent('Recepção.txt', "Âmbito\nRecepção de pedidos."),
            'document_number' => 'IT-25', 'document_type' => 'Instrução', 'requires_review' => '1',
            'change_reason' => 'Primeira emissão', 'context_lab_id' => $this->lab->id,
        ];
        $headers = ['X-Inertia' => 'true'];
        $this->as($this->author)->post(route('files.upload'), $fields(), $headers)->assertRedirect();
        $draft = VAPFile::query()->where('lab_id', $this->lab->id)->where('document_number', 'IT-25')->sole();
        $this->assertTrue($draft->requires_review);
        $this->assertSame('draft', $draft->state());
        $this->post(route('files.upload'), $fields(), $headers)->assertSessionHasErrors('file');
        $this->assertSame(1, $draft->versions()->count());
        $this->get(route('file-manager.content', [$draft, $draft->workingVersion()]))->assertOk()->assertStreamedContent("Âmbito\nRecepção de pedidos.");
        $this->post(route('files.upload'), [...$fields(), 'context_lab_id' => $this->lab->id + 1], $headers)->assertSessionHasErrors('context_lab_id');
        $this->get(route('file-manager', ['state' => 'draft']))->assertOk()->assertInertia(fn ($page) => $page->where('labId', $this->lab->id)
            ->where('readOnly', false)->where('documents.total', 2)->has('documents.data.0.control_revision')->has('documents.data.0.version_id'));
    }

    public function test_metadata_and_names_are_bound_to_the_current_draft_and_cannot_rewrite_an_issued_document(): void
    {
        $guard = $this->guard();
        $this->as($this->author)->putJson(route('files.metadata.update', $this->file), $guard + ['category' => 'Gestão'])->assertOk();
        $this->putJson(route('files.metadata.update', $this->file), $guard + ['category' => 'Alteração concorrente'])->assertJsonValidationErrors('version_id');
        $this->putJson(route('files.metadata.update', $this->file), $this->guard() + ['requires_review' => false])->assertJsonValidationErrors('requires_review');
        $this->putJson(route('files.rename', $this->file), $this->guard() + ['name' => 'Prazos da recepção.txt'])->assertOk();
        $this->publish();
        $this->as($this->author)->putJson(route('files.metadata.update', $this->file), $this->guard() + ['category' => 'Nova categoria'])->assertJsonValidationErrors('file');
        $this->putJson(route('files.rename', $this->file), $this->guard() + ['name' => 'Substituição.txt'])->assertJsonValidationErrors('name');
        $version = $this->file->refresh()->versionInForce();
        $this->assertSame('Gestão', $version->issue['category']);
        $this->assertSame('Prazos da recepção.txt', $version->issue['name']);
        $this->assertSame($version->id, $this->page($this->author)['document']['version_id']);
    }

    public function test_quality_workspace_follows_review_tasks_and_deadlines_of_the_actual_issued_revision(): void
    {
        foreach ([$this->author, $this->approver, $this->reviewer, $this->reader] as $actor) {
            $actor->givePermissionTo(Permission::findOrCreate('view_activity_log', 'web'));
        }
        $agenda = function (User $actor): array {
            return $this->as($actor)->get(route('qms.index'))->assertOk()->viewData('page')['props'];
        };
        $this->submit()->assertSuccessful();
        $this->assertSame('Dar parecer sobre R01', collect($agenda($this->reviewer)['agenda'])->firstWhere('tool', 'documents')['note']);
        $this->assertNull(collect($agenda($this->approver)['agenda'])->firstWhere('tool', 'documents'));
        $this->accept($this->reviewer);
        $this->assertSame('Decidir aprovação de R01', collect($agenda($this->approver)['agenda'])->firstWhere('tool', 'documents')['note']);
        $this->move('approve', $this->approver, ['change_reason' => 'Edição de teste.', 'review_due_at' => '2026-10-25'])->assertOk();
        $this->assertSame(0, $agenda($this->reader)['summary']['documents_due_review']);
        $this->move('distribute', $this->author, ['recipient_ids' => [$this->reader->id], 'due_on' => '2026-10-12'])->assertOk();
        $this->assertSame('2026-10-12', collect($agenda($this->reader)['agenda'])->firstWhere('tool', 'documents')['due']);
        $this->draft('Texto da próxima edição.')->assertOk();
        $this->assertSame(1, $agenda($this->author)['coverage']['effective_controlled_documents']);
        $this->publish('2026-11-02');
        $rows = $agenda($this->reader);
        $this->assertSame('2026-10-25', $rows['dueDocumentReviews'][0]['review_due_at']);
        $this->assertSame('PT-04 Prazos.txt', $rows['dueDocumentReviews'][0]['name']);
        $this->travel(32)->days();
        $this->assertSame(0, $agenda($this->author)['summary']['documents_due_review']);
        $this->assertNull(collect($agenda($this->reader)['agenda'])->firstWhere('tool', 'documents'));
    }

    public function test_the_revision_control_sheet_is_restricted_to_document_managers_and_an_exact_edition(): void
    {
        $this->publish();
        $version = $this->file->refresh()->versionInForce();
        $this->move('distribute', $this->author, ['recipient_ids' => [$this->reader->id], 'due_on' => '2026-10-12'])->assertSuccessful();
        $this->move('acknowledge', $this->reader)->assertSuccessful();
        $url = route('file-manager.report', [$this->file, $version]);
        $this->as($this->reader)->get($url)->assertForbidden();
        $this->as($this->author)->get(route('file-manager.report', [$this->file, $this->file->id]))->assertNotFound();
        $this->draft('Nova edição por aprovar.')->assertOk();
        $pdf = $this->get($url)->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
        $this->assertStringContainsString('no-store', $pdf->headers->get('Cache-Control'));
        $this->withSession(['impersonate' => 1])->get($url)->assertForbidden();
    }

    public function test_stale_retirement_and_hidden_editions_are_rejected_and_archiving_preserves_the_review_record(): void
    {
        $this->publish();
        $guard = $this->guard();
        $this->move('reviewed', $this->approver, ['change_reason' => 'Verificação concluída.', 'review_due_at' => '2027-06-01'])->assertOk();
        $this->as($this->author)->postJson(route('files.obsolete', $this->file), $guard + ['change_reason' => 'Instrução substituída.'])->assertJsonValidationErrors('version_id');
        $this->postJson(route('files.archive', $this->file), $guard)->assertJsonValidationErrors('version_id');
        $this->postJson(route('files.upload'), [
            'file' => UploadedFile::fake()->createWithContent('PT-04 Prazos.txt', 'Confirmar a data.'),
            'override' => true, 'change_reason' => 'Igual.',
        ] + $this->guard())->assertJsonValidationErrors('file');
        $this->assertSame(1, $this->file->versions()->count());
        $this->move('distribute', $this->author, ['recipient_ids' => [$this->reader->id], 'due_on' => '2026-10-12'])->assertSuccessful();
        $this->draft('Texto da próxima edição.')->assertOk();
        $this->as($this->reader)->get(route('file-manager.show', [$this->file, 'version' => $this->file->id]))->assertNotFound();
        $this->get(route('file-manager.show', [$this->file, 'version' => $this->file->refresh()->workingVersion()->id]))->assertForbidden();
        $this->get(route('file-manager.show', [$this->file, 'version' => $guard['version_id']]))->assertOk();
        $this->file->permissions()->create(['user_id' => $this->reviewer->id, 'access_level' => 'write']);
        $this->as($this->reviewer)->postJson(route('files.archive', $this->file), $this->guard())->assertForbidden();
        $this->as($this->author)->postJson(route('files.archive', $this->file), $this->guard())->assertOk();
        $this->as($this->reviewer)->postJson(route('files.restore', $this->file), $this->guard())->assertForbidden();
        $hold = $this->page($this->author)['document']['deletion_hold'];
        $this->assertStringContainsString('evidência', $hold);
        $this->get(route('file-manager', ['view' => 'archived']))->assertInertia(fn ($page) => $page->where('documents.data.0.deletion_hold', $hold));
        $this->as($this->author)->deleteJson(route('files.destroy', $this->file), $this->guard())->assertJsonValidationErrors('file');
        $this->postJson(route('files.restore', $this->file), $this->guard())->assertOk();
        $this->assertSame('draft', $this->file->refresh()->state());
        $this->assertSame($guard['version_id'], $this->file->versionInForce()->id);
    }

    public function test_a_copy_is_indexed_by_its_issued_details_until_the_replacement_takes_effect(): void
    {
        $this->as($this->author)->putJson(route('files.metadata.update', $this->file), $this->guard() + [
            'category' => 'Recepção', 'document_type' => 'Procedimento',
        ])->assertOk();
        $this->publish();
        $this->move('distribute', $this->author, ['recipient_ids' => [$this->reader->id], 'due_on' => '2026-10-10'])->assertOk();
        $this->draft('Texto em preparação.')->assertOk();
        $this->putJson(route('files.rename', $this->file), $this->guard() + ['name' => 'Plano confidencial.txt'])->assertOk();
        $this->putJson(route('files.metadata.update', $this->file), $this->guard() + [
            'category' => 'Direcção', 'document_type' => 'Estratégia', 'document_number' => 'PE-02', 'owner_id' => $this->approver->id,
        ])->assertOk();
        $search = fn (User $actor, array $criteria): array => $this->as($actor)->get(route('file-manager', $criteria))->assertOk()->viewData('page')['props'];
        $published = $search($this->reader, ['q' => 'Prazos', 'type' => 'Procedimento']);
        $this->assertSame('PT-04', $published['documents']['data'][0]['document_number']);
        $this->assertSame(['Recepção'], $published['categories']);
        $this->assertSame(['Procedimento'], $published['types']);
        $this->assertSame([], $search($this->reader, ['q' => 'confidencial'])['documents']['data']);
        $this->assertSame([], $search($this->reader, ['q' => $this->approver->name])['documents']['data']);
        $this->assertNotSame($this->approver->name, $this->page($this->reader)['document']['owner']);
        $this->assertCount(1, $search($this->author, ['q' => 'confidencial', 'type' => 'Estratégia'])['documents']['data']);
        $this->publish(today()->toDateString());
        $this->assertSame('R02', $this->file->refresh()->versionInForce()->revision_code);
        $this->as($this->reader)->get(route('file-manager.show', $this->file))->assertForbidden();
    }
}
