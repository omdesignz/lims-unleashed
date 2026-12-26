<?php

namespace Tests\Feature;

use App\Actions\CreatePortalDocumentsDemo;
use App\Models\CollectionProduct;
use App\Models\Customer;
use App\Models\CustomerRequest;
use App\Models\CustomerRequestMessage;
use App\Models\FAQ;
use App\Models\FAQCategory;
use App\Models\Permission;
use App\Models\PortalServiceInvitation;
use App\Models\Profile;
use App\Models\Role;
use App\Models\User;
use App\Models\VAPLab;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class CustomerRequestConversationTest extends TestCase
{
    use DatabaseTransactions;

    private Warehouse $site;

    private VAPLab $lab;

    private User $operator;

    private CustomerRequest $ticket;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $invitation = PortalServiceInvitation::factory()->create();
        $this->site = Warehouse::findOrFail($invitation->warehouse_id);
        $this->lab = $invitation->lab;
        $this->operator = User::factory()->create(['is_active' => true, 'email_verified_at' => now()]);
        $this->operator->assignRole(Role::findOrCreate('admin', 'web'));
        DB::table('lab_user')->insert(['lab_id' => $this->lab->id, 'user_id' => $this->operator->id]);
        $this->actingAs($this->site, 'portal')->post(route('portal.request.store'), [
            'invitation' => $invitation->token, 'request_type' => 'general_support', 'title' => 'Informação',
            'description' => 'Posso entregar amanhã?', 'email' => $this->site->email, 'contact' => '900000000',
        ])->assertSessionHasNoErrors()->assertRedirect(route('portal.requests.conversation', $invitation->fresh()->customer_request_id));
        $this->ticket = CustomerRequest::findOrFail($invitation->fresh()->customer_request_id);
    }

    private function staff(): static
    {
        inertia()->flushShared();

        return $this->actingAs($this->operator, 'web')->withSession(['active_lab_id' => $this->lab->id]);
    }

    private function portal(): static
    {
        inertia()->flushShared();

        return $this->actingAs($this->site, 'portal');
    }

    public function test_both_inboxes_and_read_receipts_follow_the_actual_request_and_guard(): void
    {
        $portal = route('portal.requests.conversation', $this->ticket);
        $staff = route('customerrequests.conversation', $this->ticket);
        $this->get($portal)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('ClientPortal/Requests/Conversation')->has('messages', 0)->where('ticket.laboratory', $this->lab->name));
        $this->post(route('portal.requests.messages.store', $this->ticket), ['body' => 'A que horas?'])->assertRedirect($portal);
        $first = $this->ticket->messages()->sole();
        $this->assertNull($first->staff_id);
        $this->staff()->get(route('customerrequests.index', ['search' => $this->ticket->reference]))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('record.data.0.unread_messages', 1)->where('record.data.0.can_contact', true));
        $this->get($staff)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('CustomerRequests/Conversation')->where('messages.0.body', 'A que horas?')->where('messages.0.unread', true));
        $this->post(route('customerrequests.messages.store', $this->ticket), ['body' => 'Até às dez.', 'seen' => [$first->id]])->assertRedirect($staff);
        $this->assertNotNull($first->fresh()->read_at);
        $reply = $this->ticket->messages()->latest('id')->firstOrFail();
        $this->assertSame($this->operator->id, $reply->staff_id);
        $this->assertSame('in_progress', $this->ticket->fresh()->status);
        $this->assertSame($this->ticket->extra_data->all(), $this->ticket->fresh()->extra_data->all());

        $this->portal()->get(route('portal.home'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('unread_requests', 1)->where('recentRequests.data.0.unread_messages', 1)->where('laboratories.0.id', $this->lab->id));
        $this->get(route('portal.services'))->assertInertia(fn (Assert $page) => $page->where('unread_requests', 1));
        $this->get(route('portal.requests.index', ['status_filter' => 'unread']))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('record.meta.total', 1)->where('status_counts.in_progress', 1));
        $this->get($portal)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('messages.1.from_lab', true)->where('messages.1.body', 'Até às dez.')->missing('messages.1.staff_id')->missing('ticket.extra_data'));
        $question = CustomerRequestMessage::factory()->for($this->ticket)->create();
        $this->staff()->from($staff)->post(route('customerrequests.messages.read', $this->ticket), ['ids' => [$question->id]])->assertRedirect($staff);
        $this->assertNotNull($question->fresh()->read_at);
        $question->delete();
        $this->portal();
        $newer = CustomerRequestMessage::factory()->for($this->ticket)->fromStaff($this->operator)->create();
        $foreign = CustomerRequestMessage::factory()->fromStaff($this->operator)->create();
        $this->from($portal)->post(route('portal.requests.messages.read', $this->ticket), ['ids' => [$reply->id, $foreign->id]])->assertRedirect($portal);
        $this->assertNotNull($reply->fresh()->read_at);
        $this->assertNull($newer->fresh()->read_at);
        $this->assertNull($foreign->fresh()->read_at);
        $this->post(route('portal.requests.messages.store', $this->ticket), ['body' => 'Obrigado!', 'seen' => [$newer->id]])->assertRedirect($portal);
        $this->get(route('portal.requests.index', ['status_filter' => 'unread']))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('record.meta.total', 0)->where('unread_requests', 0));
        $this->assertNull($this->ticket->messages()->latest('id')->firstOrFail()->staff_id);
    }

    public function test_thread_requires_ownership_for_both_sides_even_after_reassignment(): void
    {
        $other = PortalServiceInvitation::factory()->create(['customer_id' => $this->site->customer_id]);
        $foreign = CustomerRequest::create($other->only('lab_id', 'customer_id', 'warehouse_id'));
        $this->get(route('portal.requests.conversation', $foreign))->assertNotFound();
        $this->post(route('portal.requests.messages.store', $foreign), ['body' => 'No'])->assertNotFound();
        $this->post(route('portal.requests.messages.read', $foreign), ['ids' => [1]])->assertNotFound();
        $this->staff()->get(route('customerrequests.conversation', $foreign))->assertNotFound();
        $this->post(route('customerrequests.messages.store', $foreign), ['body' => 'No'])->assertNotFound();
        $this->withSession(['impersonate' => 1])->post(route('customerrequests.messages.store', $this->ticket), ['body' => 'No'])->assertForbidden();
        $this->session(['impersonate' => null]);
        $this->site->update(['customer_id' => Customer::create(['name' => 'New customer'])->id]);
        $this->get(route('customerrequests.conversation', $this->ticket))->assertNotFound();
        $this->portal()->get(route('portal.requests.conversation', $this->ticket))->assertNotFound();
        $this->post(route('portal.requests.messages.store', $this->ticket), ['body' => 'No'])->assertNotFound();
        $this->assertSame(0, $this->ticket->messages()->count());
    }

    public function test_invalid_or_closed_requests_do_not_accept_messages(): void
    {
        $url = route('portal.requests.messages.store', $this->ticket);
        foreach ([' ', str_repeat('a', 3001)] as $body) {
            $this->post($url, ['body' => $body])->assertSessionHasErrors('body');
        }
        $this->post($url, ['body' => 'No', 'staff_id' => $this->operator->id])->assertSessionHasErrors('staff_id');
        $this->post(route('portal.request.markAsDone', $this->ticket))->assertRedirect();
        $this->post($url, ['body' => 'No'])->assertSessionHasErrors('body');
        $this->staff()->post(route('customerrequests.messages.store', $this->ticket), ['body' => 'No'])->assertSessionHasErrors('body');
        $this->assertSame(0, $this->ticket->messages()->count());
        $this->ticket->delete();
        $this->portal()->get(route('portal.requests.conversation', $this->ticket))->assertNotFound();
    }

    public function test_read_only_staff_cannot_send_or_acknowledge_messages_and_revoked_access_is_denied(): void
    {
        $staff = User::factory()->create(['is_active' => true, 'email_verified_at' => now()]);
        DB::table('lab_user')->insert(['lab_id' => $this->lab->id, 'user_id' => $staff->id]);
        $this->operator = $staff;
        $thread = route('customerrequests.conversation', $this->ticket);
        $write = route('customerrequests.messages.store', $this->ticket);
        $this->staff()->get($thread)->assertForbidden();
        $staff->givePermissionTo(Permission::findOrCreate('view_customer_requests', 'web'));
        $this->get($thread)->assertOk()->assertInertia(fn (Assert $page) => $page->where('canRespond', false));
        $this->post($write, ['body' => 'No'])->assertForbidden();
        $this->post(route('customerrequests.messages.read', $this->ticket), ['ids' => [1]])->assertForbidden();
        $staff->givePermissionTo(Permission::findOrCreate('edit_customer_requests', 'web'));
        DB::table('lab_user')->where('user_id', $staff->id)->delete();
        $this->post($write, ['body' => 'No'])->assertForbidden();
        $this->assertSame(0, $this->ticket->messages()->count());
    }

    public function test_only_confirmed_site_and_active_lab_can_correspond(): void
    {
        $thread = route('portal.requests.conversation', $this->ticket);
        $write = route('portal.requests.messages.store', $this->ticket);
        $this->site->update(['email_verified_at' => null]);
        $this->get($thread)->assertNotFound();
        $this->post($write, ['body' => 'No'])->assertForbidden();
        $this->site->update(['email_verified_at' => now()]);
        $this->lab->delete();
        $this->get($thread)->assertNotFound();
        $this->post($write, ['body' => 'No'])->assertNotFound();
        $this->assertSame(0, $this->ticket->messages()->count());
    }

    public function test_unread_filters_and_badges_exclude_inaccessible_conversations(): void
    {
        CustomerRequestMessage::factory()->for($this->ticket)->create();
        CustomerRequestMessage::factory()->for($this->ticket)->fromStaff($this->operator)->create();
        $inbox = route('customerrequests.index', ['filter' => 'unread']);
        $this->staff()->get($inbox)->assertInertia(fn (Assert $page) => $page->has('record.data', 1)
            ->where('query.filter', 'unread')->where('record.data.0.unread_messages', 1));
        $this->get(route('customerrequests.index', ['search' => ['bad']]))->assertSessionHasErrors('search');
        $this->site->update(['email_verified_at' => null]);
        $this->get($inbox)->assertInertia(fn (Assert $page) => $page->has('record.data', 0));
        $this->site->update(['email_verified_at' => now()]);
        $this->lab->delete();
        $this->portal()->get(route('portal.home'))->assertInertia(fn (Assert $page) => $page
            ->where('unread_requests', 0)->where('recentRequests.data.0.unread_messages', 0)
            ->where('recentRequests.data.0.can_contact', false)->missing('recentRequests.data.0.last_message_at'));
        $this->get(route('portal.requests.index', ['status_filter' => 'unread']))->assertInertia(fn (Assert $page) => $page->has('record.data', 0));
    }

    public function test_newest_messages_are_shown_in_order_without_staff_metadata(): void
    {
        $this->ticket->update(['extra_data' => ['invoice_reference' => 'FT-24', 'validated_by_name' => 'Hidden']]);
        $rows = CustomerRequestMessage::factory()->for($this->ticket)->count(27)->create();
        $thread = route('portal.requests.conversation', $this->ticket);
        $this->get($thread)->assertOk()->assertInertia(fn (Assert $page) => $page->has('messages', 25)
            ->where('messages.0.id', $rows[2]->id)->where('messages.24.id', $rows[26]->id)
            ->where('ticket.details.invoice_reference', 'FT-24')->missing('ticket.details.validated_by_name')
            ->where('newer', null)->where('older', $thread.'?page=2'));
        $this->get($thread.'?page=2')->assertOk()->assertInertia(fn (Assert $page) => $page->has('messages', 2)
            ->where('messages.0.id', $rows[0]->id)->where('older', null));
        $this->get(route('portal.requests.index'))->assertInertia(fn (Assert $page) => $page
            ->missing('record.data.0.extra_data.validated_by_name')->missing('record.data.0.links'));
    }

    public function test_conversation_names_profiles_and_shows_only_submitted_sample_and_collection_fields(): void
    {
        $profile = Profile::create(['name' => 'Controlo', 'code' => fake()->unique()->numerify('QA-######'), 'price' => 0]);
        $this->ticket->update(['request_type' => 'analysis_request', 'extra_data' => [
            'requested_profiles' => [$profile->id], 'notes' => 'Frasco 2', 'collection_required' => true,
            'samples' => [['sample_name' => 'A', 'lot' => '24', 'internal_id' => 88, 'notes' => ['private' => 'hidden']]],
            'validated_by_id' => 34,
        ]]);
        $thread = route('portal.requests.conversation', $this->ticket);
        $this->get($thread)->assertInertia(fn (Assert $page) => $page->where('ticket.details.collection_required', true)
            ->where('submission.profile_names', ['Controlo'])->where('submission.notes', 'Frasco 2')
            ->where('submission.rows.0', ['sample_name' => 'A', 'lot' => '24'])->missing('ticket.details.validated_by_id'));
        $this->ticket->update(['request_type' => 'collection_request', 'extra_data' => [
            'items' => [['name' => 'Garrafa', 'quantity' => 2, 'cost' => 19], ['internal_id' => 123]],
        ]]);
        $this->get($thread)->assertInertia(fn (Assert $page) => $page->where('ticket.details.item_count', 1)
            ->missing('ticket.details.items')->where('submission.rows', [['name' => 'Garrafa', 'quantity' => 2]]));
        $this->staff()->get(route('customerrequests.conversation', $this->ticket))
            ->assertInertia(fn (Assert $page) => $page->where('submission.rows.0.name', 'Garrafa'));
    }

    public function test_search_finds_published_answers_and_support_links_keep_context(): void
    {
        $category = FAQCategory::create(['name' => fake()->uuid()]);
        $question = FAQ::create(['category_id' => $category->id, 'description' => 'Em que horário?']);
        $question->answers()->create(['description' => 'Atendimento das 8h às 12h.']);
        $question->answers()->create(['description' => 'Horário antigo'])->delete();
        $this->get(route('portal.faqs', ['category' => $category->id, 'search' => 'atendimento']))
            ->assertInertia(fn (Assert $page) => $page->has('record.data', 1)->where('record.data.0.id', $question->id));
        $this->get(route('portal.faqs', ['category' => $category->id, 'search' => 'antigo']))
            ->assertInertia(fn (Assert $page) => $page->has('record.data', 0));
        $this->get(route('portal.requests.index', [
            'service' => 'billing_support', 'reference' => 'FT-24', 'lab' => $this->lab->id, 'new' => 1,
        ]))->assertInertia(fn (Assert $page) => $page->where('prefill.reference', 'FT-24')
            ->where('prefill.lab', $this->lab->id)->where('prefill.open_form', true)->missing('query.request_type'));
    }

    public function test_collection_links_and_thread_documents_only_expose_released_certificates_for_this_site(): void
    {
        $demo = app(CreatePortalDocumentsDemo::class)->execute();
        $this->site = Warehouse::findOrFail($demo['portal']['id']);
        CollectionProduct::query()->forceCreate(['warehouse_id' => $this->site->id, 'customer_id' => $this->ticket->customer_id]);
        $this->portal()->get(route('portal.collections'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('summary.total', 2)->where('summary.certificate_ready', 1)->missing('record.data.0.quality_certificate')
            ->missing('record.data.0.links.edit_path')->missing('record.data.0.scope_control'));
        $this->get(route('portal.collections', ['status_filter' => 'certificate_ready']))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('record.data', 1)
                ->where('record.data.0.links.pdf_quality_certificate', route('portal.qualitycertificates.getQualityCertificatePDF', ['id' => $demo['documents']['quality_certificate']])));
        $this->get(route('portal.collections.export'))->assertOk()->assertDownload('portal-collections-parameters.xlsx');
        $this->get(route('portal.requests.conversation', $demo['request_id']))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('messages.0.unread', true)->has('submission.rows', 2)->has('samples', 2)->missing('samples.0.received_by_id')
            ->has('certificates', 1)->where('certificates.0.id', $demo['documents']['quality_certificate']));

        auth('portal')->logout();
        $this->getJson(route('portal.passkeys.authentication_options'))->assertOk()->assertJsonStructure(['challenge']);
    }
}
