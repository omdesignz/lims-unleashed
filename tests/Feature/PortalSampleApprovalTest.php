<?php

namespace Tests\Feature;

use App\Models\AnalysisCategory;
use App\Models\CustomerRequest;
use App\Models\Department;
use App\Models\Matrix;
use App\Models\Parameter;
use App\Models\PortalServiceInvitation;
use App\Models\Product;
use App\Models\Profile;
use App\Models\VAPSampleEntry;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\PreparesPortalSampleRequests;
use Tests\TestCase;

class PortalSampleApprovalTest extends TestCase
{
    use DatabaseTransactions, PreparesPortalSampleRequests;

    public function test_portal_shows_active_profile_contents_and_repeats_only_reusable_fields_for_the_same_site(): void
    {
        $this->profile->parameters()->attach(Parameter::query()->create(['name' => 'Desactivado', 'active' => false]));
        $record = $this->submit(['product_name' => 'Outra coisa', 'matrix' => 'Outro texto', 'packaging' => 'Texto alterado']);
        $details = $record->extra_data;
        $this->assertSame('Água mineral', $details['product_name']);
        $this->assertSame('Águas', $details['matrix']);
        $this->assertSame($this->product->matrix_id, $details['matrix_id']);
        $this->assertSame($this->packaging->name, $details['packaging']);
        $this->assertSame('Cor', $details['submitted_scope']['profiles'][0]['parameters'][0]['name']);
        $props = $this->get(route('portal.requests.index', ['repeat' => $record->id]))->assertOk()->viewData('page')['props'];
        $this->assertTrue($props['prefill']['open_form']);
        $this->assertSame($record->lab_id, $props['prefill']['lab']);
        $this->assertEqualsCanonicalizing(['product_id', 'product_name', 'matrix_id', 'matrix', 'requested_profiles', 'packaging_id', 'packaging'], array_keys($props['prefill']['details']));
        $this->assertSame([$this->profile->id], $props['prefill']['details']['requested_profiles']);
        $this->assertSame([$this->profile->id], collect($props['matrixes'])->firstWhere('id', $this->product->matrix_id)['profile_ids']);
        $this->assertSame([['id' => $this->parameter->id, 'name' => 'Cor']], $props['profile_details'][$this->profile->id]['parameters']);

        $other = PortalServiceInvitation::factory()->create(['customer_id' => $this->site->customer_id]);
        $this->actingAs(Warehouse::findOrFail($other->warehouse_id), 'portal')
            ->get(route('portal.requests.index', ['repeat' => $record->id]))->assertNotFound();
    }

    public function test_portal_rejects_mismatches_archived_data_and_forged_approval_before_consuming_an_invitation(): void
    {
        $other = Matrix::query()->create(['code' => fake()->unique()->bothify('OT-######'), 'description' => 'Outros']);
        foreach ([
            'details.matrix_id' => ['matrix_id' => $other->id],
            'details.requested_profiles.0' => ['requested_profiles' => [$this->profile->id, (string) $this->profile->id]],
            'details.samples.0.product_name' => ['samples' => [['sample_name' => 'Outra', 'product_name' => 'Outro']]],
            'details.samples.0.matrix' => ['samples' => [['sample_name' => 'Outra', 'matrix_id' => $other->id]]],
            'details.samples.0.sample_name' => ['samples' => [['quantity' => '2']]],
            'details.samples.0' => ['samples' => [['sample_name' => 'Outra', 'batch_index' => 12]]],
            'details' => ['intake_approval' => ['approved_at' => now()->toIso8601String()]],
        ] as $field => $change) {
            $this->postJson(route('portal.request.store'), $this->payload($change))->assertUnprocessable()->assertJsonValidationErrors($field);
        }
        $this->parameter->update(['active' => false]);
        $this->postJson(route('portal.request.store'), $this->payload())->assertUnprocessable()->assertJsonValidationErrors('details.requested_profiles');
        $this->parameter->update(['active' => true]);
        $this->product->matrix->profiles()->updateExistingPivot($this->profile->id, ['deleted_at' => now()]);
        $this->postJson(route('portal.request.store'), $this->payload())->assertUnprocessable()->assertJsonValidationErrors('details.requested_profiles');
        $this->profile->delete();
        $this->postJson(route('portal.request.store'), $this->payload())->assertUnprocessable()->assertJsonValidationErrors('details.requested_profiles.0');
        $this->assertNull($this->invite->fresh()->consumed_at);
    }

