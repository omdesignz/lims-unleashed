<?php

namespace Tests\Feature;

use App\Enums\InventoryNeedApproval;
use App\Enums\NonConformityClosure;
use App\Enums\ResultApprovalChain;
use App\Events\AnalysisResultsInserted;
use App\Events\CounterAnalysisResultsInserted;
use App\Listeners\SendOperationalEventNotification;
use App\Models\CollectionProduct;
use App\Models\Customer;
use App\Models\LabCode;
use App\Models\Permission;
use App\Models\Result;
use App\Models\Role;
use App\Models\User;
use App\Models\VAPLab;
use App\Models\VAPSampleEntry;
use App\Models\Warehouse;
use App\Services\LaboratoryApprovalChain;
use App\Services\LaboratoryResultStageIntegrity;
use App\Support\NotificationTemplateCatalog;
use App\Support\NotificationTemplateService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Mockery;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class LaboratoryApprovalChainTest extends TestCase
{
    use DatabaseTransactions;

    public function test_each_approval_is_a_stage_and_a_report_signature(): void
    {
        $three = ResultApprovalChain::THREE_LEVELS;
        $two = ResultApprovalChain::TWO_LEVELS;

        $this->assertSame(['analyze', 'verify', 'approve'], $three->stages());
        $this->assertSame(['verified', 'approved', 'authorised'], $three->signatures());
        $this->assertSame(['inserted', 'verified'], $three->prerequisites('approve'));

        $this->assertSame(['analyze', 'approve'], $two->stages());
        $this->assertSame(['approved', 'authorised'], $two->signatures());
        $this->assertSame(['inserted'], $two->prerequisites('approve'));
        $this->assertFalse($two->requiresVerification());

        $entered = (new Result)->forceFill(['inserted_date' => now(), 'inserted_value' => '1']);
        $this->assertSame('verify', $three->pendingStage($entered));
        $this->assertSame('approve', $two->pendingStage($entered));
        $this->assertSame('analyze', $two->pendingStage(null));
        $this->assertSame('completed', $two->pendingStage((clone $entered)->forceFill(['approved_date' => now()])));

        $this->assertSame([2, 3], array_column(ResultApprovalChain::options(), 'value'));
    }

    public function test_a_laboratory_without_a_valid_choice_keeps_the_stricter_three_approvals(): void
    {
        $chains = app(LaboratoryApprovalChain::class);
        $lab = VAPLab::factory()->create();

        $this->assertSame(ResultApprovalChain::THREE_LEVELS, $lab->approvalChain());
        $this->assertSame(ResultApprovalChain::THREE_LEVELS, $chains->forLab(null));
        $this->assertSame(ResultApprovalChain::THREE_LEVELS, $chains->forLab(PHP_INT_MAX));
        $this->assertSame(ResultApprovalChain::THREE_LEVELS, ResultApprovalChain::fromLevels(7));

        $lab->forceFill(['approval_levels' => 2])->save();
        $chains->forget($lab->id);
        $this->assertSame(ResultApprovalChain::TWO_LEVELS, $chains->forLab($lab->id));
    }

    public function test_the_stages_a_result_may_take_follow_the_laboratory_chain(): void
    {
        $stages = app(LaboratoryResultStageIntegrity::class);
        $entered = new Result;
        $entered->forceFill(['inserted_date' => now(), 'inserted_value' => '1.2']);
        $entered->exists = true;

        $stages->ensure($entered, 'approve', ['approved_value' => '1.2'], 0, ResultApprovalChain::TWO_LEVELS);

        $this->assertValidationMessage(
            fn () => $stages->ensure($entered, 'verify', ['verified_value' => '1.2'], 0, ResultApprovalChain::TWO_LEVELS),
            'action',
            'Este laboratório aprova os resultados sem a etapa de verificação.',
        );
        $this->assertValidationMessage(
            fn () => $stages->ensure($entered, 'approve', ['approved_value' => '1.2'], 0, ResultApprovalChain::THREE_LEVELS),
            'results.0.result_id',
            'O resultado deve ser inserido, verificado e aprovado por esta ordem.',
        );

        $notEntered = new Result;
        $notEntered->exists = true;
        $this->assertValidationMessage(
            fn () => $stages->ensure($notEntered, 'approve', ['approved_value' => '1.2'], 0, ResultApprovalChain::TWO_LEVELS),
            'results.0.result_id',
            'O resultado deve ser inserido antes de ser aprovado.',
        );
    }

    public function test_a_settings_manager_of_the_laboratory_changes_its_flows_and_each_change_is_audited(): void
    {
        $lab = VAPLab::factory()->create();
        $manager = $this->member($lab, ['edit_settings']);

        $this->actingAs($manager)
            ->from(route('vap-labs.labs.show', $lab))
            ->put(route('lab-approval-chain.update', $lab), ['flows' => ['results' => 2, 'non_conformities' => 3, 'inventory_needs' => 2]])
            ->assertRedirect(route('vap-labs.labs.show', $lab))
            ->assertSessionHas('toast.type', 'success');

        $lab->refresh();
        $this->assertSame([2, 3, 2], [$lab->approval_levels, $lab->non_conformity_closure_steps, $lab->inventory_need_approvals]);
        $flows = app(LaboratoryApprovalChain::class);
        $this->assertSame(ResultApprovalChain::TWO_LEVELS, $flows->forLab($lab->id));
        $this->assertSame(InventoryNeedApproval::TWO, $flows->inventoryNeedApproval($lab->id));

        // Only the two flows that changed are recorded, each with what it replaced.
        $audits = Activity::query()->where('subject_type', $lab->getMorphClass())->where('subject_id', $lab->id)
            ->where('event', 'approval_flow_changed')->orderBy('id')->get();
        $this->assertSame(['results', 'inventory_needs'], $audits->map(fn (Activity $audit): string => $audit->properties['flow'])->all());
        $this->assertSame($manager->id, (int) $audits[0]->causer_id);
        $this->assertSame(3, $audits[0]->attribute_changes['old']['approval_levels']);
        $this->assertSame(['approved', 'authorised'], $audits[0]->attribute_changes['attributes']['signoffs']);
        $this->assertSame(['reviewed', 'approved'], $audits[1]->attribute_changes['attributes']['signoffs']);
    }

    public function test_choosing_the_flows_already_in_force_records_nothing(): void
    {
        $lab = VAPLab::factory()->create();

        $this->actingAs($this->member($lab, ['edit_settings']))
            ->put(route('lab-approval-chain.update', $lab), ['flows' => ['results' => 3, 'non_conformities' => 3, 'inventory_needs' => 1]])
            ->assertRedirect()
            ->assertSessionHas('toast.type', 'info');

        $this->assertSame(0, Activity::query()->where('subject_id', $lab->id)->where('event', 'approval_flow_changed')->count());
    }

    public function test_only_members_who_may_change_the_settings_can_change_the_flows(): void
    {
        $lab = VAPLab::factory()->create();

        $this->actingAs($this->member($lab, []))
            ->put(route('lab-approval-chain.update', $lab), ['flows' => ['results' => 2]])
            ->assertForbidden();

        $outsider = User::factory()->create(['is_active' => true]);
        $outsider->givePermissionTo(Permission::findOrCreate('edit_settings', 'web'));
        $this->actingAs($outsider)
            ->put(route('lab-approval-chain.update', $lab), ['flows' => ['results' => 2]])
            ->assertForbidden();

        $this->assertSame(3, $lab->fresh()->approval_levels);
    }

    public function test_each_flow_accepts_only_its_own_choices(): void
    {
        $lab = VAPLab::factory()->create();
        $manager = $this->member($lab, ['edit_settings']);

        foreach ([
            [['results' => 1], 'flows.results'],
            [['results' => 'duas'], 'flows.results'],
            [['non_conformities' => 1], 'flows.non_conformities'],
            [['inventory_needs' => 3], 'flows.inventory_needs'],
            [['inventory_needs' => null], 'flows.inventory_needs'],
            [['reports' => 2], 'flows'],
            [[], 'flows'],
        ] as [$flows, $field]) {
            $this->actingAs($manager)
                ->put(route('lab-approval-chain.update', $lab), ['flows' => $flows])
                ->assertSessionHasErrors($field);
        }

        $lab->refresh();
        $this->assertSame([3, 3, 1], [$lab->approval_levels, $lab->non_conformity_closure_steps, $lab->inventory_need_approvals]);
    }

    public function test_the_laboratory_page_shows_every_flow_and_who_may_change_them(): void
    {
        $lab = VAPLab::factory()->create(['approval_levels' => 2, 'non_conformity_closure_steps' => 2]);
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole(Role::findOrCreate('admin', 'web'));

        $this->actingAs($admin)->get(route('vap-labs.labs.show', $lab))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('VAPLabs/Show')
                ->where('approvalFlows.can_manage', true)
                ->where('approvalFlows.flows.0.key', 'results')
                ->where('approvalFlows.flows.0.value', 2)
                ->where('approvalFlows.flows.0.options.0.signatures', ['approved', 'authorised'])
                ->where('approvalFlows.flows.1.key', 'non_conformities')
                ->where('approvalFlows.flows.1.value', 2)
                ->where('approvalFlows.flows.1.options.0.steps', ['Resolução', 'Verificação da eficácia e encerramento'])
                ->where('approvalFlows.flows.2.key', 'inventory_needs')
                ->where('approvalFlows.flows.2.value', 1)
                ->has('approvalFlows.flows.2.options', 2));
    }

    public function test_the_other_flows_name_their_steps_and_keep_the_previous_behaviour_by_default(): void
    {
        $this->assertSame(NonConformityClosure::THREE_STEPS, NonConformityClosure::fromLevels(null));
        $this->assertTrue(NonConformityClosure::TWO_STEPS->verificationCloses());
        $this->assertSame(['resolved', 'verified', 'closed'], array_column(NonConformityClosure::THREE_STEPS->signoffs(), 'key'));
        $this->assertSame(['resolved', 'verified'], array_column(NonConformityClosure::TWO_STEPS->signoffs(), 'key'));

        $this->assertSame(InventoryNeedApproval::ONE, InventoryNeedApproval::fromLevels(9));
        $this->assertFalse(InventoryNeedApproval::ONE->requiresReview());
        $this->assertSame(['Submissão', 'Revisão', 'Aprovação', 'Pedido de compra'], InventoryNeedApproval::TWO->steps());

        $lab = VAPLab::factory()->create();
        $this->assertSame(NonConformityClosure::THREE_STEPS, app(LaboratoryApprovalChain::class)->nonConformityClosure($lab->id));
        $this->assertSame(InventoryNeedApproval::ONE, app(LaboratoryApprovalChain::class)->inventoryNeedApproval($lab->id));
    }

    public function test_entered_results_go_to_approvers_when_the_laboratory_approves_without_verification(): void
    {
        $catalog = app(NotificationTemplateCatalog::class)->definitions();
        $this->assertSame('approve_results', $catalog['lab.results.inserted_for_approval']['audience_permission'] ?? null);
        $this->assertSame('verify_results', $catalog['lab.results.inserted']['audience_permission'] ?? null);

        $user = User::factory()->create();
        $twoLevels = $this->codeInLab(VAPLab::factory()->create(['approval_levels' => 2]));
        $threeLevels = $this->codeInLab(VAPLab::factory()->create(['approval_levels' => 3]));

        $sent = [];
        $templates = Mockery::mock(NotificationTemplateService::class);
        $templates->shouldReceive('notifyPermission')->andReturnUsing(function (string $key) use (&$sent): int {
            $sent[] = $key;

            return 1;
        });
        $listener = new SendOperationalEventNotification($templates);

        $listener->handle(new AnalysisResultsInserted($user, $twoLevels));
        $listener->handle(new AnalysisResultsInserted($user, $threeLevels));
        $listener->handle(new CounterAnalysisResultsInserted($user, $twoLevels));

        $this->assertSame(['lab.results.inserted_for_approval', 'lab.results.inserted', 'lab.counter_results.inserted_for_approval'], $sent);
    }

    /** @param  list<string>  $permissions */
    private function member(VAPLab $lab, array $permissions): User
    {
        $user = User::factory()->create(['is_active' => true]);
        foreach ($permissions as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        DB::table('lab_user')->insert(['lab_id' => $lab->id, 'user_id' => $user->id]);

        return $user;
    }

    private function codeInLab(VAPLab $lab): LabCode
    {
        $customer = Customer::create(['name' => 'Cliente '.Str::uuid()]);
        $site = Warehouse::create(['name' => 'Instalação '.Str::uuid(), 'customer_id' => $customer->id]);
        $product = new CollectionProduct(['customer_id' => $customer->id, 'warehouse_id' => $site->id]);
        $product->saveQuietly();
        VAPSampleEntry::factory()->createQuietly(['lab_id' => $lab->id, 'customer_id' => $customer->id,
            'warehouse_id' => $site->id, 'collection_product_id' => $product->id]);
        $code = new LabCode(['collection_id' => $product->id, 'code' => 'LAB-'.Str::uuid(), 'cl_month' => now()->format('Y'), 'codeable_type' => 'analysis']);
        $code->saveQuietly();

        return $code;
    }

    private function assertValidationMessage(callable $callback, string $field, string $message): void
    {
        try {
            $callback();
        } catch (ValidationException $exception) {
            $this->assertSame([$message], $exception->errors()[$field] ?? null);

            return;
        }

        $this->fail('Expected the stage to be refused.');
    }
}
