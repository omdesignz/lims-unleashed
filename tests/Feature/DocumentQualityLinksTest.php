<?php

namespace Tests\Feature;

use App\Models\AuditCheck;
use App\Models\InternalAudit;
use App\Models\User;
use App\Models\VAPFile;
use App\Models\VAPLab;
use App\Services\LaboratoryGuide;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Permission;
use Tests\Concerns\ExercisesImprovements;
use Tests\TestCase;

final class DocumentQualityLinksTest extends TestCase
{
    use ExercisesImprovements;

    private VAPFile $file;

    private function issue(): void
    {
        Storage::fake(config('filesystems.default'));
        $upload = $this->asMember(null)->post(route('files.upload'), [
            'file' => UploadedFile::fake()->createWithContent('IT-12.txt', 'Confirmar os prazos.'),
            'document_number' => 'IT-12', 'document_type' => 'Instrução',
        ])->assertCreated();
        $this->file = VAPFile::query()->findOrFail($upload->json('data.id'));
        $this->asMember(null)->postJson(route('files.approve', $this->file), ['change_reason' => 'Primeira emissão.'])->assertSuccessful();
        $this->file->refresh();
    }

    /** @param array<string,mixed> $values */
    private function link(array $values, ?User $actor = null): TestResponse
    {
        return $this->asMember($actor)->postJson(route('file-manager.links.store'), $values);
    }

    /** @param array<string,mixed> $panel
     * @return array<string,mixed>
     */
    private function fields(array $panel, string $purpose = 'change'): array
    {
        return [
            'context_lab_id' => $this->lab->id, 'operation' => 'link', 'source_type' => $panel['source']['type'],
            'source_id' => $panel['source']['id'], 'source_revision' => $panel['source']['revision'],
            'file_id' => $this->file->id, 'version_id' => $this->file->versionInForce()->id, 'purpose' => $purpose,
            'reason' => 'Esclarecer o prazo a indicar ao cliente.', 'due_on' => $purpose === 'change' ? today()->addDays(3)->toDateString() : null,
        ];
    }

    /** @return array<string,mixed> */
    private function panels(string $url, ?User $actor = null): array
    {
        return $this->asMember($actor)->get($url)->assertOk()->viewData('page')['props'];
    }

    public function test_a_change_request_blocks_effectiveness_until_a_later_periodic_review_is_justified_and_answered(): void
    {
        $this->issue();
        $this->start();
        $this->work('plan', $this->plan())->assertRedirect();
        $this->completeAll();
        $request = $this->fields($this->panels($this->item->url())['qualityDocuments']);
        $this->link($request)->assertRedirect();
        $this->link($request)->assertJsonValidationErrors('version_id');
        $this->travel(7)->days();
        $panel = $this->panels($this->item->url(), $this->reviewer)['qualityDocuments'];
        $this->assertTrue($panel['blocked']);
        $this->assertCount(0, $panel['entries']);
        $this->assertTrue($this->details()['blocked']);
        $this->work('verify', [...$this->checkFields(), 'result' => 8], $this->reviewer)->assertJsonValidationErrors('outcome');
        $file = route('file-manager.show', $this->file);
        $entry = $this->panels($file)['qualityDocuments']['entries'][0];
        $this->assertTrue($entry['late']);
        $this->assertSame($this->item->url(), $entry['source']['url']);
        $reply = [...$request, 'operation' => 'respond', 'link_id' => $entry['id'], 'reason' => 'A instrução cobre a confirmação. Reforçar a formação.'];
        $this->link($reply)->assertJsonValidationErrors('version_id');
        $this->postJson(route('files.reviewed', $this->file), [
            'review_due_at' => today()->addYear()->toDateString(), 'change_reason' => 'O ponto 4 já exige confirmação.',
        ])->assertSuccessful();
        $this->assertSame('unchanged', $this->panels($file)['qualityDocuments']['entries'][0]['evidence']);
        $this->link($reply)->assertRedirect();
        $this->link($reply)->assertJsonValidationErrors('link_id');
        $this->assertFalse($this->details()['blocked']);
        $this->work('verify', [...$this->checkFields(), 'result' => 8], $this->reviewer)->assertRedirect();
        $this->assertSame('effective', $this->item->refresh()->status);
        $this->link([...$request, 'due_on' => today()->toDateString()])->assertJsonValidationErrors('source_id');
    }

