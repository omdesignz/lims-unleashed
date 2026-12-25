<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use App\Models\VAPFile;
use App\Models\VAPLab;
use App\Models\WorkflowTask;
use App\Notifications\OperationalNotification;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class DocumentLibraryTest extends TestCase
{
    use DatabaseTransactions;

    private VAPLab $lab;

    private User $author;

    private User $reader;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(config('filesystems.default', 'local'));
        Notification::fake();
        $this->lab = VAPLab::factory()->create();
        $this->author = $this->member();
        $this->reader = $this->member();
        $this->actingAs($this->author)->withSession(['active_lab_id' => $this->lab->id]);
    }

    public function test_a_document_open_to_the_laboratory_is_consulted_only_in_the_revision_in_force(): void
    {
        $file = $this->document('PT-01 Chumbo.txt', 'Primeira', ['document_number' => 'PT-01', 'lab_access' => true]);

        // Nothing is in force yet: nobody else is told that it exists.
        $this->actingAs($this->reader)->get(route('file-manager'))->assertInertia(fn (Assert $page) => $page->where('documents.total', 0)->where('counts.effective', 0));
        $this->get(route('file-manager.show', $file))->assertForbidden();
        $this->get(route('files.download', $file))->assertForbidden();

        $this->actingAs($this->author);
        $this->approve($file);
        $this->travel(1)->minutes();
        $this->revise($file, 'Segunda');
        [$first, $second] = $file->versions()->orderBy('revision_code')->get()->all();

        $this->actingAs($this->reader)->get(route('file-manager'))->assertInertia(fn (Assert $page) => $page
            ->where('documents.total', 1)->where('documents.data.0.state', 'effective')->where('documents.data.0.revision', 'R01')->where('documents.data.0.level', 'consult'));
        $this->get(route('file-manager.show', $file))->assertInertia(fn (Assert $page) => $page->component('VAPFileManager/Show')
            ->has('versions', 1)->where('versions.0.id', $first->id)->where('can', ['read' => false, 'write' => false, 'approve' => false])
            ->missing('access')->missing('history')->missing('people')->missing('tasks'));
        $this->assertSame('Primeira', $this->get(route('files.download', $file))->assertOk()->streamedContent());
        $this->assertSame('Primeira', $this->get(route('file-manager.content', $file))->assertOk()->streamedContent());
        $this->get(route('file-manager.content', ['file' => $file, 'version' => $second->id]))->assertForbidden();
        $this->get(route('files.versions', $file))->assertForbidden();
        $this->get(route('files.show', $file))->assertForbidden();

        $this->actingAs($this->author)->get(route('file-manager.show', $file))->assertInertia(fn (Assert $page) => $page
            ->has('versions', 2)->where('document.state', 'draft')->where('document.in_force.revision_code', 'R01')->where('can.approve', true));
        $this->assertSame('Segunda', $this->get(route('files.download', ['file' => $file, 'version' => $second->id]))->streamedContent());
        $this->post(route('files.obsolete', $file), ['change_reason' => 'Método abandonado'])->assertOk();
        $this->actingAs($this->reader)->get(route('file-manager.content', $file))->assertForbidden();
    }

    public function test_an_approved_revision_waits_for_its_date_and_the_one_before_stays_in_force(): void
    {
        $file = $this->document('PT-02.txt', 'Primeira');
        $this->approve($file);
        $this->travel(1)->days();
        $this->revise($file, 'Segunda');
        $this->approve($file, ['effective_at' => today()->addDays(10)->toDateString()]);

        $state = fn (): array => [$file->fresh('versions')->state(), $file->fresh('versions')->versionInForce()?->revision_code];
        $this->assertSame(['approved', 'R01'], $state());
        $this->post(route('files.approve', $file), ['change_reason' => 'Outra vez'])->assertSessionHasErrors('change_reason');
        $this->travel(11)->days();
        $this->assertSame(['effective', 'R02'], $state());
        $this->get(route('file-manager', ['state' => 'effective']))->assertInertia(fn (Assert $page) => $page->where('documents.total', 1)->where('counts.effective', 1)->where('counts.approved', 0));
    }

    public function test_editing_the_details_of_a_document_never_decides_its_state(): void
    {
        $file = $this->document('PT-03.txt', 'Texto', ['status' => 'effective', 'category' => 'Ensaios']);
        $this->assertSame('draft', $file->status);
        $this->approve($file);

        $this->put(route('files.metadata.update', $file), ['document_number' => 'PT-03', 'status' => 'obsolete', 'requires_acknowledgement' => true, 'review_interval_months' => 24])->assertOk();

        $file->refresh();
        $this->assertSame(['effective', 'PT-03', 'Ensaios', true, 24], [$file->status, $file->document_number, $file->category, $file->requires_acknowledgement, $file->review_interval_months]);
        $this->assertNotNull($file->approved_at);

        $writer = $this->member();
        $file->permissions()->create(['user_id' => $writer->id, 'access_level' => 'write']);
        $this->actingAs($writer)->put(route('files.metadata.update', $file), ['lab_access' => true])->assertForbidden();
        $this->put(route('files.metadata.update', $file), ['category' => 'Metais'])->assertOk();
        $this->post(route('files.approve', $file), ['change_reason' => 'Eu próprio'])->assertForbidden();
    }

    public function test_the_person_asked_for_an_opinion_can_read_the_document_and_give_it(): void
    {
        $file = $this->document('PT-04.txt', 'Texto');
        $this->post(route('files.submit-review', $file), ['assigned_to' => $this->reader->id, 'change_reason' => 'Primeira emissão'])->assertOk();

        Notification::assertSentTo($this->reader, OperationalNotification::class, fn (OperationalNotification $notification): bool => $notification->payload['key'] === 'documents.controlled_file.review_requested');
        $task = WorkflowTask::query()->where('file_id', $file->id)->sole();
        $this->actingAs($this->reader)->get(route('file-manager', ['state' => 'mine']))->assertInertia(fn (Assert $page) => $page->where('documents.total', 1)->where('counts.mine', 1));
        $this->get(route('file-manager.show', $file))->assertInertia(fn (Assert $page) => $page->where('can.read', true)->where('can.write', false)->where('tasks.0.mine', true));
        $this->post(route('workflow.tasks.add-comment', $task), ['comment' => 'Falta a temperatura.'])->assertOk();
        $this->actingAs($this->member())->put(route('workflow.tasks.update-status', $task), ['status' => 'completed'])->assertForbidden();

        $this->actingAs($this->reader)->post(route('files.send-back', $file), ['comment' => 'Indique a temperatura da estufa.'])->assertOk();
        $this->assertSame(['draft', 'rejected', 2], [$file->fresh()->status, $task->fresh()->status, $task->comments()->count()]);
        $this->post(route('files.send-back', $file), ['comment' => 'De novo'])->assertForbidden();
        $this->actingAs($this->author)->post(route('files.send-back', $file), ['comment' => 'De novo'])->assertSessionHasErrors('comment');
    }

    public function test_reading_is_confirmed_once_per_revision(): void
    {
        $file = $this->document('PT-05.txt', 'Primeira', ['lab_access' => true, 'requires_acknowledgement' => true]);
        $this->approve($file);
        $first = $file->versions()->sole();
        $this->get(route('file-manager'))->assertInertia(fn (Assert $page) => $page->where('counts.unread', 0));

        $this->actingAs($this->reader)->get(route('file-manager'))->assertInertia(fn (Assert $page) => $page->where('counts.unread', 1)->where('documents.data.0.unread', true));
        foreach (range(1, 2) as $_) {
            $this->post(route('files.acknowledge', $file), ['version_id' => $first->id])->assertOk();
        }
        $this->assertSame(1, $file->acknowledgements()->count());
        $this->get(route('file-manager.show', $file))->assertInertia(fn (Assert $page) => $page->where('reading.confirmed', 1)->where('reading.expected', 1)->whereNot('reading.mine', null)->where('reading.people', null));

        $this->actingAs($this->author);
        $this->travel(1)->minutes();
        $this->revise($file, 'Segunda');
        $this->approve($file);
        $this->actingAs($this->reader)->post(route('files.acknowledge', $file), ['version_id' => $first->id])->assertSessionHasErrors('version_id');
        $this->get(route('file-manager', ['state' => 'unread']))->assertInertia(fn (Assert $page) => $page->where('documents.total', 1)->where('documents.data.0.in_force.revision_code', 'R02'));
        $this->actingAs($this->author)->get(route('file-manager.show', $file))->assertInertia(fn (Assert $page) => $page->where('reading.confirmed', 0)->where('reading.people.0.name', $this->reader->name)->where('reading.people.0.at', null));
    }

    public function test_a_periodic_review_is_confirmed_without_a_new_revision(): void
    {
        $file = $this->document('PT-06.txt', 'Texto', ['review_interval_months' => 6]);
        $this->post(route('files.reviewed', $file), ['review_due_at' => today()->addYear()->toDateString()])->assertStatus(422);
        $this->approve($file);
        $this->assertSame(today()->addMonths(6)->toDateString(), $file->fresh()->review_due_at->toDateString());

        $this->travel(170)->days();
        $this->get(route('file-manager', ['state' => 'review_due']))->assertInertia(fn (Assert $page) => $page->where('documents.total', 1));
        $this->post(route('files.reviewed', $file), ['review_due_at' => today()->toDateString()])->assertSessionHasErrors('review_due_at');
        $this->post(route('files.reviewed', $file), ['review_due_at' => today()->addYear()->toDateString()])->assertOk();

        $file->refresh();
        $this->assertSame(['R01', $this->author->id, today()->addYear()->toDateString()], [$file->revision_code, $file->last_reviewed_by, $file->review_due_at->toDateString()]);
        $this->get(route('file-manager', ['state' => 'review_due']))->assertInertia(fn (Assert $page) => $page->where('documents.total', 0));
    }

    public function test_what_goes_into_a_folder_is_seen_by_whoever_works_in_it(): void
    {
        $folder = $this->folder('Procedimentos');
        $folder->permissions()->create(['user_id' => $this->reader->id, 'access_level' => 'write']);
        $this->put(route('files.metadata.update', $folder), ['lab_access' => true])->assertOk();

        $file = $this->actingAs($this->reader)->document('PT-07.txt', 'Texto', ['parent_id' => $folder->id]);

        $this->assertTrue($file->lab_access);
        $this->assertEqualsCanonicalizing([$this->author->id, $this->reader->id], $file->permissions()->where('access_level', 'admin')->pluck('user_id')->all());
        $this->actingAs($this->member())->get(route('file-manager', ['folder' => $folder->id]))->assertInertia(fn (Assert $page) => $page
            ->where('folder.level', 'consult')->where('documents.total', 0));
    }

    public function test_access_is_taken_back_but_never_from_whoever_created_the_document(): void
    {
        $file = $this->document('PT-08.txt', 'Texto');
        $this->post(route('files.share', $file), ['user_id' => $this->reader->id, 'access_level' => 'admin'])->assertOk();

        $this->actingAs($this->reader)->delete(route('files.access.revoke', ['file' => $file, 'user' => $this->author]))->assertStatus(422);
        $this->delete(route('files.access.revoke', ['file' => $file, 'user' => $this->reader]))->assertStatus(422);
        $this->actingAs($this->author)->delete(route('files.access.revoke', ['file' => $file, 'user' => $this->reader]))->assertOk();
        $this->actingAs($this->reader)->get(route('file-manager.show', $file))->assertForbidden();
    }

    public function test_archiving_a_folder_reaches_everything_in_it_and_restoring_gives_each_document_its_state_back(): void
    {
        $outer = $this->folder('Fora');
        $inner = $this->folder('Dentro', $outer);
        $approved = $this->document('A.txt', 'A', ['parent_id' => $inner->id]);
        $this->approve($approved);
        $draft = $this->document('B.txt', 'B', ['parent_id' => $inner->id]);

        $this->post(route('files.archive', $outer))->assertOk();
        $this->assertSame([true, true, true], [$inner->fresh()->archived, $approved->fresh()->archived, $draft->fresh()->archived]);
        $this->assertNull($approved->fresh('versions')->versionInForce());
        $this->get(route('file-manager', ['view' => 'archived']))->assertInertia(fn (Assert $page) => $page->where('documents.total', 2)->where('counts.archived', 2));

        $this->post(route('files.restore', $outer))->assertOk();
        $this->assertSame(['effective', 'effective', 'draft'], [$inner->fresh()->status, $approved->fresh()->status, $draft->fresh()->status]);
    }

    public function test_a_document_is_kept_for_as_long_as_its_retention_says(): void
    {
        $file = $this->document('PT-09.txt', 'Texto', ['retention_period_days' => 30]);
        $this->post(route('files.archive', $file))->assertOk();

        $show = route('file-manager.show', $file);
        $this->get($show)->assertInertia(fn (Assert $page) => $page->where('document.deletion_hold', 'Conservar até '.today()->addDays(30)->format('d/m/Y').'.'));
        $this->delete(route('files.destroy', $file))->assertSessionHasErrors('file');
        $this->travel(31)->days();
        $this->get($show)->assertInertia(fn (Assert $page) => $page->where('document.deletion_hold', null));
        $this->delete(route('files.destroy', $file))->assertOk();
        $this->assertModelMissing($file);
    }

    public function test_a_new_revision_may_come_in_a_file_with_another_name(): void
    {
        $file = $this->document('PT-10 Nitratos.txt', 'Texto');
        $same = UploadedFile::fake()->createWithContent('outro.txt', 'Texto');
        $this->post(route('files.revise', $file), ['file' => $same, 'change_reason' => 'Nada mudou'])->assertSessionHasErrors('file');
        $this->post(route('files.revise', $file), ['file' => UploadedFile::fake()->createWithContent('versao final.md', '# Novo')])->assertSessionHasErrors('change_reason');

        $this->post(route('files.revise', $file), ['file' => UploadedFile::fake()->createWithContent('versao final.md', '# Novo'), 'change_reason' => 'Outro formato'])->assertOk();
        $this->assertSame(['PT-10 Nitratos.md', 'R02', 'draft'], array_values($file->fresh()->only(['name', 'revision_code', 'status'])));
        $this->assertSame('Outro formato', Activity::query()->where('log_name', 'document_control')->where('event', 'updated')->latest('id')->first()->getProperty('change_reason'));
    }

    public function test_only_files_that_cannot_run_anything_open_in_the_browser(): void
    {
        $page = $this->document('pagina.html', '<script>alert(1)</script>');
        $response = $this->get(route('file-manager.content', $page))->assertOk();
        $this->assertStringStartsWith('text/plain', $response->headers->get('content-type'));
        $this->assertSame('nosniff', $response->headers->get('x-content-type-options'));

        foreach (['desenho.svg' => 'image/svg+xml', 'folha.xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'] as $name => $type) {
            $file = $this->document($name, '<svg xmlns="http://www.w3.org/2000/svg"/>');
            $file->versions()->update(['mime_type' => $type]);
            $this->get(route('file-manager.content', $file))->assertStatus(415);
        }
    }

    public function test_the_library_stays_inside_its_laboratory_and_searches_all_of_it(): void
    {
        $folder = $this->folder('Química');
        $file = $this->document('PT-11 Cloretos.txt', 'Texto', ['parent_id' => $folder->id, 'document_number' => 'PT-11']);
        $this->get(route('file-manager'))->assertInertia(fn (Assert $page) => $page->component('VAPFileManager/Index')->has('folders', 1)->where('folders.0.documents', 1)->where('documents.total', 0));
        $this->get(route('file-manager', ['q' => 'CLORETOS']))->assertInertia(fn (Assert $page) => $page->where('documents.data.0.id', $file->id));
        $this->get(route('file-manager', ['folder' => $folder->id]))->assertInertia(fn (Assert $page) => $page->where('documents.total', 1)->where('folder.name', 'Química'));

        $other = VAPLab::factory()->create();
        $admin = User::factory()->create(['is_active' => true, 'email_verified_at' => now()]);
        $admin->assignRole(Role::findOrCreate('admin', 'web'));
        DB::table('lab_user')->insert(['lab_id' => $other->id, 'user_id' => $admin->id]);
        $this->actingAs($admin)->withSession(['active_lab_id' => $other->id]);
        $this->get(route('file-manager', ['view' => 'register']))->assertInertia(fn (Assert $page) => $page->where('documents.total', 0)->has('folders', 0));
        $this->get(route('file-manager.show', $file))->assertNotFound();
        $this->get(route('file-manager.content', $file))->assertNotFound();
        $this->post(route('files.acknowledge', $file), ['version_id' => 'x'])->assertNotFound();
        $this->delete(route('files.access.revoke', ['file' => $file, 'user' => $this->reader]))->assertNotFound();
    }

    public function test_the_master_list_is_a_controlled_document(): void
    {
        $this->approve($this->document('PT-12.txt', 'Texto', ['document_number' => 'PT-12']));
        $this->document('Rascunho.txt', 'Texto');

        $this->assertStringStartsWith('%PDF', $this->get(route('file-manager.pdf'))->assertOk()->assertHeader('content-type', 'application/pdf')->getContent());
    }

    public function test_a_page_gets_its_answers_back_on_the_page(): void
    {
        $this->folder('Química');
        $headers = ['X-Inertia' => 'true', 'X-Requested-With' => 'XMLHttpRequest'];
        $this->from(route('file-manager'))->post(route('files.upload-folder'), ['name' => 'Química'], $headers)->assertRedirect(route('file-manager'))->assertSessionHasErrors('name');
        $this->from(route('file-manager'))->post(route('files.upload-folder'), ['name' => 'Física'], $headers)->assertRedirect(route('file-manager'))->assertSessionHas('success');
    }

    private function member(): User
    {
        $user = User::factory()->create(['is_active' => true, 'email_verified_at' => now()]);
        DB::table('lab_user')->insert(['lab_id' => $this->lab->id, 'user_id' => $user->id]);

        return $user;
    }

    /** @param array<string, mixed> $details */
    private function document(string $name, string $text, array $details = []): VAPFile
    {
        return VAPFile::query()->findOrFail($this->post(route('files.upload'), ['file' => UploadedFile::fake()->createWithContent($name, $text), ...$details])->assertCreated()->json('data.id'));
    }

    private function folder(string $name, ?VAPFile $parent = null): VAPFile
    {
        return VAPFile::query()->findOrFail($this->post(route('files.upload-folder'), ['name' => $name, 'parent_id' => $parent?->id])->assertCreated()->json('data.id'));
    }

    private function revise(VAPFile $file, string $text): void
    {
        $this->post(route('files.revise', $file), ['file' => UploadedFile::fake()->createWithContent($file->name, $text), 'change_reason' => 'Correcção'])->assertOk();
    }

    /** @param array<string, mixed> $values */
    private function approve(VAPFile $file, array $values = []): void
    {
        $this->post(route('files.approve', $file), ['change_reason' => 'Conforme', ...$values])->assertOk();
    }
}