    public function test_qualified_review_and_partial_delivery_use_original_rows_and_never_repeat_intake(): void
    {
        $ticket = $this->submit(['samples' => [
            ['sample_name' => 'Origem B', 'lot' => 'L-2', 'quantity' => '2 L', 'notes' => 'Nota B'],
            ['sample_name' => 'Origem C', 'lot' => 'L-3', 'quantity' => '1 L', 'notes' => 'Nota C'],
            ['sample_name' => 'Origem D', 'lot' => 'L-4'],
        ]]);
        $approval = $this->approval($ticket);
        $approve = route('vap_samples.approve', $ticket->id);
        $receive = route('vap_samples.receive', $ticket->id);
        $rows = $this->receipt($approval['revision'], [1]);
        $this->postJson($receive, $rows)->assertUnprocessable()->assertJsonValidationErrors('revision');
        $this->post($approve, $approval)->assertRedirect(route('vap_samples.review', $ticket->id))->assertSessionHasNoErrors();
        $this->postJson($approve, $approval)->assertUnprocessable()->assertJsonValidationErrors('revision');
        $ticket->refresh();
        $this->assertSame('in_progress', $ticket->status);
        $this->assertSame($this->operator->id, $ticket->extra_data['intake_approval']['approved_by_id']);
        $this->assertTrue($this->screen($ticket)['review']['approved']);
        $entries = VAPSampleEntry::query()->where('customer_request_id', $ticket->id);
        $this->assertSame(0, $entries->count());

        $this->postJson($receive, array_replace($rows, ['received' => false]))->assertUnprocessable()->assertJsonValidationErrors('received');
        $this->postJson($receive, array_replace($rows, ['conditioning_status' => 'restricted']))->assertUnprocessable()->assertJsonValidationErrors('integrity_observations');
        $this->postJson($receive, array_replace($rows, ['rows' => [0, 0]]))->assertUnprocessable()->assertJsonValidationErrors('rows.0');
        $this->postJson($receive, array_replace($rows, ['rows' => [1, 200]]))->assertUnprocessable()->assertJsonValidationErrors('rows');
        $this->post($receive, $rows + ['status' => 'COMPLETADO', 'name' => 'Outra origem', 'department_id' => 999, 'proposal_id' => 9])
            ->assertSessionHasNoErrors()->assertRedirect();
        $entry = $entries->clone()->sole();
        $this->assertSame('Origem C', $entry->name);
        $this->assertSame('POR_INICIAR', $entry->status);
        $this->assertNull($entry->proposal_id);
        $this->assertNotNull($entry->received_at);
        $this->assertNotNull($entry->collection_product_id);
        $this->assertSame($this->operator->id, $entry->received_by_id);
        $this->assertSame($this->site->id, $entry->warehouse_id);
        $this->assertSame($this->qualification->department_id, $entry->department_id);
        $this->assertSame($this->packaging->id, $entry->packaging_id);
        $this->assertSame('Nota C', $entry->obs);
        $this->assertSame($approval['revision'], $entry->client_submitted_info['intake_revision']);
        $this->assertSame('L-3', $entry->client_submitted_info['batch_sample']['lot']);
        $this->assertArrayNotHasKey('samples', $entry->client_submitted_info['details']);
        $this->assertArrayNotHasKey('intake_approval', $entry->client_submitted_info['details']);
        $this->assertArrayNotHasKey('validated_by_id', $entry->client_submitted_info['details']);
        $this->assertSame('L-3', $entry->client_submitted_info['lot']);
        $this->assertSame('1 L', $entry->client_submitted_info['quantity']);
        $this->assertSame(1, $entry->client_submitted_info['batch_sample_index']);
        $this->assertSame('Conferido no balcão', $entry->client_submitted_info['chain_of_custody_notes']);
        $this->assertSame([$this->profile->id], $entry->client_submitted_info['resolved_profile_ids']);
        $this->assertSame(1, $entry->client_submitted_info['required_parameter_count']);

        $this->postJson($receive, $this->receipt($approval['revision'], [0, 1]))->assertUnprocessable()->assertJsonValidationErrors('rows');
        $this->assertSame(1, $entries->count());
        $this->post($receive, $this->receipt($approval['revision'], [0, 2]))->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame(3, $entries->count());
        $this->assertSame(3, $this->screen($ticket)['ticket']['progress']['received']);
        $this->postJson($receive, $rows)->assertUnprocessable()->assertJsonValidationErrors('rows');
        $this->assertSame(3, $entries->count());

        inertia()->flushShared();
        $page = $this->actingAs($this->site, 'portal')->get(route('portal.requests.conversation', $ticket->id))->assertOk()->viewData('page')['props'];
        $this->assertSame(3, $page['ticket']['intake']['received']);
        $this->assertNotEmpty($page['ticket']['intake']['approved_at']);
        $this->assertArrayNotHasKey('approved_by_id', $page['ticket']['intake']);
        $this->assertArrayNotHasKey('intake_approval', $page['ticket']['details']);
        $this->assertSame([
            'product_name' => 'Água mineral', 'matrix' => 'Águas',
            'profiles' => [['name' => 'Controlo', 'parameters' => ['Cor']]],
        ], $page['ticket']['approved_analysis']);
        $this->assertEqualsCanonicalizing([0, 1, 2], array_column($page['samples'], 'batch_index'));
        $this->assertCount(3, $page['samples']);
    }

    public function test_catalogue_change_invalidates_the_screen_and_approval_until_reconfirmed(): void
    {
        $ticket = $this->submit();
        $old = $this->approval($ticket);
        $approve = route('vap_samples.approve', $ticket->id);
        $receive = route('vap_samples.receive', $ticket->id);
        $this->post($approve, $old)->assertSessionHasNoErrors();
        $this->profile->parameters()->attach(Parameter::query()->create(['name' => 'Transparência', 'active' => true]));
        $this->postJson($receive, $this->receipt($old['revision']))->assertUnprocessable()->assertJsonValidationErrors('revision');
        $this->postJson($approve, $old)->assertUnprocessable()->assertJsonValidationErrors('revision');
        $new = $this->approval($ticket);
        $this->assertNotSame($old['revision'], $new['revision']);
        $this->postJson($receive, $this->receipt($new['revision']))->assertUnprocessable()->assertJsonValidationErrors('revision');
        $this->postJson($approve, $new)->assertUnprocessable()->assertJsonValidationErrors('confirm_changes');
        $this->post($approve, $new + ['confirm_changes' => true])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertCount(1, $ticket->fresh()->extra_data['approval_history']);
        $this->post($receive, $this->receipt($new['revision']))->assertSessionHasNoErrors()->assertRedirect();
        $entry = VAPSampleEntry::query()->where('customer_request_id', $ticket->id)->sole();
        $this->assertSame(2, $entry->client_submitted_info['required_parameter_count']);
        $this->assertNull($entry->client_submitted_info['batch_sample_index']);
        $this->postJson($receive, $this->receipt($new['revision']))->assertUnprocessable()->assertJsonValidationErrors('rows');
    }

