<?php

namespace Tests\Concerns;

use App\Models\AnalysisCategory;
use App\Models\CustomerRequest;
use App\Models\Department;
use App\Models\Matrix;
use App\Models\PackagingCategory;
use App\Models\Parameter;
use App\Models\PersonnelQualification;
use App\Models\PortalServiceInvitation;
use App\Models\Product;
use App\Models\Profile;
use App\Models\Role;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;

trait PreparesPortalSampleRequests
{
    private PortalServiceInvitation $invite;

    private Warehouse $site;

    private User $operator;

    private PersonnelQualification $qualification;

    private Product $product;

    private PackagingCategory $packaging;

    private Profile $profile;

    private Parameter $parameter;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Event::fake([fn (string $event): bool => str_starts_with($event, 'App\\Events\\')]);
        $this->invite = PortalServiceInvitation::factory()->create();
        $this->site = Warehouse::findOrFail($this->invite->warehouse_id);
        $this->operator = User::factory()->create(['is_active' => true, 'email_verified_at' => now()]);
        $this->operator->assignRole(Role::findOrCreate('admin', 'web'));
        DB::table('lab_user')->insert(['lab_id' => $this->invite->lab_id, 'user_id' => $this->operator->id]);
        $department = Department::factory()->create();
        $this->qualification = PersonnelQualification::query()->create([
            'lab_id' => $this->invite->lab_id, 'user_id' => $this->operator->id, 'qualified_by_id' => $this->operator->id,
            'department_id' => $department->id, 'capability' => 'sample_intake_validation',
            'authorized_from' => now()->subDay(), 'authorized_until' => now()->addYear(),
            'training_completed_at' => now()->subDay(), 'training_reference' => 'PORTAL-INTAKE', 'is_active' => true,
        ]);
        $category = AnalysisCategory::query()->create([
            'name' => 'Água', 'code' => fake()->unique()->bothify('AC-######'), 'department_id' => $department->id,
        ]);
        $matrix = Matrix::query()->create(['code' => fake()->unique()->bothify('MT-######'), 'description' => 'Águas']);
        $this->profile = Profile::query()->create(['name' => 'Controlo', 'code' => fake()->unique()->bothify('PR-######'), 'category_id' => $category->id]);
        $matrix->profiles()->attach($this->profile);
        $this->parameter = Parameter::query()->create(['name' => 'Cor', 'active' => true]);
        $this->profile->parameters()->attach($this->parameter);
        $this->product = Product::query()->create(['name' => 'Água mineral', 'matrix_id' => $matrix->id]);
        $this->packaging = PackagingCategory::query()->create(['name' => fake()->unique()->bothify('Garrafa ######')]);
        $this->actingAs($this->site, 'portal');
    }

    /** @param array<string, mixed> $details */
    private function payload(array $details = []): array
    {
        return [
            'invitation' => $this->invite->token, 'request_type' => 'analysis_request',
            'email' => $this->site->email, 'contact' => '900000000',
            'details' => array_replace([
                'product_id' => $this->product->id, 'sample_name' => 'Origem A',
                'requested_profiles' => [$this->profile->id], 'packaging_id' => $this->packaging->id,
                'lot' => '12-01', 'quantity' => '3 L', 'notes' => 'Apenas para esta entrega',
            ], $details),
        ];
    }

    /** @param array<string, mixed> $details */
    private function submit(array $details = []): CustomerRequest
    {
        $this->post(route('portal.request.store'), $this->payload($details))->assertSessionHasNoErrors()->assertRedirect();

        return CustomerRequest::query()->findOrFail($this->invite->fresh()->customer_request_id);
    }

    private function staff(): static
    {
        inertia()->flushShared();

        return $this->actingAs($this->operator, 'web')->withSession(['active_lab_id' => $this->invite->lab_id]);
    }

    /** @return array<string, mixed> */
    private function screen(CustomerRequest $ticket, array $query = []): array
    {
        return $this->staff()->get(route('vap_samples.review', ['id' => $ticket->id, ...$query]))
            ->assertOk()->viewData('page')['props'];
    }

    /** @return array<string, mixed> */
    private function approval(CustomerRequest $ticket): array
    {
        $page = $this->screen($ticket);
        $this->assertNull($page['blocker']);
        $this->assertTrue($page['qualified']);

        return ['revision' => $page['review']['revision'], 'product_id' => $this->product->id];
    }

    /** @return array<string, mixed> */
    private function receipt(string $revision, array $rows = [0]): array
    {
        return [
            'revision' => $revision, 'rows' => $rows, 'received' => true, 'sample_type' => 'ROTINA',
            'collection_type' => 'direct', 'conditioning_status' => 'accepted', 'chain_of_custody_notes' => 'Conferido no balcão',
        ];
    }
}