    public function test_a_non_conformity_keeps_the_original_revision_and_requires_the_new_edition_to_actually_enter_force(): void
    {
        $this->issue();
        $this->openCase()->forceFill(['plan_started_at' => null])->save();
        $request = $this->fields($this->dossier()['qualityDocuments']);
        $this->link($request)->assertRedirect();
        $entry = $this->dossier()['qualityDocuments']['entries'][0];
        $this->transition('resolve')->assertRedirect();
        $this->transition('verify')->assertJsonValidationErrors('transition');
        $this->postJson(route('files.revise', $this->file), [
            'file' => UploadedFile::fake()->createWithContent('IT-12.txt', 'Indicar o prazo na proposta.'),
            'change_reason' => 'Clarificação do ponto 4.',
        ])->assertSuccessful();
        $reply = [...$request, 'operation' => 'respond', 'link_id' => $entry['id'], 'version_id' => $this->file->refresh()->workingVersion()->id];
        $this->link($reply)->assertJsonValidationErrors('version_id');
        $this->postJson(route('files.approve', $this->file), [
            'effective_at' => today()->addDay()->toDateString(), 'change_reason' => 'Ponto 4 esclarecido.',
        ])->assertSuccessful();
        $this->link($reply)->assertJsonValidationErrors('version_id');
        $this->travel(1)->days();
        $this->link($reply)->assertRedirect();
        $entry = $this->dossier()['qualityDocuments']['entries'][0];
        $this->assertSame('revised', $entry['outcome']);
        $this->assertSame('R01', $entry['revision']);
        $this->assertSame('R02', $entry['response']);
        $this->assertStringContainsString($request['version_id'], $entry['url']);
        $this->assertStringContainsString($reply['version_id'], $entry['response_url']);
        $this->transition('verify')->assertRedirect();
    }

    public function test_audit_criteria_are_references_and_a_finding_requires_documentary_follow_up(): void
    {
        $this->issue();
        $this->operator->givePermissionTo(Permission::findOrCreate('manage_audits', 'web'));
        $audit = InternalAudit::factory()->create(['lab_id' => $this->lab->id, 'lead_auditor_id' => $this->operator->id, 'status' => InternalAudit::RUNNING, 'started_at' => now()]);
        $check = AuditCheck::factory()->create(['lab_id' => $this->lab->id, 'audit_id' => $audit->id, 'verdict' => 'observation', 'evidence' => 'Absência de indicação do prazo.', 'answered_by_id' => $this->operator->id, 'answered_at' => now()])->refresh();
        $props = $this->panels($check->findingUrl());
        $this->link($this->fields($props['qualityDocuments']))->assertJsonValidationErrors('purpose');
        $this->link($this->fields($props['qualityDocuments'], 'reference'))->assertRedirect();
        $request = $this->fields($props['findingDocuments'][$check->id]);
        $this->link($request)->assertRedirect();
        $result = $this->panels($check->findingUrl());
        $this->assertTrue($result['checks'][0]['protected']);
        $this->assertFalse($result['qualityDocuments']['blocked']);
        $this->assertTrue($result['findingDocuments'][$check->id]['blocked']);
        $follow = fn () => $this->postJson(route('internal-audits.checks.follow-up', [$audit, $check]), [
            'context_lab_id' => $this->lab->id, 'operation' => 'complete', 'revision' => $check->fresh()->revision(), 'note' => 'Verificados os documentos.',
        ]);
        $follow()->assertJsonValidationErrors('operation');
        $withdraw = [...$request, 'operation' => 'withdraw', 'link_id' => $result['findingDocuments'][$check->id]['entries'][0]['id']];
        $this->link([...$withdraw, 'reason' => ' '])->assertJsonValidationErrors('reason');
        $this->link([...$withdraw, 'reason' => 'O pedido duplicava outro já registado.'])->assertRedirect();
        $follow()->assertRedirect();
        $this->assertSame('withdrawn', $this->panels($check->findingUrl())['findingDocuments'][$check->id]['entries'][0]['outcome']);
    }