    public function test_scope_qualification_and_request_status_are_checked_before_a_write(): void
    {
        $ticket = $this->submit();
        $approval = $this->approval($ticket);
        $approve = route('vap_samples.approve', $ticket->id);
        $this->qualification->update(['is_active' => false]);
        $this->assertFalse($this->screen($ticket)['qualified']);
        $this->postJson($approve, $approval)->assertForbidden();
        $this->qualification->update(['is_active' => true]);
        $this->postJson(route('vap_samples.samples.store'), [
            'name' => 'Manual', 'lab_id' => $ticket->lab_id, 'department_id' => $this->qualification->department_id,
            'customer_id' => $ticket->customer_id, 'warehouse_id' => $ticket->warehouse_id, 'sample_type' => 'ROTINA',
            'portal_request_id' => $ticket->id,
        ])->assertUnprocessable()->assertJsonValidationErrors('portal_request_id');
        $this->post($approve, $approval)->assertSessionHasNoErrors();
        $this->qualification->update(['is_active' => false]);
        $receive = route('vap_samples.receive', $ticket->id);
        $this->postJson($receive, $this->receipt($approval['revision']))->assertForbidden();
        $this->qualification->update(['is_active' => true]);
        $ticket->update(['status' => 'completed']);
        $this->postJson($receive, $this->receipt($approval['revision']))->assertUnprocessable()->assertJsonValidationErrors('rows');
        $otherLab = PortalServiceInvitation::factory()->create()->lab_id;
        DB::table('lab_user')->insert(['lab_id' => $otherLab, 'user_id' => $this->operator->id]);
        $this->withSession(['active_lab_id' => $otherLab])->get(route('vap_samples.review', $ticket->id))->assertNotFound();
        $this->postJson($approve, $approval)->assertNotFound();
        $this->postJson($receive, $this->receipt($approval['revision']))->assertNotFound();
        $this->assertDatabaseMissing('sample_entries', ['customer_request_id' => $ticket->id]);
    }

    public function test_both_lab_queues_search_the_entire_backlog_and_move_partial_deliveries_out_of_review(): void
    {
        $ticket = $this->submit(['samples' => [
            ['sample_name' => 'Norte', 'lot' => 'BUSCA-ESPECIAL-89'],
            ['sample_name' => 'Sul', 'lot' => 'L2'],
        ]]);
        $this->staff();
        foreach (range(1, 5) as $index) {
            $ticket->replicate()->fill(['reference' => 'ANOTHER-'.$index, 'extra_data' => ['sample_name' => 'Outra']])->save();
        }
        $ticket->replicate()->fill(['reference' => 'RECEIVED', 'extra_data' => ['validated_sample_entry_id' => 999]])->save();
        $ticket->replicate()->fill(['reference' => 'CLOSED', 'status' => 'completed'])->save();
        $ticket->replicate()->fill(['reference' => 'PEER', 'lab_id' => PortalServiceInvitation::factory()->create()->lab_id])->save();

        $queue = fn (array $query = []): array => $this->get(route('vap_samples.index', $query))
            ->assertOk()->viewData('page')['props']['portalAnalysisRequests'];
        $inbox = fn (string $stage, string $search = 'busca-especial-89'): array => $this->get(route('customerrequests.index', [
            'filter' => $stage, 'search' => $search,
        ]))->assertOk()->viewData('page')['props']['record']['data'];
        $this->assertSame(6, $queue()['total']);
        $this->assertCount(4, $queue()['data']);
        $this->assertContains($ticket->id, array_column($queue(['portal_page' => 2])['data'], 'id'));
        $results = $queue(['portal_search' => 'busca-especial', 'portal_stage' => 'review']);
        $this->assertSame([$ticket->id], array_column($results['data'], 'id'));
        $this->assertSame(2, $results['data'][0]['remaining_sample_count']);
        $this->assertArrayNotHasKey('sample_rows', $results['data'][0]);
        $this->assertArrayNotHasKey('details', $results['data'][0]);
        $this->assertSame([$ticket->id], array_column($inbox('review'), 'id'));
        $this->assertSame([$ticket->id], array_column($inbox('review', 'ÁGUA MINERAL'), 'id'));
        $this->assertCount(6, $inbox('review', $this->site->customer->name));
        $this->assertSame([], $inbox('receipt'));
        $approval = $this->approval($ticket);
        $this->post(route('vap_samples.approve', $ticket->id), $approval)->assertSessionHasNoErrors();
        $this->assertSame([], $inbox('review'));
        $this->assertSame([$ticket->id], array_column($inbox('receipt'), 'id'));
        $this->post(route('vap_samples.receive', $ticket->id), $this->receipt($approval['revision']))->assertSessionHasNoErrors();
        $this->assertSame(1, $queue(['portal_stage' => 'receipt'])['data'][0]['remaining_sample_count']);
        $this->assertSame([$ticket->id], array_column($inbox('receipt'), 'id'));
        $this->post(route('vap_samples.receive', $ticket->id), $this->receipt($approval['revision'], [1]))->assertSessionHasNoErrors();
        $this->assertSame(0, $queue(['portal_stage' => 'receipt'])['total']);
        $this->assertSame([], $inbox('receipt'));
    }

