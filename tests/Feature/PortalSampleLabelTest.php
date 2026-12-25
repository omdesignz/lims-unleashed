<?php

namespace Tests\Feature;

use App\Models\CustomerRequest;
use App\Models\Parameter;
use App\Models\PortalServiceInvitation;
use App\Models\User;
use App\Models\VAPSampleEntry;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\PreparesPortalSampleRequests;
use Tests\TestCase;

class PortalSampleLabelTest extends TestCase
{
    use DatabaseTransactions, PreparesPortalSampleRequests;

    private function portal(): static
    {
        inertia()->flushShared();

        return $this->actingAs($this->site, 'portal');
    }

    private function approved(int $count = 1): CustomerRequest
    {
        $rows = [];
        for ($i = 1; $i <= $count; $i++) {
            $rows[] = ['sample_name' => 'Estação de Luanda', 'lot' => 'L-'.$i, 'quantity' => '2 L'];
        }
        $ticket = $this->submit($count === 1 ? [] : ['samples' => $rows]);
        $approval = $this->approval($ticket);
        $this->post(route('vap_samples.approve', $ticket->id), $approval)->assertRedirect()->assertSessionHasNoErrors();

        return $ticket->refresh();
    }

    /** @return array<string,mixed> */
    private function labels(CustomerRequest $ticket): array
    {
        return $this->portal()->get(route('portal.requests.labels', $ticket->id))->assertOk()->viewData('page')['props'];
    }

    public function test_only_the_verified_request_site_can_print_after_approval(): void
    {
        $ticket = $this->submit();
        $url = route('portal.requests.labels', $ticket->id);
        $pdf = route('portal.requests.labels.pdf', $ticket->id);
        $this->get($url)->assertNotFound();
        $this->get($pdf)->assertNotFound();
        $approval = $this->approval($ticket);
        $this->post(route('vap_samples.approve', $ticket->id), $approval)->assertSessionHasNoErrors();
        $sheet = $this->labels($ticket)['sheet'];
        $this->assertSame(1, $sheet['total']);
        $this->assertSame('Origem A', $sheet['rows'][0]['name']);
        $this->assertSame(1, $sheet['rows'][0]['position']);
        $this->assertMatchesRegularExpression('/^L1-\d+-1-[0-9A-F]{20}$/', $sheet['rows'][0]['code']);
        $this->assertSame($sheet, $this->labels($ticket)['sheet']);
        $this->assertStringNotContainsString('Apenas para esta entrega', json_encode($sheet));
        $this->assertStringNotContainsString($this->site->email, json_encode($sheet));

        $other = PortalServiceInvitation::factory()->create(['customer_id' => $ticket->customer_id]);
        $this->actingAs(Warehouse::findOrFail($other->warehouse_id), 'portal')->get($url)->assertNotFound();
        $this->get($pdf)->assertNotFound();
        $this->site->update(['email_verified_at' => null]);
        $this->portal()->get($url)->assertNotFound();
        $this->get($pdf)->assertNotFound();
    }

    public function test_printing_only_the_selected_positions_honours_roll_and_partially_used_a4_stock(): void
    {
        $ticket = $this->approved(3);
        $sheet = $this->labels($ticket)['sheet'];
        $this->assertCount(3, array_unique(array_column($sheet['rows'], 'code')));
        $url = route('portal.requests.labels.pdf', $ticket->id);
        foreach ([
            ['?rows=3,1&start=24', 2],
            ['?rows=2&start=24', 1],
            ['?format=60x40&rows=1,3', 2],
            ['?format=50x30', 3],
            ['', 1],
        ] as [$query, $pages]) {
            $response = $this->get($url.$query)->assertOk()->assertHeader('Content-Type', 'application/pdf')
                ->assertHeader('Content-Disposition', 'inline; filename="etiquetas-pedido-'.$ticket->id.'.pdf"');
            $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
            $this->assertStringStartsWith('%PDF-', $response->getContent());
            $this->assertSame($pages, preg_match_all('~/Type\s*/Page\b~', $response->getContent()));
        }
        foreach (['rows=0', 'rows=1,1', 'rows=2,4', 'rows=abc', 'start=25', 'format=Other', 'edition='.str_repeat('a', 64)] as $query) {
            $this->getJson($url.'?'.$query)->assertUnprocessable();
        }
        $this->assertDatabaseMissing('sample_entries', ['customer_request_id' => $ticket->id]);
    }