    public function test_search_and_mutations_are_scoped_to_both_records_and_the_active_laboratory(): void
    {
        $this->issue();
        $this->openCase();
        $request = $this->fields($this->dossier()['qualityDocuments']);
        $query = ['context_lab_id' => $this->lab->id, 'source_type' => 'non_conformity'];
        $url = route('file-manager.links.search', $query + ['source_id' => $this->record->id, 'term' => 'IT-12']);
        $this->getJson($url)->assertOk()->assertJsonCount(1)->assertJsonPath('0.version_id', $request['version_id']);
        $this->getJson(route('file-manager.links.search', $query + ['file_id' => $this->file->id, 'term' => $this->record->nc_number]))
            ->assertOk()->assertJsonPath('0.revision', $request['source_revision']);
        $this->asMember($this->owner)->getJson($url)->assertForbidden();
        $manager = $this->member(['view_occurrences', 'edit_occurrences']);
        $this->asMember($manager)->getJson($url)->assertExactJson([]);
        $this->link($request, $manager)->assertNotFound();
        $this->link([...$request, 'context_lab_id' => VAPLab::factory()->create()->id])->assertForbidden();
        $this->link([...$request, 'source_revision' => str_repeat('0', 64)])->assertJsonValidationErrors('source_id');
        $this->withSession(['impersonate' => 1]);
        $this->link($request)->assertForbidden();
        $this->assertDatabaseMissing('v_file_quality_links', ['file_id' => $this->file->id]);
    }

    public function test_a_missing_procedure_can_be_drafted_from_an_improvement_and_requires_a_real_release(): void
    {
        Storage::fake(config('filesystems.default'));
        $this->start();
        $panel = fn (): array => $this->panels($this->item->url())['qualityDocuments'];
        $source = $panel()['source'];
        $origin = [
            'source_type' => 'improvement', 'source_id' => $this->item->id, 'source_revision' => $source['revision'],
            'reason' => 'Falta uma instrução sobre os prazos.', 'due_on' => '2026-10-12',
        ];
        $upload = fn (array $origin, ?User $actor = null) => $this->asMember($actor)->post(route('files.upload'), [
            'file' => UploadedFile::fake()->createWithContent('IT-16.txt', 'Confirmar prazos por escrito.'),
            'document_number' => 'IT-16', 'document_type' => 'Instrução', 'context_lab_id' => $this->lab->id,
            'origin' => $origin, 'requires_review' => false, 'is_controlled' => false,
        ]);
        $upload([...$origin, 'source_revision' => str_repeat('9', 64)])->assertSessionHasErrors('origin');
        $upload($origin, $this->owner)->assertForbidden();
        $this->assertDatabaseMissing('v_files', ['lab_id' => $this->lab->id, 'document_number' => 'IT-16']);
        $this->assertSame([], Storage::allFiles());
        $created = $upload($origin)->assertCreated();
        $file = VAPFile::query()->findOrFail($created->json('data.id'));
        $this->assertTrue($file->requires_review);
        $this->assertTrue($file->is_controlled);
        $version = $file->workingVersion();
        $panelData = $panel();
        $this->assertTrue($panelData['blocked']);
        $this->assertSame('create', $panelData['entries'][0]['purpose']);
        $this->assertNull($panelData['entries'][0]['evidence']);
        $this->assertNull($panelData['entries'][0]['issued']);
        $reply = [
            'context_lab_id' => $this->lab->id, 'operation' => 'respond', 'source_type' => 'improvement', 'source_id' => $this->item->id,
            'file_id' => $file->id, 'version_id' => $version->id, 'link_id' => $panelData['entries'][0]['id'], 'reason' => 'Instrução emitida.',
        ];
        $this->link($reply)->assertJsonValidationErrors('version_id');
        $this->postJson(route('files.archive', $file))->assertJsonValidationErrors('file');
        $guard = fn (): array => ['context_lab_id' => $this->lab->id, 'version_id' => $version->id, 'control_revision' => $file->refresh()->control_revision];
        $this->postJson(route('files.submit-review', $file), $guard() + [
            'reviewer_ids' => [$this->reviewer->id], 'approver_id' => $this->operator->id, 'due_date' => '2026-10-07', 'change_reason' => 'Nova instrução.',
        ])->assertOk();
        $this->asMember($this->reviewer)->postJson(route('files.opinion', $file), $guard() + [
            'task_id' => $file->tasks()->sole()->id, 'comment' => 'Os prazos estão definidos.',
        ])->assertOk();
        $this->asMember(null)->postJson(route('files.approve', $file), $guard() + ['change_reason' => 'Aprovada.'])->assertOk();
        $this->assertSame('issued', $panel()['entries'][0]['evidence']);
        $this->link($reply)->assertRedirect();
        $this->assertFalse($panel()['blocked']);
        $this->assertSame('issued', $panel()['entries'][0]['outcome']);
        $this->post(route('files.upload'), [
            'file' => UploadedFile::fake()->createWithContent('Outra instrução.txt', 'Nova redacção.'),
            'document_number' => 'IT-16',
        ])->assertSessionHasErrors('document_number');
    }

