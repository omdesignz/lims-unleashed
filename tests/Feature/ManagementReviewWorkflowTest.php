<?php

namespace Tests\Feature;

use App\Models\Complaint;
use App\Models\ManagementReview;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Models\VAPLab;
use App\Notifications\OperationalNotification;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ManagementReviewWorkflowTest extends TestCase
{
    use DatabaseTransactions;

    private VAPLab $lab;

    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-19 10:00:00'));
        Role::findOrCreate('admin', 'web');
        $this->lab = VAPLab::factory()->create();
        $this->operator = $this->member('Edson Quiala', ['view_occurrences', 'add_occurrences', 'edit_occurrences']);
        Notification::fake();
        $this->actingAs($this->operator)->withSession(['active_lab_id' => $this->lab->id]);
    }

    /** @param list<string> $permissions */
    private function member(string $name, array $permissions = []): User
    {
        $user = User::factory()->create(['name' => $name, 'is_active' => true, 'email_verified_at' => now()]);
        DB::table('lab_user')->insert(['lab_id' => $this->lab->id, 'user_id' => $user->id]);
        foreach ($permissions as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }

        return $user;
    }

    /** @param array<string, mixed> $attributes */
    private function review(string $date, array $attributes = []): ManagementReview
    {
        return ManagementReview::query()->create([
            'lab_id' => $this->lab->id, 'reference' => fake()->unique()->bothify('MR-TEST-########'),
            'review_date' => $date, 'scope' => 'Revisão anual', 'status' => 'planned', ...$attributes,
        ]);
    }

    private function complaintReceived(string $date, ?int $labId = null): void
    {
        Complaint::query()->create([
            'lab_id' => $labId ?? $this->lab->id, 'reference' => fake()->unique()->bothify('CMP-MR-########'), 'title' => 'Atraso',
            'description' => 'Atraso', 'status' => 'open', 'severity' => 'low', 'confidentiality_level' => 'internal',
            'reported_by_name' => 'Cliente', 'received_at' => $date,
        ]);
    }

    public function test_the_register_shows_the_next_review_and_the_last_concluded_one(): void
    {
        $this->review('2026-06-18', ['status' => 'completed', 'decisions' => "Contratar\n\nCalibrar"]);
        $late = $this->review('2026-12-01');
        $this->review('2027-06-01');
        $this->review('2026-01-01', ['lab_id' => VAPLab::factory()->create()->id]);

        $this->get(route('management-reviews.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('stats.total', 3)->where('stats.planned', 2)->where('stats.completed', 1)
            ->where('next.id', $late->id)->where('next.is_late', true)
            ->where('reviews.data.2.decisions_count', 2)
            ->has('team', 1));
        $this->get(route('management-reviews.index', ['status' => 'completed']))->assertInertia(fn (Assert $page) => $page->has('reviews.data', 1));
        $this->get(route('management-reviews.index', ['status' => 'outro']))->assertSessionHasErrors('status');
    }

    public function test_scheduling_a_review_opens_its_dossier_as_planned(): void
    {
        $this->post(route('management-reviews.store'), ['review_date' => '2027-01-15', 'scope' => 'Semestral', 'conducted_by_id' => $this->operator->id])
            ->assertRedirect(route('management-reviews.show', $review = ManagementReview::query()->where('lab_id', $this->lab->id)->sole()));
        $this->assertSame('planned', $review->status);
        Notification::assertSentToTimes($this->operator, OperationalNotification::class, 1);

        $outsider = User::factory()->create();
        $this->post(route('management-reviews.store'), ['conducted_by_id' => $outsider->id])->assertSessionHasErrors(['review_date', 'conducted_by_id']);
    }

    public function test_the_inputs_cover_the_time_since_the_previous_review_and_respect_permissions(): void
    {
        $previous = $this->review('2026-06-18', ['status' => 'completed', 'decisions' => 'Contratar']);
        $review = $this->review('2026-12-22', ['status' => 'in_progress']);
        $this->complaintReceived('2026-06-18 09:00:00');
        $this->complaintReceived('2026-06-19 09:00:00');
        $this->complaintReceived('2026-12-10 09:00:00');
        $this->complaintReceived('2026-12-10 09:00:00', VAPLab::factory()->create()->id);

        $this->get(route('management-reviews.show', $review))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('period', ['from' => '2026-06-19', 'to' => '2026-12-19'])
            ->where('previous.id', $previous->id)
            ->where('previous.decisions', 'Contratar')
            ->where('inputs', function ($inputs): bool {
                $inputs = collect($inputs)->keyBy('key');

                // Only what this person may open: no samples, temperatures, suppliers or staff.
                return $inputs->keys()->sort()->values()->all() === ['audits', 'complaints', 'non_conformities', 'objectives', 'occurrences', 'risks'] && $inputs['complaints']['value'] === 2 && $inputs['complaints']['alert'] === true;
            }));

        $first = $this->review('2026-06-01', ['lab_id' => $this->lab->id]);
        $this->get(route('management-reviews.show', $first))->assertInertia(fn (Assert $page) => $page
            ->where('period', ['from' => '2025-06-02', 'to' => '2026-06-01'])->where('previous', null));
    }

    public function test_concluding_needs_a_conclusion_decisions_and_an_approver_and_notifies_once(): void
    {
        $administrator = $this->member('Direcção');
        $administrator->assignRole(Role::findOrCreate('admin', 'web'));
        $review = $this->review('2026-12-19', ['status' => 'in_progress']);
        $update = fn (array $data) => $this->put(route('management-reviews.update', $review), $data);

        $update(['status' => 'completed'])->assertSessionHasErrors(['summary', 'decisions', 'approved_by_id']);

        $conclusion = ['status' => 'completed', 'summary' => 'Adequado.', 'decisions' => 'Contratar.', 'approved_by_id' => $administrator->id];
        $update($conclusion)->assertSessionHasNoErrors();
        $approvedAt = $review->refresh()->approved_at;
        $this->assertEquals(now(), $approvedAt);

        $this->travel(1)->days();
        $update([...$conclusion, 'improvements' => 'Registo automático.'])->assertSessionHasNoErrors();
        $this->assertEquals($approvedAt, $review->refresh()->approved_at);
        Notification::assertSentToTimes($administrator, OperationalNotification::class, 1);

        $update(['status' => 'in_progress', 'summary' => 'Adequado.', 'decisions' => 'Contratar.', 'approved_by_id' => $administrator->id])->assertSessionHasNoErrors();
        $this->assertNull($review->refresh()->approved_at);
    }

    public function test_stale_pages_other_laboratories_and_missing_permissions_are_refused(): void
    {
        $review = $this->review('2026-12-19');
        $revision = $review->refresh()->revision();
        $this->put(route('management-reviews.update', $review), ['status' => 'in_progress', 'summary' => 'Primeira', 'revision' => $revision])->assertSessionHasNoErrors();
        $this->put(route('management-reviews.update', $review), ['status' => 'in_progress', 'summary' => 'Segunda', 'revision' => $revision])->assertSessionHasErrors('revision');
        $this->assertSame('Primeira', $review->refresh()->summary);

        $foreign = $this->review('2026-12-19', ['lab_id' => VAPLab::factory()->create()->id]);
        $this->get(route('management-reviews.show', $foreign))->assertNotFound();
        $this->put(route('management-reviews.update', $foreign), ['status' => 'in_progress'])->assertNotFound();

        $this->actingAs($this->member('Sem permissão'));
        $this->get(route('management-reviews.index'))->assertForbidden();
        $this->get(route('management-reviews.show', $review))->assertForbidden();
        $this->post(route('management-reviews.store'), [])->assertForbidden();
        $this->put(route('management-reviews.update', $review), ['status' => 'in_progress'])->assertForbidden();
    }
}