    public function test_a_single_label_can_be_read_manual_or_scanned_once_and_only_confirmation_creates_a_sample(): void
    {
        $ticket = $this->approved();
        $sheet = $this->labels($ticket)['sheet'];
        $code = $sheet['rows'][0]['code'];
        $lookup = route('vap_samples.labels.lookup');
        $this->staff()->get(route('vap_samples.scan'))->assertOk();
        $response = $this->postJson($lookup, ['code' => '  '.strtolower($code).' '])->assertOk()
            ->assertJsonPath('sample.index', 0)->assertJsonPath('sample.code', $code)
            ->assertJsonPath('sample.name', 'Origem A')->assertJsonPath('sample.lot', '12-01')
            ->assertJsonPath('ticket.total', 1)->assertJsonPath('ticket.received_indexes', [])
            ->assertJsonPath('ticket.notes', 'Apenas para esta entrega')
            ->assertJsonMissingPath('ticket.email')->assertJsonMissingPath('ticket.extra_data');
        $this->assertDatabaseMissing('sample_entries', ['customer_request_id' => $ticket->id]);
        $data = $this->receipt($response->json('ticket.revision')) + ['codes' => [$code]];
        $url = route('vap_samples.receive', $ticket->id);
        $this->postJson($url, [...$data, 'received' => false])->assertUnprocessable()->assertJsonValidationErrors('received');
        $this->post($url, $data)->assertSessionHasNoErrors()->assertRedirect(route('vap_samples.scan'));
        $this->postJson($url, $data)->assertUnprocessable()->assertJsonValidationErrors(['rows', 'received.0']);
        $entry = VAPSampleEntry::query()->where('customer_request_id', $ticket->id)->sole();
        $this->postJson($lookup, ['code' => $code])->assertUnprocessable()->assertJsonValidationErrors('code')->assertSee($entry->code);
        $this->assertSame('portal_qr', $entry->client_submitted_info['intake_method']);
        $this->assertSame($this->operator->id, $entry->received_by_id);
        $this->assertNull($entry->client_submitted_info['batch_sample_index']);
        $this->assertStringNotContainsString($code, json_encode($entry->client_submitted_info));
        $this->assertNull($this->labels($ticket)['sheet']);
        $this->getJson(route('portal.requests.labels.pdf', $ticket->id))->assertUnprocessable();
    }

    public function test_scans_bind_the_exact_rows_and_reprinting_the_remainder_keeps_original_numbers_and_codes(): void
    {
        $ticket = $this->approved(4);
        $sheet = $this->labels($ticket)['sheet'];
        $codes = array_column($sheet['rows'], 'code');
        $lookup = route('vap_samples.labels.lookup');
        $url = route('vap_samples.receive', $ticket->id);
        $response = $this->staff()->postJson($lookup, ['code' => $codes[2]])->assertOk()
            ->assertJsonPath('sample.index', 2)->assertJsonPath('sample.lot', 'L-3');
        $revision = $response->json('ticket.revision');
        $delivery = $this->receipt($revision, [2, 0]);
        foreach ([[$codes[0]], [$codes[0], $codes[2]], [$codes[2], $codes[2]], [$codes[2], $codes[1]], []] as $wrong) {
            $this->postJson($url, $delivery + ['codes' => $wrong])->assertUnprocessable();
        }
        $this->assertDatabaseMissing('sample_entries', ['customer_request_id' => $ticket->id]);
        $this->post($url, $delivery + ['codes' => [$codes[2], $codes[0]]])->assertSessionHasNoErrors()->assertRedirect(route('vap_samples.scan'));
        $this->postJson($lookup, ['code' => $codes[2]])->assertUnprocessable();
        $this->postJson($lookup, ['code' => $codes[1]])->assertOk()->assertJsonPath('ticket.received_indexes', [0, 2]);
        $remaining = $this->labels($ticket)['sheet'];
        $this->assertSame([$sheet['rows'][1], $sheet['rows'][3]], $remaining['rows']);
        $this->assertSame(4, $remaining['total']);
        $this->getJson(route('portal.requests.labels.pdf', $ticket->id).'?rows=2,3')->assertUnprocessable();
        $this->get(route('portal.requests.labels.pdf', $ticket->id).'?rows=2,4')->assertOk();
        $this->staff()->postJson($url, $this->receipt($revision, [1, 2]) + ['codes' => [$codes[1], $codes[2]]])
            ->assertUnprocessable()->assertJsonValidationErrors('rows');
        $this->assertSame(2, $ticket->fresh()->intakeProgress()['received']);
        $this->post($url, $this->receipt($revision, [3, 1]) + ['codes' => [$codes[3], $codes[1]]])->assertSessionHasNoErrors();
        $this->assertSame(4, $ticket->fresh()->intakeProgress()['received']);
        $this->postJson($url, $delivery + ['codes' => [$codes[2], $codes[0]]])
            ->assertUnprocessable()->assertJsonValidationErrors(['rows', 'received.0', 'received.2']);
        $samples = VAPSampleEntry::query()->where('customer_request_id', $ticket->id)->orderBy('id')->get();
        $this->assertSame(['L-3', 'L-1', 'L-4', 'L-2'], $samples->map(fn (VAPSampleEntry $entry): string => $entry->client_submitted_info['batch_sample']['lot'])->all());
    }