    public function test_an_already_scheduled_release_needs_a_later_review_before_it_can_answer_a_request(): void
    {
        $this->issue();
        $this->openCase();
        $this->asMember(null)->postJson(route('files.revise', $this->file), [
            'file' => UploadedFile::fake()->createWithContent('IT-12.txt', 'Indicar o prazo na proposta.'),
            'change_reason' => 'Alterar o ponto 4.',
        ])->assertSuccessful();
        $this->postJson(route('files.approve', $this->file), [
            'effective_at' => today()->addDay()->toDateString(), 'change_reason' => 'Confirmado.',
        ])->assertSuccessful();
        $this->travel(2)->minutes();
        $request = $this->fields($this->dossier()['qualityDocuments']);
        $this->link($request)->assertRedirect();
        $entry = $this->dossier()['qualityDocuments']['entries'][0];
        $this->travel(1)->days();
        $reply = [...$request, 'operation' => 'respond', 'link_id' => $entry['id'], 'version_id' => $this->file->refresh()->versionInForce()->id];
        $this->link($reply)->assertJsonValidationErrors('version_id');
        $this->postJson(route('files.reviewed', $this->file), [
            'review_due_at' => today()->addYear()->toDateString(), 'change_reason' => 'O ponto 4 já responde ao pedido.',
        ])->assertSuccessful();
        $this->link($reply)->assertRedirect();
        $entry = $this->dossier()['qualityDocuments']['entries'][0];
        $this->assertSame('unchanged', $entry['outcome']);
        $this->assertSame('R02', $entry['response']);
    }

    public function test_quality_search_and_the_master_list_use_the_published_identity_even_for_an_editor_and_a_legacy_release(): void
    {
        $this->issue();
        $this->openCase();
        $this->file->versionInForce()->update(['issue' => null]);
        $this->asMember(null)->postJson(route('files.revise', $this->file), [
            'file' => UploadedFile::fake()->createWithContent('IT-12.txt', 'Em preparação.'),
            'change_reason' => 'Proposta de substituição.',
        ])->assertSuccessful();
        $this->putJson(route('files.metadata.update', $this->file), [
            'document_number' => 'IT-PRIVADO', 'is_controlled' => false,
        ])->assertSuccessful();
        $this->assertSame('IT-12', $this->file->refresh()->versionInForce()->issue['document_number']);
        $query = ['context_lab_id' => $this->lab->id, 'source_type' => 'non_conformity', 'source_id' => $this->record->id];
        $this->getJson(route('file-manager.links.search', $query + ['term' => 'PRIVADO']))->assertExactJson([]);
        $this->getJson(route('file-manager.links.search', $query + ['term' => 'IT-12']))->assertOk()->assertJsonCount(1)->assertJsonPath('0.reference', 'IT-12');
        $this->link($this->fields($this->dossier()['qualityDocuments'], 'reference'))->assertRedirect();
        $this->assertSame('IT-12', $this->dossier()['qualityDocuments']['entries'][0]['reference']);
        $this->assertSame('IT-12', VAPFile::query()->catalogue()->where('catalogue_is_controlled', true)->findOrFail($this->file->id)->catalogue_document_number);
        $coverage = app(LaboratoryGuide::class)->coverage($this->lab->id);
        $this->assertSame(1, $coverage['effective_controlled_documents']);
        $this->assertSame(1, $coverage['controlled_documents']);
    }
}
