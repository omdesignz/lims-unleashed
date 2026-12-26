<?php

namespace Tests\Feature;

use App\Models\Attachment;
use App\Models\Customer;
use App\Models\Department;
use App\Models\InventoryDelivery;
use App\Models\Message;
use App\Models\Role;
use App\Models\User;
use App\Models\VAPLab;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Input the application cannot use is answered with a reason, never with a failure page.
 */
class RefusedInputTest extends TestCase
{
    use DatabaseTransactions;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create(['is_active' => true]);
        $this->admin->assignRole(Role::findOrCreate('admin', 'web'));
        $this->actingAs($this->admin);
    }

    public function test_a_value_the_database_refuses_returns_to_the_form_with_the_reason(): void
    {
        $department = Department::factory()->create();
        Route::middleware('web')->post('/teste/recusa', fn () => DB::transaction(fn () => DB::table('departments')
            ->where('id', $department->id)->update(['name' => Str::repeat('a', 300)])));

        $this->from('/departments')->post('/teste/recusa')->assertRedirect('/departments')
            ->assertSessionHasErrors(['record' => 'Um dos textos é demasiado longo. Encurte-o e volte a guardar.']);
        $this->postJson('/teste/recusa')->assertUnprocessable()->assertJson(['message' => 'Um dos textos é demasiado longo. Encurte-o e volte a guardar.']);
    }

    public function test_a_message_keeps_its_sender_and_its_attachments_can_be_opened(): void
    {
        Storage::fake();
        $receiver = User::factory()->create();

        $this->post(route('messages.store'), [
            'receiver_id' => $receiver->id, 'message' => 'Segue o relatório.',
            'attachments' => [UploadedFile::fake()->create('relatorio.pdf', 20, 'application/pdf')],
        ])->assertSessionHasNoErrors();

        $message = Message::query()->where('receiver_id', $receiver->id)->sole();
        $attachment = Attachment::query()->where('message_id', $message->id)->sole();
        $this->assertSame($this->admin->id, $message->sender_id);
        $this->get(route('messages.edit', $message->id))->assertOk();
        $this->get(route('messages.index'))->assertOk();
        $this->get(route('messages.attachments.show', [$message->id, $attachment->id]))->assertOk();
        $this->get(route('messages.attachments.show', [$message->id + 1, $attachment->id]))->assertNotFound();

        $this->put(route('messages.update', $message->id), [
            'message' => 'Corrigido.', 'edited_at' => now()->toDateTimeString(),
            'attachments' => [UploadedFile::fake()->create('novo.pdf', 20, 'application/pdf')],
        ])->assertSessionHasNoErrors();
        $this->assertSame('Corrigido.', $message->fresh()->message);
        $this->assertNotSame($attachment->id, Attachment::query()->where('message_id', $message->id)->sole()->id);
    }

    public function test_an_incomplete_delivery_is_refused_and_the_list_can_be_searched(): void
    {
        $this->post(route('ideliveries.store'), [])->assertSessionHasErrors(['sales_date', 'customer_id', 'items']);
        $this->post(route('ideliveries.store'), ['customer_id' => 'x', 'items' => ['x']])->assertSessionHasErrors(['customer_id']);

        $customer = Customer::query()->create(['name' => 'Moagem '.Str::random(8), 'code' => Str::random(8)]);
        $delivery = InventoryDelivery::query()->create(['sales_date' => '2026-12-01', 'customer_id' => $customer->id]);
        $page = $this->get(route('ideliveries.index', ['search' => Str::lower($customer->name)]))->assertOk()->viewData('page');
        $this->assertSame([$delivery->id], collect(data_get($page, 'props.record.data'))->pluck('id')->all());
    }

    public function test_results_without_values_are_refused_with_messages(): void
    {
        $lab = VAPLab::factory()->create();
        DB::table('lab_user')->insert(['lab_id' => $lab->id, 'user_id' => $this->admin->id]);
        $this->withSession(['active_lab_id' => $lab->id]);

        foreach (['results.store', 'results.store.individual', 'results.storeCounterAnalysisResults'] as $name) {
            $this->post(route($name), ['results' => [['status' => 'x']]])->assertRedirect()->assertSessionHasErrors();
        }
    }

    public function test_a_department_keeps_its_supervisor(): void
    {
        $this->post(route('departments.store'), [
            'name' => 'Química '.Str::random(6), 'email' => Str::lower(Str::random(8)).'@example.test',
            'supervisor_id' => ['value' => $this->admin->id, 'label' => $this->admin->name],
        ])->assertSessionHasNoErrors();

        $this->assertSame($this->admin->id, Department::query()->latest('id')->first()->supervisor->id);
    }

    public function test_only_an_image_is_kept_as_a_signature(): void
    {
        foreach ([null, 'texto', 'data:text/plain;base64,'.base64_encode('texto')] as $signature) {
            $this->post(route('users.setsignature'), ['signature' => $signature])->assertSessionHasErrors('signature');
        }
    }

    public function test_the_tax_authority_answer_is_explained(): void
    {
        $ask = fn (?string $number) => $this->getJson(route('customers.taxData', ['tax_number' => $number]));

        Http::fakeSequence()
            ->push(['success' => true, 'data' => ['gsmc' => 'Moagem do Sul']])
            ->push(['success' => false])
            ->push('<html></html>', 503)
            ->whenEmpty(fn () => throw new ConnectionException('sem ligação'));

        $ask('5000000001')->assertOk()->assertJson(['gsmc' => 'Moagem do Sul']);
        $ask('5000000002')->assertNotFound()->assertJson(['message' => 'A autoridade fiscal não tem nenhum contribuinte com este NIF.']);
        $ask('5000000003')->assertStatus(502);
        $ask('5000000004')->assertStatus(502);
        $ask('../outro')->assertUnprocessable();
        $ask(null)->assertUnprocessable();
    }

    public function test_the_activity_stream_ends_by_itself(): void
    {
        Sleep::fake(syncWithCarbon: true);
        activity()->by($this->admin)->log('teste do canal');

        $response = $this->get(route('systemactivity.stream'))->assertOk();

        $this->assertStringContainsString('teste do canal', $response->streamedContent());
        Sleep::assertSleptTimes(5);
    }

    public function test_an_unfinished_batch_a_typed_date_and_an_unusual_page_size_do_not_break_a_list(): void
    {
        $batch = (string) Str::uuid();
        activity()->by($this->admin)->tap(fn ($activity) => $activity->batch_uuid = $batch)->log('registo do lote');
        $this->get(route('systemactivity.index', ['batch_uuid' => substr($batch, 0, 11)]))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('record.total', 1));

        $this->get(route('proposaltemplates.index', ['per_page' => 'todos']))->assertOk();

        $lab = VAPLab::factory()->create();
        DB::table('lab_user')->insert(['lab_id' => $lab->id, 'user_id' => $this->admin->id]);
        $this->withSession(['active_lab_id' => $lab->id]);
        $this->getJson(route('admin.notifications.index', ['date_from' => 'ontem à tarde', 'user_id' => 'Ana']))
            ->assertUnprocessable()->assertJsonValidationErrors(['date_from', 'user_id']);
        $this->getJson(route('admin.notifications.export', ['start_date' => '2026-13-45']))->assertUnprocessable();
    }

    public function test_an_impossible_date_in_an_address_is_not_a_failure(): void
    {
        foreach (['2026-13-45', 'abc'] as $date) {
            Route::middleware('web')->get('/teste/data/'.$date, fn () => DB::transaction(
                fn () => DB::table('users')->whereDate('created_at', '>=', $date)->count()));
            $this->get('/teste/data/'.$date)->assertNotFound();
        }
    }
}