    public function test_changed_approval_revokes_old_codes_even_if_the_index_stays_the_same(): void
    {
        $ticket = $this->approved();
        $sheet = $this->labels($ticket)['sheet'];
        $old = $sheet['rows'][0]['code'];
        $lookup = route('vap_samples.labels.lookup');
        $this->profile->parameters()->attach(Parameter::query()->create(['name' => 'Transparência', 'active' => true]));
        $this->assertNull($this->labels($ticket)['sheet']);
        $this->staff()->postJson($lookup, ['code' => $old])->assertUnprocessable()->assertJsonValidationErrors('code');
        $approval = $this->approval($ticket);
        $this->post(route('vap_samples.approve', $ticket->id), $approval + ['confirm_changes' => true])->assertSessionHasNoErrors();
        $new = $this->labels($ticket)['sheet']['rows'][0]['code'];
        $this->assertNotSame($old, $new);
        $this->getJson(route('portal.requests.labels.pdf', $ticket->id).'?edition='.$sheet['edition'])->assertUnprocessable();
        $this->staff()->postJson($lookup, ['code' => $old])->assertUnprocessable();
        $this->postJson(route('vap_samples.receive', $ticket->id), $this->receipt($approval['revision']) + ['codes' => [$old]])
            ->assertUnprocessable()->assertJsonValidationErrors('code');
        $this->postJson($lookup, ['code' => $new])->assertOk();
        $ticket->update(['status' => 'completed']);
        $this->postJson($lookup, ['code' => $new])->assertUnprocessable();
        $this->assertNull($this->labels($ticket)['sheet']);
    }

    public function test_scanning_checks_the_current_lab_site_operator_qualification_and_code(): void
    {
        $ticket = $this->approved(2);
        $code = $this->labels($ticket)['sheet']['rows'][0]['code'];
        $lookup = route('vap_samples.labels.lookup');
        $this->staff();
        foreach (['broken', 'https://example.test', preg_replace('/-1-(?=[^-]+$)/', '-2-', $code), substr($code, 0, -1).(str_ends_with($code, '0') ? '1' : '0')] as $value) {
            $this->postJson($lookup, ['code' => $value])->assertUnprocessable()->assertJsonValidationErrors('code');
        }
        $this->qualification->update(['is_active' => false]);
        $this->postJson($lookup, ['code' => $code])->assertForbidden();
        $this->qualification->update(['is_active' => true]);
        $otherLab = PortalServiceInvitation::factory()->create()->lab_id;
        DB::table('lab_user')->insert(['lab_id' => $otherLab, 'user_id' => $this->operator->id]);
        $this->withSession(['active_lab_id' => $otherLab])->postJson($lookup, ['code' => $code])->assertNotFound();
        $reader = User::factory()->create(['is_active' => true, 'email_verified_at' => now()]);
        DB::table('lab_user')->insert(['lab_id' => $ticket->lab_id, 'user_id' => $reader->id]);
        $this->actingAs($reader)->withSession(['active_lab_id' => $ticket->lab_id])->postJson($lookup, ['code' => $code])->assertForbidden();
        $this->staff()->withSession(['impersonate' => 1])->postJson($lookup, ['code' => $code])->assertForbidden();
    }

