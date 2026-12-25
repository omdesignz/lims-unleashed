<?php

namespace Tests\Feature;

use App\Models\CalibrationStandard;
use App\Models\CalibrationStandardCertificate;
use App\Models\Permission;
use App\Models\User;
use App\Models\VAPLab;
use App\Services\CalibrationTraceability;
use App\Support\CalibrationReferences;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Reference certificates, technical review and the integrity of their provenance. */
class CalibrationTraceabilityTest extends TestCase
{
    use DatabaseTransactions;

    private const ALL = ['view_calibrations', 'add_calibrations', 'edit_calibrations', 'approve_calibrations', 'manage_calibration_resources'];

    private VAPLab $lab;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lab = VAPLab::factory()->create();
    }

    private function member(array $permissions = self::ALL): User
    {
        $user = User::factory()->create(['is_active' => true]);
        foreach ($permissions as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        DB::table('lab_user')->insert(['lab_id' => $this->lab->id, 'user_id' => $user->id]);
        $this->withSession(['active_lab_id' => $this->lab->id]);

        return $user;
    }

    private function standard(array $attributes = []): CalibrationStandard
    {
        return CalibrationStandard::factory()->create(['lab_id' => $this->lab->id, ...$attributes])->refresh();
    }

    private function input(CalibrationStandard $standard, array $overrides = []): array
    {
        return [
            'context_lab_id' => $this->lab->id, 'revision' => $standard->revision(),
            'number' => fake()->unique()->bothify('REF-######'), 'origin' => 'external', 'issuer' => 'Laboratório de referência',
            'method' => 'Comparação gravimétrica CM-24', 'reference' => 'Referência nacional de massa • certificado SI-023',
            'evidence_reference' => 'Arquivo técnico / 24-81', 'calibrated_at' => today()->subMonth()->toDateString(),
            'due_at' => today()->addYear()->toDateString(), 'coverage_factor' => '2,0', 'drift' => '0,00001',
            'values' => [
                ['nominal' => '100', 'value' => '100,00001', 'uncertainty' => '0,00005'],
                ['nominal' => '200', 'value' => '200,00002', 'uncertainty' => '0,00010'],
            ], ...$overrides,
        ];
    }

    private function submitReference(CalibrationStandard $standard, array $values = []): CalibrationStandardCertificate
    {
        $data = $this->input($standard, $values);
        $this->post(route('calibration.standards.certificates.store', $standard), $data)->assertRedirect()->assertSessionHasNoErrors();

        return $standard->certificates()->where('number', $data['number'])->sole();
    }

    private function review(CalibrationStandardCertificate $cert, string $decision = 'approved'): TestResponse
    {
        return $this->post(route('calibration.standards.certificates.review', [$cert->calibration_standard_id, $cert]), [
            'context_lab_id' => $this->lab->id, 'revision' => $cert->revision(), 'decision' => $decision,
            'review_note' => 'Verifiquei a origem, os pontos e a incerteza declarada.',
        ]);
    }

    private function comparison(CalibrationStandardCertificate $parent): array
    {
        return ['origin' => 'comparison', 'reference' => null, 'parent_ids' => [$parent->id], 'calibrated_at' => today()->toDateString()];
    }

    public function test_certificate_requires_review_preserves_corrections_and_checks_private_evidence(): void
    {
        Storage::fake('local');
        $author = $this->member();
        $reviewer = $this->member(['view_calibrations', 'approve_calibrations']);
        $this->actingAs($author);
        $standard = $this->standard();
        $cert = $this->submitReference($standard, [
            'attachment' => UploadedFile::fake()->createWithContent('origem.pdf', '%PDF-1.4 folha de referência'),
            'evidence_reference' => null,
        ]);
        $this->assertSame('pending', $cert->decision);
        $this->assertNotNull(CalibrationReferences::on($this->lab->id, CarbonImmutable::today())->first()['problem']);
        $file = $cert->events[0]['files'][0];
        $url = route('calibration.standards.certificates.evidence', [$standard, $cert, $file['id']]);
        $this->assertSame('%PDF-1.4 folha de referência', $this->get($url)->assertOk()->streamedContent());
        $this->review($cert)->assertSessionHasErrors('decision');
        $this->actingAs($reviewer);
        $this->review($cert, 'returned')->assertSessionHasNoErrors();
        $this->review($cert)->assertSessionHasErrors('revision');
        $this->assertSame('returned', $cert->refresh()->decision);
        $this->actingAs($author)->put(route('calibration.standards.certificates.update', [$standard, $cert]),
            $this->input($standard, ['revision' => $cert->revision(), 'number' => $cert->number]))->assertSessionHasNoErrors();
        $this->actingAs($reviewer);
        $this->review($cert->refresh())->assertSessionHasNoErrors();
        $this->assertSame('approved', $cert->refresh()->decision);
        $this->assertCount(4, $cert->events);
        $this->assertSame($reviewer->id, $cert->reviewed_by_id);
        $this->assertSame('approved', $cert->chain_snapshot[0]['decision']);
        $this->assertNull(CalibrationReferences::on($this->lab->id, CarbonImmutable::today())->first()['problem']);
        $this->get($url)->assertOk();
        $this->actingAs($this->member([]))->get($url)->assertForbidden();
        $this->actingAs($author)->delete(route('calibration.standards.certificates.destroy', [$standard, $cert]))->assertUnprocessable();
        $this->put(route('calibration.standards.certificates.update', [$standard, $cert]), $this->input($standard, ['revision' => $cert->revision()]))->assertUnprocessable();
    }

    public function test_comparison_uses_an_exact_parent_and_freezes_the_chain_without_extending_expiry(): void
    {
        $this->actingAs($this->member());
        $parent = $this->submitReference($this->standard(), ['due_at' => today()->toDateString()]);
        $this->review($parent)->assertSessionHasNoErrors();
        $middle = $this->submitReference($this->standard(), $this->comparison($parent));
        $this->review($middle)->assertSessionHasNoErrors();
        $last = $this->submitReference($this->standard(), $this->comparison($middle));
        $this->review($last)->assertSessionHasNoErrors();
        $this->assertSame([$last->id, $middle->id, $parent->id], array_column($last->refresh()->chain_snapshot, 'id'));
        $this->assertSame([$parent->id, $middle->id, $last->id], CalibrationTraceability::descendants($this->lab->id, [$parent->id]));
        $this->travel(2)->days();
        $available = CalibrationReferences::on($this->lab->id, CarbonImmutable::today());
        $this->assertNotNull($available[$parent->calibration_standard_id]['problem']);
        $this->assertNull($available[$last->calibration_standard_id]['problem']);
        $url = route('calibration.standards.certificates.store', $parent->standard);
        $this->post($url, $this->input($parent->standard, $this->comparison($last)))->assertSessionHasErrors('parent_ids');
        $next = $this->standard();
        $this->post(route('calibration.standards.certificates.store', $next), $this->input($next, $this->comparison($parent)))->assertSessionHasErrors('parent_ids');
    }

    public function test_foreign_pending_or_duplicate_sources_are_refused_and_the_lab_context_is_checked(): void
    {
        $this->actingAs($this->member());
        $source = $this->submitReference($this->standard());
        $foreign = CalibrationStandardCertificate::factory()->create();
        $standard = $this->standard(['kind' => 'scale']);
        $url = route('calibration.standards.certificates.store', $standard);
        $unrelated = CalibrationStandard::factory()->scale()->certified()->create(['lab_id' => $this->lab->id])->certificates()->sole();
        foreach ([$foreign, $source, $unrelated] as $wrong) {
            $this->post($url, $this->input($standard, $this->comparison($wrong)))->assertSessionHasErrors('parent_ids');
        }
        $this->post($url, $this->input($standard, ['context_lab_id' => $foreign->standard->lab_id]))->assertSessionHasErrors('context_lab_id');
        $data = $this->input($standard);
        $data['values'][1] = [...$data['values'][0], 'mark' => 'B'];
        $this->post($url, $data)->assertSessionHasErrors('values.1.nominal');
        $this->post($url, $this->input($standard, ['evidence_reference' => '']))->assertSessionHasErrors('evidence_reference');
        $this->post($url, $this->input($standard, ['values' => [['nominal' => '0', 'value' => '0', 'uncertainty' => '0']]]))->assertSessionHasErrors('values.0.uncertainty');
        $this->withSession(['impersonate' => true])->post($url, $this->input($standard))->assertForbidden();
        $this->assertSame(0, $standard->certificates()->count());
    }

    public function test_a_changed_file_or_a_parent_suspended_after_submission_cannot_be_approved(): void
    {
        Storage::fake('local');
        $operator = $this->member();
        $this->actingAs($operator);
        $source = $this->submitReference($this->standard(), [
            'attachment' => UploadedFile::fake()->createWithContent('origem.pdf', '%PDF-1.4 folha original'),
            'evidence_reference' => null,
        ]);
        $path = $source->getFirstMedia('attachments')->getPathRelativeToRoot();
        Storage::disk('local')->put($path, '%PDF-1.4 substituída');
        $this->review($source)->assertConflict();
        $this->assertSame('pending', $source->refresh()->decision);
        Storage::disk('local')->put($path, '%PDF-1.4 folha original');
        $this->review($source)->assertSessionHasNoErrors();
        $child = $this->submitReference($this->standard(), $this->comparison($source));
        $this->postJson(route('calibration.trace.alert', $source), [
            'context_lab_id' => $this->lab->id, 'revision' => $source->refresh()->revision(),
            'owner_id' => $operator->id, 'due_on' => today()->addWeek()->toDateString(),
            'reason' => 'O emissor pediu a revisão do certificado.',
        ])->assertRedirect();
        $this->review($child)->assertSessionHasErrors('parent_ids');
        $this->assertSame('pending', $child->refresh()->decision);
        $this->get(route('calibration.standards.show', $child->standard))->assertInertia(fn (Assert $p) => $p
            ->where('certificates.0.blocked', true)->where('certificates.0.blocked_nodes.1', $source->id));
        $this->review($child, 'returned')->assertSessionHasNoErrors();
    }

    public function test_the_direct_and_indirect_branches_of_a_shared_reference_remain_distinguishable(): void
    {
        $this->actingAs($this->member());
        $original = $this->submitReference($this->standard());
        $this->review($original)->assertSessionHasNoErrors();
        $direct = $this->submitReference($this->standard(), $this->comparison($original));
        $this->review($direct)->assertSessionHasNoErrors();
        $shared = $this->submitReference($this->standard(), ['parent_ids' => [$direct->id, $original->id]] + $this->comparison($direct));
        $this->review($shared)->assertSessionHasNoErrors();
        $downstream = $this->submitReference($this->standard(), $this->comparison($shared));
        $this->review($downstream)->assertSessionHasNoErrors();
        $this->assertCount(4, $downstream->refresh()->chain_snapshot);
        $this->assertCount(2, $shared->refresh()->chain_snapshot[0]['parent_ids']);
        $roots = CalibrationTraceability::origins($this->lab->id, [$original->id, $direct->id]);
        $this->assertEqualsCanonicalizing([$direct->id, $original->id], $roots[$downstream->id]);
        $this->assertSame([$original->id], $roots[$original->id]);
        $url = route('calibration.standards.show', $original->standard);
        $this->get($url)->assertInertia(fn (Assert $p) => $p
            ->has('usage.children', 3)->where('usage.children.0.blocked', false));
        $this->postJson(route('calibration.trace.alert', $original), [
            'context_lab_id' => $this->lab->id, 'revision' => $original->refresh()->revision(),
            'owner_id' => auth()->id(), 'due_on' => today()->addWeek()->toDateString(),
            'reason' => 'Erro declarado no certificado de origem.',
        ])->assertRedirect();
        $this->get($url)->assertInertia(fn (Assert $p) => $p->has('usage.children', 3)
            ->where('usage.children', fn ($children): bool => collect($children)->every(
                fn ($child): bool => $child['decision'] === 'approved' && $child['blocked'] === true
            )));
    }

    public function test_a_bookmark_must_refer_to_an_exact_certificate_of_the_selected_standard(): void
    {
        $this->actingAs($this->member());
        $standard = $this->standard();
        $historical = $this->submitReference($standard, ['calibrated_at' => today()->subYear()->toDateString()]);
        $current = $this->submitReference($standard);
        $url = route('calibration.standards.show', $standard);
        $this->get($url.'?certificate='.$historical->id)->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('standard.certificate.id', $current->id)->where('certificates.1.id', $historical->id));
        $other = $this->submitReference($this->standard());
        $this->get($url.'?certificate='.$other->id)->assertNotFound();
        $this->get($url.'?certificate='.$historical->id.'x')->assertNotFound();
        $this->get($url.'?certificate[]='.$current->id)->assertNotFound();
    }
}