    public function test_a_custom_product_requires_explicit_confirmation_and_the_customer_can_reuse_the_approved_match(): void
    {
        $custom = ['product_id' => null, 'product_name' => 'Água da nascente'];
        $this->postJson(route('portal.request.store'), $this->payload($custom + [
            'samples' => [['sample_name' => 'A', 'product_name' => 'Outro produto']],
        ]))->assertUnprocessable()->assertJsonValidationErrors('details.samples.0.product_name');
        $ticket = $this->submit($custom);
        $this->assertTrue($ticket->requiresIntakeReview());
        $original = $this->screen($ticket);
        $this->assertNull($original['review']);
        $this->assertContains($this->product->id, array_column($original['productOptions'], 'id'));
        $matched = $this->screen($ticket, ['product_id' => $this->product->id]);
        $this->assertTrue($matched['review']['changed']);
        $this->assertNull($matched['ticket']['previous_scope']);
        $approval = ['product_id' => $this->product->id, 'revision' => $matched['review']['revision']];
        $this->postJson(route('vap_samples.approve', $ticket->id), $approval)
            ->assertUnprocessable()->assertJsonValidationErrors('confirm_changes');
        $this->post(route('vap_samples.approve', $ticket->id), $approval + ['confirm_changes' => true])->assertSessionHasNoErrors();
        $this->assertSame('Água da nascente', $ticket->fresh()->extra_data['product_name']);
        $this->post(route('vap_samples.receive', $ticket->id), $this->receipt($approval['revision']))->assertSessionHasNoErrors();
        $entry = VAPSampleEntry::query()->where('customer_request_id', $ticket->id)->sole();
        $this->assertSame($this->product->id, $entry->client_submitted_info['product_id']);
        $this->assertSame('Água da nascente', $entry->client_submitted_info['details']['product_name']);
        inertia()->flushShared();
        $this->actingAs($this->site, 'portal');
        $thread = $this->get(route('portal.requests.conversation', $ticket->id))->assertOk()->viewData('page')['props'];
        $this->assertSame('Água da nascente', $thread['ticket']['details']['product_name']);
        $this->assertSame('Água mineral', $thread['ticket']['approved_analysis']['product_name']);
        $repeat = $this->get(route('portal.requests.index', ['repeat' => $ticket->id]))->assertOk()->viewData('page')['props']['prefill']['details'];
        $this->assertSame('Água mineral', $repeat['product_name']);
        $this->assertSame($this->product->id, $repeat['product_id']);
        $this->assertArrayNotHasKey('lot', $repeat);
    }

    public function test_an_edit_during_receipt_rolls_back_the_whole_delivery_and_the_customer_keeps_their_original_selection(): void
    {
        $ticket = $this->submit(['samples' => [['lot' => 'A'], ['lot' => 'B']]]);
        $approval = $this->approval($ticket);
        $this->post(route('vap_samples.approve', $ticket->id), $approval)->assertSessionHasNoErrors();
        $listener = 'eloquent.created: '.VAPSampleEntry::class;
        $changed = false;
        Event::listen($listener, function () use (&$changed): void {
            if (! $changed) {
                $this->profile->update(['name' => 'Nova designação']);
                $changed = true;
            }
        });
        try {
            $this->postJson(route('vap_samples.receive', $ticket->id), $this->receipt($approval['revision'], [0, 1]))
                ->assertUnprocessable()->assertJsonValidationErrors('revision');
        } finally {
            Event::forget($listener);
        }
        $this->assertTrue($changed);
        $this->assertSame(0, VAPSampleEntry::query()->where('customer_request_id', $ticket->id)->count());
        $this->assertSame(0, $ticket->fresh()->intakeProgress()['received']);
        $this->profile->refresh()->update(['name' => 'Nome posterior']);
        inertia()->flushShared();
        $page = $this->actingAs($this->site, 'portal')->get(route('portal.requests.conversation', $ticket->id))
            ->assertOk()->viewData('page')['props'];
        $this->assertSame(['Controlo'], $page['submission']['profile_names']);
        $this->assertSame('Controlo', $page['ticket']['approved_analysis']['profiles'][0]['name']);
    }

    public function test_a_verified_site_can_complete_its_labs_prepared_request_once_without_retyping_the_catalogue(): void
    {
        $url = route('customerrequests.invitations.store');
        $payload = ['recipient_email' => $this->site->email, 'details' => [
            'product_id' => $this->product->id, 'requested_profiles' => [$this->profile->id],
            'packaging_id' => $this->packaging->id, 'collection_required' => true,
        ]];
        $this->staff()->post($url, $payload)->assertSessionHasNoErrors();
        $this->post($url, $payload)->assertSessionHasNoErrors();
        $invite = PortalServiceInvitation::query()->availableTo($this->site)->whereNotNull('analysis_preset')->sole();
        $this->assertSame($this->operator->id, $invite->issued_by_id);
        $this->assertSame($this->invite->lab_id, $invite->lab_id);
        $this->assertSame('Água mineral', $invite->analysis_preset['product_name']);
        $this->assertSame('Águas', $invite->analysis_preset['matrix']);
        $this->assertSame($this->packaging->name, $invite->analysis_preset['packaging']);
        $this->assertSame([$this->profile->id], $invite->analysis_preset['requested_profiles']);
        $this->assertTrue($invite->analysis_preset['collection_required']);
        $this->assertNull($this->invite->fresh()->analysis_preset);
        $this->assertSame(0, CustomerRequest::query()->forPortal($this->site)->count());
        Notification::assertNothingSent();

        inertia()->flushShared();
        $this->actingAs($this->site, 'portal');
        $home = $this->get(route('portal.home'))->assertOk()->viewData('page')['props'];
        $this->assertSame(1, $home['invitation_count']);
        $this->assertSame([$invite->id], array_column($home['prepared_requests'], 'id'));
        $this->assertArrayNotHasKey('token', $home['prepared_requests'][0]);
        $link = route('portal.requests.index', ['prepared' => $invite->id, 'service' => 'complaint', 'lab' => 999]);
        $prefill = $this->get($link)->assertOk()->viewData('page')['props']['prefill'];
        $this->assertTrue($prefill['open_form']);
        $this->assertNull($prefill['lab']);
        $this->assertSame('analysis_request', $prefill['request_type']);
        $this->assertSame($invite->token, $prefill['invitation']);
        $this->assertSame($invite->analysis_preset, $prefill['details']);
        $this->assertArrayNotHasKey('lot', $prefill['details']);
        $this->assertArrayNotHasKey('notes', $prefill['details']);
        $other = PortalServiceInvitation::factory()->create(['customer_id' => $this->site->customer_id]);
        $this->actingAs(Warehouse::findOrFail($other->warehouse_id), 'portal')->get($link)->assertNotFound();
        $this->actingAs($this->site, 'portal');
        $data = $this->payload($prefill['details'] + ['lot' => 'Preenchido pelo cliente']);
        $data['invitation'] = $prefill['invitation'];
        $this->post(route('portal.request.store'), $data)->assertSessionHasNoErrors()->assertRedirect();
        $this->get($link)->assertNotFound();
        $this->postJson(route('portal.request.store'), $data)->assertUnprocessable()->assertJsonValidationErrors('invitation');
        $record = CustomerRequest::findOrFail($invite->fresh()->customer_request_id);
        $this->assertSame('Preenchido pelo cliente', $record->extra_data['lot']);
        $this->assertTrue($record->requiresIntakeReview());
        $this->assertNull($record->intakeProgress()['approved_at']);
        $this->assertNull($this->invite->fresh()->consumed_at);
    }