    public function test_a_manual_receipt_between_lookup_and_confirmation_keeps_the_rest_available(): void
    {
        $ticket = $this->approved(3);
        $sheet = $this->labels($ticket)['sheet'];
        [$first, $second, $third] = array_column($sheet['rows'], 'code');
        $url = route('vap_samples.receive', $ticket->id);
        $lookup = route('vap_samples.labels.lookup');
        $revision = $this->staff()->postJson($lookup, ['code' => $first])->assertOk()->json('ticket.revision');
        $this->postJson($lookup, ['code' => $third])->assertOk();
        $this->post($url, $this->receipt($revision, [2]))->assertSessionHasNoErrors()->assertRedirect(route('vap_samples.review', $ticket->id));

        $this->postJson($url, $this->receipt($revision, [0, 2]) + ['codes' => [$first, $third]])
            ->assertUnprocessable()->assertJsonValidationErrors(['rows', 'received.2'])
            ->assertJsonPath('errors.rows.0', 'A amostra 3 já foi recebida. Retire da lista o que já foi registado.');
        $entry = VAPSampleEntry::query()->where('customer_request_id', $ticket->id)->sole();
        $this->postJson($lookup, ['code' => $third])->assertUnprocessable()->assertJsonValidationErrors('code')->assertSee($entry->code);
        $this->assertSame('portal_manual', $entry->client_submitted_info['intake_method']);

        $pdf = route('portal.requests.labels.pdf', $ticket->id);
        $labels = route('portal.requests.labels', $ticket->id);
        $this->portal()->get($pdf.'?edition='.$sheet['edition'])->assertRedirect($labels)->assertSessionHasErrors('labels');
        $remaining = $this->labels($ticket)['sheet'];
        $this->assertSame([$first, $second], array_column($remaining['rows'], 'code'));
        $this->assertNotSame($sheet['edition'], $remaining['edition']);
        $this->get($pdf.'?edition='.$remaining['edition'])->assertOk()->assertHeader('Content-Type', 'application/pdf');

        $this->staff()->post($url, $this->receipt($revision, [0]) + ['codes' => [$first]])->assertSessionHasNoErrors();
        $this->assertSame(2, $ticket->fresh()->intakeProgress()['received']);
        $this->assertSame([$second], array_column($this->labels($ticket)['sheet']['rows'], 'code'));
    }

    public function test_selecting_a_request_obeys_laboratory_scope_and_print_views_are_private(): void
    {
        $ticket = $this->approved();
        $labels = route('portal.requests.labels', $ticket->id);
        $response = $this->portal()->get($labels)->assertOk();
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', $response->headers->get('Cache-Control'));
        $this->get(route('portal.requests.labels.pdf', $ticket->id).'?start=25')->assertRedirect($labels);
        $this->withSession(['impersonate' => 1])->get($labels)->assertForbidden();
        $this->withSession(['impersonate' => 1])->get(route('portal.requests.labels.pdf', $ticket->id))->assertForbidden();

        $scanner = route('vap_samples.scan', ['request_id' => $ticket->id]);
        $this->staff()->get($scanner)->assertForbidden();
        $this->session(['impersonate' => null]);
        $props = $this->staff()->get($scanner)->assertOk()->viewData('page')['props'];
        $this->assertSame($ticket->only(['id', 'reference']), $props['selectedRequest']);
        $this->getJson(route('vap_samples.scan', ['request_id' => 'invalid']))->assertUnprocessable();

        $otherLab = PortalServiceInvitation::factory()->create()->lab_id;
        DB::table('lab_user')->insert(['lab_id' => $otherLab, 'user_id' => $this->operator->id]);
        $this->withSession(['active_lab_id' => $otherLab])->get($scanner)->assertNotFound();
    }
}
