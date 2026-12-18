<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Role;
use App\Models\User;
use App\Models\VAPLab;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class CustomerSiteWorkflowTest extends TestCase
{
    use DatabaseTransactions;

    private User $staff;

    private Customer $customer;

    private Warehouse $site;

    protected function setUp(): void
    {
        parent::setUp();
        $lab = VAPLab::factory()->create();
        $this->staff = User::factory()->create(['is_active' => true]);
        DB::table('lab_user')->insert(['user_id' => $this->staff->id, 'lab_id' => $lab->id]);
        $this->actingAs($this->staff)->withSession(['active_lab_id' => $lab->id]);
        $this->customer = Customer::create(['name' => 'Sede '.Str::uuid()]);
        $this->site = Warehouse::create([
            'name' => 'Luanda '.Str::uuid(), 'code' => 'SE-'.Str::upper(Str::random(9)), 'customer_id' => $this->customer->id,
            'email' => Str::uuid().'@example.test', 'email_verified_at' => now(), 'address' => 'Luanda',
        ]);
    }

    public function test_a_search_includes_the_site_code_name_and_customer_and_respects_archive_status(): void
    {
        $this->staff->assignRole(Role::findOrCreate('admin', 'web'));
        foreach ([$this->site->code, $this->site->name, $this->customer->name] as $name) {
            $this->get(route('warehouses.index', ['search' => Str::lower($name)]))
                ->assertInertia(fn (Assert $page) => $page->component('Warehouses/Index')
                    ->has('record.data', 1)->where('record.data.0.customer_id', $this->customer->id)
                    ->where('record.data.0.id', $this->site->id)->missing('record.data.0.password'));
        }
        $this->get(route('customers.edit', $this->customer))
            ->assertInertia(fn (Assert $page) => $page->where('record.warehouses.0.customer_id', $this->customer->id)
                ->where('record.warehouses.0.customer', $this->customer->name)->missing('record.warehouses.0.password'));

        $this->site->delete();
        $this->get(route('warehouses.index', ['search' => $this->site->code]))
            ->assertInertia(fn (Assert $page) => $page->has('record.data', 0));
        $this->get(route('warehouses.index', ['search' => $this->site->code, 'filter' => 'trashed']))
            ->assertInertia(fn (Assert $page) => $page->has('record.data', 1)
                ->where('record.data.0.deleted', true)->where('query.filter', 'trashed'));
    }

    public function test_customer_site_create_and_update_share_input_rules_and_reset_changed_email_verification(): void
    {
        $url = route('warehouses.update', $this->site);
        $data = $this->site->only(['name', 'email', 'address', 'customer_id', 'code']);
        $this->post(route('warehouses.store'), [])->assertForbidden();
        $this->put($url, [])->assertForbidden();
        $this->staff->assignRole(Role::findOrCreate('admin', 'web'));
        $this->post(route('warehouses.store'), $data)->assertSessionHasErrors(['email', 'code', 'name']);
        $this->put($url, ['address' => ['bad'], 'focal_point' => str_repeat('x', 256)] + $data)
            ->assertSessionHasErrors(['address', 'focal_point']);
        $this->put($url, $data)->assertSessionHasNoErrors();
        $this->assertNotNull($this->site->refresh()->email_verified_at);

        $email = Str::uuid().'@example.test';
        $this->put($url, ['customer_id' => ['value' => $this->customer->id], 'email' => $email] + $data)
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame($email, $this->site->refresh()->email);
        $this->assertNull($this->site->email_verified_at);

        $other = Customer::create(['name' => 'Outro cliente '.Str::uuid()]);
        $this->put($url, ['customer_id' => $other->id] + $data)->assertSessionHasErrors('customer_id');
        $this->put(route('customers.changePrimaryWarehouse', $other), ['warehouse_id' => $this->site->id])->assertSessionHasErrors('warehouse_id');
        $this->assertSame($this->customer->id, $this->site->refresh()->customer_id);
        $other->delete();
        $this->post(route('warehouses.store'), ['customer_id' => $other->id] + $data)->assertSessionHasErrors('customer_id');
    }

    public function test_bulk_archiving_is_atomic_and_requires_a_deliberate_request_and_permission_for_primary_site_changes(): void
    {
        $archive = route('warehouses.destroy');
        $restore = route('warehouses.restore');
        $primary = Warehouse::create(['customer_id' => $this->customer->id, 'email' => Str::uuid().'@example.test']);
        $this->customer->update(['warehouse_id' => $primary->id]);
        $ids = ['recordIds' => [$this->site->id, $primary->id]];
        $this->delete($archive, $ids)->assertForbidden();
        $this->patch($restore, $ids)->assertForbidden();
        $this->staff->givePermissionTo(Permission::findOrCreate('delete_warehouses', 'web'));
        $this->get($archive.'?recordIds[]='.$this->site->id)->assertStatus(405);
        $this->get($restore.'?recordIds[]='.$this->site->id)->assertStatus(405);
        $this->delete($archive, $ids)->assertSessionHasErrors('recordIds');
        $this->assertNotSoftDeleted($this->site);
        $this->assertNotSoftDeleted($primary);

        $this->staff->givePermissionTo(Permission::findOrCreate('edit_customers', 'web'));
        $this->delete($archive, ['recordIds' => [$primary->id, $primary->id]])->assertSessionHasErrors('recordIds.0');
        $this->delete($archive, ['recordIds' => [$primary->id, 999999999]])->assertSessionHasErrors('recordIds');
        $this->assertSame($primary->id, $this->customer->refresh()->warehouse_id);
        $this->delete($archive, $ids)->assertSessionHasNoErrors()->assertRedirect();
        $this->assertNull($this->customer->refresh()->warehouse_id);
        $this->assertSoftDeleted($this->site);
        $this->assertSoftDeleted($primary);
        $this->put(route('customers.changePrimaryWarehouse', $this->customer), ['warehouse_id' => $primary->id])->assertSessionHasErrors('warehouse_id');
        $this->patch($restore, $ids)->assertForbidden();
        $this->staff->givePermissionTo(Permission::findOrCreate('restore_warehouses', 'web'));
        $this->patch($restore, $ids)->assertSessionHasNoErrors()->assertRedirect();
        $this->assertNotSoftDeleted($this->site);
        $this->assertNotSoftDeleted($primary);
        $this->assertNull($this->customer->refresh()->warehouse_id);
        $this->put(route('customers.changePrimaryWarehouse', $this->customer), ['warehouse_id' => $primary->id])->assertSessionHasNoErrors();
        $this->assertSame($primary->id, $this->customer->refresh()->warehouse_id);
    }
}