    public function test_invites_reject_unavailable_profiles_and_delivery_or_authority_metadata(): void
    {
        $url = route('customerrequests.invitations.store');
        $data = ['recipient_email' => $this->site->email, 'details' => [
            'product_id' => $this->product->id, 'requested_profiles' => [$this->profile->id],
        ]];
        $this->staff();
        foreach ([
            'details.product_id' => ['product_id' => null],
            'details.requested_profiles' => ['requested_profiles' => []],
            'details.requested_profiles.0' => ['requested_profiles' => [$this->profile->id, $this->profile->id]],
            'details' => ['samples' => [['lot' => 'A']]],
        ] as $key => $change) {
            $this->postJson($url, array_replace($data, ['details' => array_replace($data['details'], $change)]))
                ->assertUnprocessable()->assertJsonValidationErrors($key);
        }
        $this->postJson($url, $data + ['analysis_preset' => ['approval' => true]])->assertUnprocessable()->assertJsonValidationErrors('analysis_preset');
        $this->parameter->update(['active' => false]);
        $this->postJson($url, $data)->assertUnprocessable()->assertJsonValidationErrors('details.requested_profiles');
        $this->assertSame(0, PortalServiceInvitation::query()->availableTo($this->site)->whereNotNull('analysis_preset')->count());
        $this->expectException(\LogicException::class);
        $this->invite->update(['analysis_preset' => $data['details']]);
    }

    public function test_customer_correction_preserves_the_request_and_messages_and_invalidates_the_labs_review(): void
    {
        $ticket = $this->submit(['samples' => [
            ['sample_name' => 'Norte', 'lot' => 'LOTE-A', 'quantity' => '2 L'],
            ['sample_name' => 'Sul', 'lot' => 'LOTE-D', 'notes' => 'Em caixa separada'],
        ]]);
        $old = $this->approval($ticket);
        $this->post(route('customerrequests.messages.store', $ticket->id), ['body' => 'Confirme o lote do posto Sul.'])
            ->assertSessionHasNoErrors();
        $ticket->refresh();
        $read = route('portal.requests.index', ['revise' => $ticket->id]);
        $save = route('portal.requests.revise', $ticket->id);
        $thread = route('portal.requests.conversation', $ticket->id);
        inertia()->flushShared();
        $this->actingAs($this->site, 'portal');
        $this->assertTrue($this->get($thread)->assertOk()->viewData('page')['props']['ticket']['can_revise']);
        $prefill = $this->get($read)->assertOk()->viewData('page')['props']['prefill'];
        $this->assertSame($ticket->id, $prefill['correction']['id']);
        $this->assertSame($ticket->reference, $prefill['correction']['reference']);
        $this->assertSame($ticket->lab_id, $prefill['lab']);
        $this->assertSame('LOTE-D', $prefill['details']['samples'][1]['lot']);
        $this->assertSame('Em caixa separada', $prefill['details']['samples'][1]['notes']);
        $this->assertArrayNotHasKey('batch_index', $prefill['details']['samples'][1]);
        $this->assertArrayNotHasKey('submitted_scope', $prefill['details']);
        $prefill['details']['samples'][1]['lot'] = 'LOTE-B';
        $data = [
            'request_type' => 'analysis_request', 'title' => $ticket->title, 'email' => $ticket->email,
            'contact' => $ticket->contact, 'priority' => 'high', 'details' => $prefill['details'],
            'revision' => $prefill['correction']['revision'],
        ];
        $this->patch($save, $data)->assertSessionHasNoErrors()->assertRedirect($thread);
        $ticket->refresh();
        $this->assertSame(1, CustomerRequest::query()->forPortal($this->site)->count());
        $this->assertSame($ticket->id, $this->invite->fresh()->customer_request_id);
        $this->assertSame('in_progress', $ticket->status);
        $this->assertSame('high', $ticket->priority);
        $this->assertSame(2, $ticket->analysisVersion());
        $this->assertSame('LOTE-B', $ticket->intakeRows()[1]['lot']);
        $this->assertSame('LOTE-D', $ticket->extra_data['submission_history'][0]['details']['samples'][1]['lot']);
        $this->assertSame(2, $ticket->messages()->count());
        $this->assertSame(1, $ticket->messages()->unreadFor(false)->count());
        $page = $this->get($thread)->assertOk()->viewData('page')['props'];
        $this->assertSame(2, $page['ticket']['version']);
        $this->assertSame('LOTE-B', $page['submission']['rows'][1]['lot']);
        $this->assertStringNotContainsString('LOTE-D', json_encode($page, JSON_THROW_ON_ERROR));
        $this->patchJson($save, $data)->assertUnprocessable()->assertJsonValidationErrors('revision');
        $this->assertSame(2, $ticket->messages()->count());

        $this->staff()->postJson(route('vap_samples.approve', $ticket->id), $old)
            ->assertUnprocessable()->assertJsonValidationErrors('revision');
        $updated = $this->approval($ticket);
        $this->post(route('vap_samples.approve', $ticket->id), $updated)->assertSessionHasNoErrors();
        inertia()->flushShared();
        $this->actingAs($this->site, 'portal');
        $this->get($read)->assertNotFound();
        $this->assertFalse($this->get($thread)->assertOk()->viewData('page')['props']['ticket']['can_revise']);
        $this->patchJson($save, array_replace($data, ['revision' => $ticket->fresh()->analysisRevision()]))
            ->assertUnprocessable()->assertJsonValidationErrors('revision');
        $this->assertSame(2, $ticket->fresh()->analysisVersion());
    }

    public function test_corrections_never_reassign_the_site_or_lab_and_fail_closed_when_approval_wins(): void
    {
        $ticket = $this->submit();
        $save = route('portal.requests.revise', $ticket->id);
        $read = route('portal.requests.index', ['revise' => $ticket->id]);
        $data = $this->payload(['lot' => 'ALTERADO']);
        unset($data['invitation']);
        $data['revision'] = $ticket->analysisRevision();
        $other = PortalServiceInvitation::factory()->create(['customer_id' => $this->site->customer_id]);
        $this->actingAs(Warehouse::findOrFail($other->warehouse_id), 'portal');
        $this->get($read)->assertNotFound();
        $this->patchJson($save, $data)->assertNotFound();
        $this->actingAs($this->site, 'portal');
        $this->patchJson($save, $data + ['invitation' => $other->token, 'destination_lab_id' => $other->lab_id, 'warehouse_id' => $other->warehouse_id])
            ->assertUnprocessable()->assertJsonValidationErrors(['invitation', 'destination_lab_id', 'warehouse_id']);
        $this->patchJson($save, array_replace($data, ['request_type' => 'general_support']))->assertUnprocessable()->assertJsonValidationErrors('request_type');
        $this->assertSame('12-01', $ticket->fresh()->extra_data['lot']);
        $this->assertSame(0, $ticket->messages()->count());
        $approval = $this->approval($ticket);
        $this->post(route('vap_samples.approve', $ticket->id), $approval)->assertSessionHasNoErrors();
        inertia()->flushShared();
        $this->actingAs($this->site, 'portal')->patchJson($save, $data)->assertUnprocessable()->assertJsonValidationErrors('revision');
        $this->assertSame('12-01', $ticket->fresh()->extra_data['lot']);
        $this->assertNotNull($ticket->fresh()->intakeProgress()['approved_at']);
    }

    public function test_a_change_in_technical_criteria_requires_a_new_lab_approval_without_changing_the_customer_selection(): void
    {
        $ticket = $this->submit(['samples' => [['lot' => 'A'], ['lot' => 'B']]]);
        $approval = $this->approval($ticket);
        $approve = route('vap_samples.approve', $ticket->id);
        $receive = route('vap_samples.receive', $ticket->id);
        $this->post($approve, $approval)->assertSessionHasNoErrors();

        $this->parameter->update(['price' => 999]);
        $this->assertTrue($this->screen($ticket)['review']['approved']);
        $this->profile->parameters()->updateExistingPivot($this->parameter->id, ['min_ref_value' => 5]);
        $this->postJson($receive, $this->receipt($approval['revision']))->assertUnprocessable()->assertJsonValidationErrors('revision');
        $review = $this->screen($ticket)['review'];
        $this->assertFalse($review['approved']);
        $this->assertFalse($review['changed']);
        $this->assertTrue($review['configuration_changed']);
        $this->assertArrayNotHasKey('snapshot', $review);
        $this->assertArrayNotHasKey('configuration_revision', $review);
        $this->assertNotSame($approval['revision'], $review['revision']);
        $approval['revision'] = $review['revision'];
        $this->postJson($receive, $this->receipt($approval['revision']))->assertUnprocessable()->assertJsonValidationErrors('revision');
        $this->post($approve, $approval)->assertSessionHasNoErrors();
        $this->post($receive, $this->receipt($approval['revision'], [0, 1]))->assertSessionHasNoErrors();
        $entries = VAPSampleEntry::query()->where('customer_request_id', $ticket->id)->get();
        $this->assertCount(2, $entries);
        foreach ($entries as $entry) {
            $this->assertSame(5.0, (float) data_get($entry->client_submitted_info, 'required_parameters.0.profile_definitions.0.min_ref_value'));
            $this->assertSame($approval['revision'], $entry->client_submitted_info['intake_revision']);
        }
        $this->assertSame(1, $ticket->fresh()->analysisVersion());
    }

    public function test_intake_rolls_back_all_rows_if_the_request_cannot_save_their_receipt(): void
    {
        $ticket = $this->submit(['samples' => [['lot' => 'A'], ['lot' => 'B']]]);
        $approval = $this->approval($ticket);
        $this->post(route('vap_samples.approve', $ticket->id), $approval)->assertSessionHasNoErrors();
        Event::listen('eloquent.saving: '.CustomerRequest::class, function (CustomerRequest $record) use ($ticket): ?bool {
            return $record->is($ticket) && $record->intakeProgress()['received'] === 2 ? false : null;
        });

        $this->postJson(route('vap_samples.receive', $ticket->id), $this->receipt($approval['revision'], [0, 1]))->assertConflict();
        $this->assertSame(0, VAPSampleEntry::query()->where('customer_request_id', $ticket->id)->count());
        $this->assertSame(0, $ticket->fresh()->intakeProgress()['received']);
    }

    public function test_a_lab_can_flag_a_specific_row_and_return_the_same_request_to_its_approval_queue_after_correction(): void
    {
        $items = array_map(fn (int $index): array => ['lot' => 'LV-'.$index], range(1, 21));
        $items[18]['packaging_id'] = $this->packaging->id;
        $ticket = $this->submit(['samples' => $items]);
        $ask = route('customerrequests.messages.store', $ticket->id);
        $approve = route('vap_samples.approve', $ticket->id);
        $body = 'Confirme o lote da amostra 19.';
        $data = ['body' => $body, 'correction' => ['row' => 18, 'revision' => $ticket->analysisRevision()]];
        $this->postJson(route('portal.requests.messages.store', $ticket->id), $data)
            ->assertUnprocessable()->assertJsonValidationErrors('correction');
        $original = $this->approval($ticket);
        $this->assertSame($data['correction']['revision'], $this->screen($ticket)['correctionRevision']);
        $this->postJson($ask, array_replace_recursive($data, ['correction' => ['row' => 22]]))
            ->assertUnprocessable()->assertJsonValidationErrors('correction.row');
        $this->post($ask, $data)->assertSessionHasNoErrors()->assertRedirect(route('vap_samples.review', $ticket->id));
        $this->postJson($ask, $data)->assertUnprocessable()->assertJsonValidationErrors('correction');
        $this->assertSame(1, $ticket->messages()->unreadFor(true)->count());
        $ticket->refresh();
        $this->assertSame(['row' => 18, 'body' => $body], $ticket->pendingCorrection());
        $this->assertNull($this->screen($ticket)['correctionRevision']);
        $this->postJson($approve, $original)->assertUnprocessable()->assertJsonValidationErrors('revision');
        $this->postJson($approve, $this->approval($ticket))->assertUnprocessable()->assertJsonValidationErrors('confirm_changes');
        $queue = fn (string $stage): array => $this->get(route('vap_samples.index', ['portal_stage' => $stage]))
            ->assertOk()->viewData('page')['props']['portalAnalysisRequests']['data'];
        $this->assertSame([], $queue('review'));
        $this->assertTrue($queue('correction')[0]['awaiting_correction']);
        $inbox = $this->get(route('customerrequests.index', ['filter' => 'correction']))->assertOk()->viewData('page')['props']['record']['data'];
        $this->assertSame([$ticket->id], array_column($inbox, 'id'));
        $this->assertArrayNotHasKey('correction_request', $inbox[0]['extra_data']);

        inertia()->flushShared();
        $this->actingAs($this->site, 'portal');
        $prefill = $this->get(route('portal.requests.index', ['revise' => $ticket->id]))->assertOk()->viewData('page')['props']['prefill'];
        $this->assertSame($ticket->pendingCorrection(), $prefill['correction']['feedback']);
        $this->assertSame($this->packaging->id, $prefill['details']['samples'][18]['packaging_id']);
        $prefill['details']['samples'][18]['lot'] = 'LOT-CORRIGIDO';
        $this->patch(route('portal.requests.revise', $ticket->id), [
            'request_type' => 'analysis_request', 'email' => $ticket->email, 'contact' => $ticket->contact,
            'details' => $prefill['details'], 'revision' => $prefill['correction']['revision'],
        ])->assertSessionHasNoErrors();
        $ticket->refresh();
        $this->assertNull($ticket->pendingCorrection());
        $this->assertSame('LOT-CORRIGIDO', $ticket->intakeRows()[18]['lot']);
        $this->assertSame($this->packaging->id, $ticket->intakeRows()[18]['packaging_id']);
        $this->staff();
        $this->assertSame([], $queue('correction'));
        $this->assertSame([$ticket->id], array_column($queue('review'), 'id'));
        $this->post($approve, $this->approval($ticket))->assertSessionHasNoErrors();
        $this->postJson($ask, $data)->assertUnprocessable()->assertJsonValidationErrors('correction');
        $this->assertSame(2, $ticket->messages()->count());
    }

    public function test_unlisted_products_cannot_mix_departments_and_a_matrix_without_a_description_uses_its_code(): void
    {
        $other = AnalysisCategory::query()->create([
            'name' => 'Outro âmbito', 'department_id' => Department::factory()->create()->id,
        ]);
        $second = Profile::query()->create(['name' => 'Outro departamento', 'category_id' => $other->id]);
        $second->parameters()->attach($this->parameter);
        $this->postJson(route('portal.request.store'), $this->payload([
            'product_id' => null, 'product_name' => 'Não listado', 'requested_profiles' => [$this->profile->id, $second->id],
        ]))->assertUnprocessable()->assertJsonValidationErrors('details.requested_profiles');
        $this->assertNull($this->invite->fresh()->consumed_at);
        $matrix = $this->product->matrix;
        $matrix->update(['description' => null]);
        $catalogue = $this->get(route('portal.requests.index'))->assertOk()->viewData('page')['props'];
        $this->assertSame($matrix->code, collect($catalogue['matrixes'])->firstWhere('id', $matrix->id)['description']);
        $this->assertSame($matrix->code, collect($catalogue['products'])->firstWhere('id', $this->product->id)['matrix']);
        $record = $this->submit();
        $this->assertSame($matrix->code, $record->extra_data['matrix']);
        $this->assertSame($matrix->code, $this->screen($record)['review']['scope']['matrix']);
    }

    public function test_internal_controls_never_appear_as_customer_products_or_match_a_portal_delivery(): void
    {
        $control = Product::query()->create([
            'name' => 'Referência interna', 'matrix_id' => $this->product->matrix_id, 'is_control_material' => true,
        ]);
        $portal = $this->get(route('portal.requests.index'))->assertOk()->viewData('page')['props'];
        $this->assertNotContains($control->id, array_column($portal['products'], 'id'));
        $this->postJson(route('portal.request.store'), $this->payload(['product_id' => $control->id]))
            ->assertUnprocessable()->assertJsonValidationErrors('details.product_id');
        $this->assertNull($this->invite->fresh()->consumed_at);
        $ticket = $this->submit(['product_id' => null, 'product_name' => 'Água da nascente']);
        $this->assertNotContains($control->id, array_column($this->screen($ticket)['productOptions'], 'id'));
        $this->assertNull($this->screen($ticket, ['product_id' => $control->id])['review']);
        $this->postJson(route('vap_samples.approve', $ticket->id), [
            'product_id' => $control->id, 'revision' => str_repeat('0', 64), 'confirm_changes' => true,
        ])->assertUnprocessable()->assertJsonValidationErrors('details.product_id');
        $this->assertNull($ticket->fresh()->intakeProgress()['approved_at']);
    }

    public function test_an_internal_lot_with_a_legacy_request_link_never_appears_in_customer_receipts(): void
    {
        $ticket = $this->submit();
        $internal = VAPSampleEntry::factory()->create([
            'lab_id' => $ticket->lab_id, 'customer_id' => $ticket->customer_id, 'warehouse_id' => $ticket->warehouse_id,
            'customer_request_id' => $ticket->id, 'received_at' => now(), 'sample_type' => 'RAW_MATERIAL',
            'client_submitted_info' => ['request_origin' => 'internal'],
        ]);
        $page = $this->get(route('portal.requests.conversation', $ticket->id))->assertOk()->viewData('page')['props'];
        $this->assertSame([], $page['samples']);
        $this->assertFalse(VAPSampleEntry::query()->forCustomerRequest($ticket)->whereKey($internal->id)->exists());
    }

    public function test_a_pending_submission_may_be_cancelled_but_cannot_be_marked_delivered(): void
    {
        $ticket = $this->submit();
        $this->assertFalse($ticket->intakeProgress()['can_complete']);
        $this->assertTrue($ticket->intakeProgress()['can_cancel']);
        $this->postJson(route('portal.request.markAsDone', $ticket->id))->assertUnprocessable()->assertJsonValidationErrors('delivery');
        $this->assertSame('pending', $ticket->fresh()->portal_status);
        $this->delete(route('portal.request.destroy', $ticket->id))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSoftDeleted($ticket);
    }

    public function test_partial_delivery_requires_the_current_received_count_and_preserves_receipts_and_history(): void
    {
        $ticket = $this->submit(['samples' => [
            ['sample_name' => 'A', 'lot' => 'L-1'],
            ['sample_name' => 'B', 'lot' => 'L-2'],
            ['sample_name' => 'C', 'lot' => 'L-3'],
        ]]);
        $complete = route('portal.request.markAsDone', $ticket->id);
        $receive = route('vap_samples.receive', $ticket->id);
        $approval = $this->approval($ticket);
        $this->post(route('vap_samples.approve', $ticket->id), $approval)->assertSessionHasNoErrors();
        $this->actingAs($this->site, 'portal')->postJson($complete)->assertUnprocessable()->assertJsonValidationErrors('delivery');

        $this->staff()->post($receive, $this->receipt($approval['revision']))->assertSessionHasNoErrors();
        $this->assertTrue($ticket->fresh()->intakeProgress()['can_complete']);
        $this->assertFalse($ticket->fresh()->intakeProgress()['can_cancel']);
        $this->actingAs($this->site, 'portal')->deleteJson(route('portal.request.destroy', $ticket->id))
            ->assertUnprocessable()->assertJsonValidationErrors('delivery');
        $this->postJson($complete)->assertUnprocessable()->assertJsonValidationErrors('delivery');
        $this->staff()->post($receive, $this->receipt($approval['revision'], [2]))->assertSessionHasNoErrors();
        $this->actingAs($this->site, 'portal')->postJson($complete, ['end_delivery_after' => 1])
            ->assertUnprocessable()->assertJsonValidationErrors('delivery');
        $this->assertSame('in_progress', $ticket->fresh()->portal_status);
        $this->assertSame(0, $ticket->messages()->count());

        $this->post($complete, ['end_delivery_after' => 2])->assertSessionHasNoErrors()->assertRedirect();
        $this->post($complete, ['end_delivery_after' => 2])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame('completed', $ticket->fresh()->portal_status);
        $this->assertStringContainsString('2 de 3 amostras', $ticket->messages()->unreadFor(false)->sole()->body);
        $this->assertSame(2, VAPSampleEntry::query()->where('customer_request_id', $ticket->id)->count());
        $this->assertSame(2, $ticket->fresh()->intakeProgress()['received']);
        $this->deleteJson(route('portal.request.destroy', $ticket->id))->assertUnprocessable()->assertJsonValidationErrors('delivery');
        $this->staff()->postJson($receive, $this->receipt($approval['revision'], [1]))->assertUnprocessable()->assertJsonValidationErrors('rows');
    }

    public function test_an_entirely_received_analysis_can_be_completed_without_cancelling_the_registered_sample(): void
    {
        $ticket = $this->submit();
        $approval = $this->approval($ticket);
        $this->post(route('vap_samples.approve', $ticket->id), $approval)->assertSessionHasNoErrors();
        $this->post(route('vap_samples.receive', $ticket->id), $this->receipt($approval['revision']))->assertSessionHasNoErrors();
        $complete = route('portal.request.markAsDone', $ticket->id);
        $this->actingAs($this->site, 'portal')->postJson($complete, ['end_delivery_after' => 1])->assertUnprocessable()->assertJsonValidationErrors('delivery');
        $this->post($complete)->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame('completed', $ticket->fresh()->portal_status);
        $this->assertSame(0, $ticket->messages()->count());
        $this->deleteJson(route('portal.request.destroy', $ticket->id))->assertUnprocessable()->assertJsonValidationErrors('delivery');
        $this->assertSame(1, VAPSampleEntry::query()->where('customer_request_id', $ticket->id)->count());
    }
}
