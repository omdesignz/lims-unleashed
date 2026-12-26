<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\CustomerRequest;
use App\Models\CustomerRequestCategory;
use App\Models\FAQ;
use App\Models\FAQCategory;
use App\Models\PortalServiceInvitation;
use App\Models\Profile;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class PortalCustomerServicesTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
    }

    private function portalWarehouse(): Warehouse
    {
        $customer = Customer::query()->create(['name' => 'Portal customer '.Str::uuid()]);

        return Warehouse::query()->create([
            'name' => 'Portal site '.Str::uuid(),
            'customer_id' => $customer->id,
            'email' => 'portal.'.Str::uuid().'@lims-unleashed.test',
            'email_verified_at' => now(),
        ]);
    }

    private function serviceInvitation(Warehouse $warehouse): string
    {
        return PortalServiceInvitation::factory()->create(['warehouse_id' => $warehouse->id, 'customer_id' => $warehouse->customer_id])->token;
    }

    public function test_portal_session_renewal_stays_bound_to_its_own_customer_site(): void
    {
        config(['session.lifetime' => 17]);
        $site = $this->portalWarehouse();
        $this->actingAs($site, 'portal');
        foreach (['portal.home', 'portal.requests.index'] as $route) {
            $this->get(route($route))->assertOk()->assertInertia(fn (Assert $page) => $page
                ->where('auth.session_lifetime', 1020)->where('auth.user.id', $site->id)
                ->where('auth.user.name', $site->name)->where('auth.user.customer', $site->customer->name)
                ->missing('auth.user.links')->missing('auth.user.data'));
        }
        $this->postJson(route('portal.session.renew'), ['account_id' => $site->id + 1, 'lab_id' => null])->assertConflict();
        $this->postJson(route('portal.session.renew'), ['account_id' => $site->id, 'lab_id' => 1])->assertConflict();
        $this->postJson(route('portal.session.renew'), ['account_id' => $site->id, 'lab_id' => null])->assertNoContent();
        $this->assertAuthenticatedAs($site, 'portal');
    }

    private function portalCategory(string $name): CustomerRequestCategory
    {
        return CustomerRequestCategory::query()->firstOrCreate(
            ['name' => $name],
            ['description' => $name.' criado pelos testes do portal']
        );
    }

    private function analysisProfile(): Profile
    {
        return Profile::query()->firstOrCreate(
            ['name' => 'Perfil Portal Smoke'],
            [
                'code' => 'PRT-'.Str::upper(Str::random(6)),
                'description' => 'Perfil criado para smoke tests do portal',
                'price' => 0,
                'category_id' => null,
            ]
        );
    }

    public function test_request_counts_reconcile_with_filtered_rows_and_never_mix_another_account(): void
    {
        $site = $this->portalWarehouse();
        $peer = $this->portalWarehouse();
        foreach ([
            [$site, 'pending', false, 'analysis_request'],
            [$site, 'in_progress', false, 'collection_request'],
            [$site, '', true, 'general_support'],
            [$site, '', false, 'analysis_request'],
            [$site, 'cancelled', false, 'general_support'],
            [$peer, 'pending', false, 'analysis_request'],
        ] as [$warehouse, $status, $answered, $type]) {
            CustomerRequest::create([
                'customer_id' => $warehouse->customer_id, 'warehouse_id' => $warehouse->id, 'request_type' => $type,
                'title' => $status === 'pending' ? '100% revisado' : '100 notas', 'answered' => $answered, 'status' => $status,
            ]);
        }
        $this->actingAs($site, 'portal')->get(route('portal.home', ['search' => 'unrelated']))
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('stats.open_requests', 3)->where('stats.analysis_requests', 2)
            ->where('stats.collection_requests', 1)->where('charts.request_status.series', [2, 1, 1, 1])
            ->where('charts.request_trend.series.0.data', [0, 0, 0, 0, 0, 0, 2])
            ->where('charts.request_trend.series.1.data', [0, 0, 0, 0, 0, 0, 1])
            ->where('charts.request_trend.series.2.data', [0, 0, 0, 0, 0, 0, 2])
            ->has('recentRequests.data', 5));
        $this->get(route('portal.profile'))->assertInertia(fn (Assert $page) => $page
            ->where('requestStats.total', 5)->where('requestStats.open', 3)->where('requestStats.completed', 1));
        $this->get(route('portal.requests.index', ['status_filter' => 'open']))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('record.meta.total', 3));
        foreach (['pending' => 2, 'in_progress' => 1, 'completed' => 1, 'cancelled' => 1] as $status => $count) {
            $this->get(route('portal.requests.index', ['status_filter' => $status]))->assertOk()
                ->assertInertia(fn (Assert $page) => $page->where('record.meta.total', $count)->where('record.data.0.status', $status));
        }
        $this->get(route('portal.requests.index', ['search' => '100% REVI']))->assertInertia(fn (Assert $page) => $page
            ->where('record.meta.total', 1)->where('record.data.0.title', '100% revisado'));
        $this->get(route('portal.requests.index', ['search' => '100%']))->assertInertia(fn (Assert $page) => $page->where('record.meta.total', 1));
        $this->get(route('portal.requests.index', ['search' => ['invalid']]))->assertSessionHasErrors('search');
    }

    public function test_request_badges_count_matches_across_every_page_and_respect_the_search(): void
    {
        $site = $this->portalWarehouse();
        foreach (range(1, 10) as $index) {
            CustomerRequest::create([
                'customer_id' => $site->customer_id, 'warehouse_id' => $site->id,
                'title' => $index === 1 ? 'Alpha' : 'Bravo', 'status' => $index <= 8 ? 'pending' : 'completed',
            ]);
        }

        $this->actingAs($site, 'portal')->get(route('portal.requests.index', ['page' => 2]))
            ->assertInertia(fn (Assert $page) => $page->has('record.data', 4)
                ->where('record.meta.total', 10)->where('status_counts.pending', 8)->where('status_counts.completed', 2));
        $this->get(route('portal.requests.index', ['search' => 'bravo']))
            ->assertInertia(fn (Assert $page) => $page->has('record.data', 6)
                ->where('record.meta.total', 9)->where('status_counts.pending', 7)->where('status_counts.completed', 2));
    }

    public function test_portal_pages_load_for_authenticated_customer(): void
    {
        $warehouse = $this->portalWarehouse();

        $dashboard = $this->actingAs($warehouse, 'portal')->get(route('portal.home'));
        $dashboard->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('ClientPortal/Dashboard')
                ->has('charts.request_trend.categories', 7)
                ->has('charts.request_trend.series', 3)
                ->where('charts.request_status.labels.0', 'Pendente')
                ->where('charts.asset_visibility.labels.0', 'Certificados')
            );
        $this->assertCount(7, array_unique(data_get($dashboard->viewData('page'), 'props.charts.request_trend.categories')));
        $this->assertNotNull($warehouse->fresh()->last_activity_at);

        $this->actingAs($warehouse, 'portal')
            ->get(route('portal.requests.index'))
            ->assertOk();

        $this->actingAs($warehouse, 'portal')
            ->get(route('portal.services'))
            ->assertOk();

        $this->actingAs($warehouse, 'portal')
            ->get(route('portal.profile'))
            ->assertOk();

        $this->actingAs($warehouse, 'portal')
            ->get(route('portal.security'))
            ->assertOk();

        $this->actingAs($warehouse, 'portal')
            ->get(route('portal.collections'))
            ->assertOk();

        $this->actingAs($warehouse, 'portal')
            ->get(route('portal.invoices'))
            ->assertOk();

        $this->actingAs($warehouse, 'portal')
            ->get(route('portal.receipts'))
            ->assertOk();

        $this->actingAs($warehouse, 'portal')
            ->get(route('portal.contractguides'))
            ->assertOk();

        $this->actingAs($warehouse, 'portal')
            ->get(route('portal.creditnotes'))
            ->assertOk();

        $this->actingAs($warehouse, 'portal')
            ->get(route('portal.quotes'))
            ->assertOk();

        $this->actingAs($warehouse, 'portal')
            ->get(route('portal.qualitycertificates'))
            ->assertOk();

        $this->actingAs($warehouse, 'portal')
            ->get(route('portal.faqs'))
            ->assertOk();
    }

    public function test_each_service_opens_the_matching_form_without_filtering_the_history(): void
    {
        $this->actingAs($this->portalWarehouse(), 'portal');
        $catalogue = $this->get(route('portal.services'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('ClientPortal/Services/Index')->has('services', 7))
            ->viewData('page')['props']['services'];
        $this->assertCount(7, array_unique(array_column($catalogue, 'type')));
        foreach ($catalogue as $service) {
            $this->get(route('portal.requests.index', ['service' => $service['type'], 'new' => 1]))
                ->assertOk()->assertInertia(fn (Assert $page) => $page
                ->component('ClientPortal/Requests/Index')
                ->where('prefill.request_type', $service['type'])
                ->where('prefill.title', $service['title'])
                ->where('prefill.open_form', true)
                ->missing('query.request_type'));
        }
        $this->get(route('portal.requests.index', ['request_type' => 'complaint', 'new' => 1, 'title' => 'Assunto personalizado']))
            ->assertInertia(fn (Assert $page) => $page->where('prefill.title', 'Assunto personalizado')
                ->where('prefill.request_type', 'complaint')->where('query.request_type', 'complaint'));
        $this->getJson(route('portal.requests.index', ['service' => 'unknown', 'new' => 1, 'title' => ['invalid']]))
            ->assertUnprocessable()->assertJsonValidationErrors(['service', 'title']);
    }

    public function test_the_request_form_offers_each_current_category_by_name(): void
    {
        $category = CustomerRequestCategory::query()->create(['name' => 'Água de consumo']);
        $archived = CustomerRequestCategory::query()->create(['name' => 'Antiga']);
        $archived->delete();
        $this->actingAs($this->portalWarehouse(), 'portal');

        $categories = $this->get(route('portal.requests.index', ['new' => 1]))->assertOk()->viewData('page')['props']['request_categories'];
        $this->assertTrue(array_is_list($categories));
        $this->assertContains(['id' => $category->id, 'name' => 'Água de consumo'], $categories);
        $this->assertNotContains($archived->id, array_column($categories, 'id'));
    }

    public function test_portal_profile_options_do_not_truncate_large_catalogues_or_include_archived_records(): void
    {
        $code = Str::upper(Str::random(5));
        Profile::query()->insert(array_map(fn (int $i): array => [
            'name' => "Perfil de formação {$code}-{$i}", 'code' => "{$code}-{$i}", 'price' => 0,
        ], range(1, 101)));
        $archived = $this->analysisProfile();
        $archived->delete();
        $catalogue = $this->actingAs($this->portalWarehouse(), 'portal')->get(route('portal.services'))->assertOk()->viewData('page');
        $options = collect($this->get(route('portal.requests.index'), [
            'X-Inertia' => 'true', 'X-Inertia-Version' => $catalogue['version'],
        ])->assertOk()->json('props.analysis_profiles'));
        $this->assertCount(101, $options->filter(fn (array $option): bool => str_contains($option['name'], $code)));
        $this->assertFalse($options->contains('id', $archived->id));
        $this->assertSame(['id', 'name', 'category_id'], array_keys($options->first()));
    }

    public function test_portal_login_ignores_staff_intended_url_and_redirects_to_portal_home(): void
    {
        $warehouse = $this->portalWarehouse();

        $warehouse->forceFill([
            'email' => 'portal-login-'.$warehouse->id.'@lims-unleashed.test',
            'password' => Hash::make('PortalPassword123!'),
            'email_verified_at' => now(),
        ])->save();

        $this->withSession(['url.intended' => route('dashboard')])
            ->post(route('portal.login.store'), [
                'email' => $warehouse->email,
                'password' => 'PortalPassword123!',
                'remember' => 'on',
            ])
            ->assertRedirect(route('portal.home'));

        $this->assertAuthenticatedAs($warehouse, 'portal');
        $this->assertGuest('web');
        $this->assertNotNull($warehouse->fresh()->last_login_at);
    }

    public function test_portal_security_page_loads_for_authenticated_customer(): void
    {
        $warehouse = $this->portalWarehouse();

        $warehouse->forceFill([
            'password' => Hash::make('PortalPassword123!'),
            'email_verified_at' => now(),
        ])->save();

        DB::table('passkeys')->insert([
            'authenticatable_type' => Warehouse::class,
            'authenticatable_id' => $warehouse->getKey(),
            'name' => 'Touch ID do cliente',
            'credential_id' => 'portal-security-test-'.$warehouse->getKey(),
            'data' => json_encode(['id' => 'portal-security-test-'.$warehouse->getKey()]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($warehouse, 'portal')
            ->get(route('portal.security'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('ClientPortal/Security')
                ->has('warehouse.data')
                ->has('passkeys')
                ->where('passkeys.0.name', 'Touch ID do cliente')
                ->where('security.has_password', true)
                ->where('security.email_verified', true)
                ->where('security.two_factor_enabled', false)
                ->where('security.passkey_count', 1)
            );
    }

    public function test_portal_customer_can_update_their_password(): void
    {
        $warehouse = $this->portalWarehouse();

        $warehouse->forceFill([
            'password' => Hash::make('OldPortalPassword123!'),
            'email_verified_at' => now(),
        ])->save();

        $this->actingAs($warehouse, 'portal')
            ->put(route('portal.user-password.update'), [
                'current_password' => 'OldPortalPassword123!',
                'password' => 'NewPortalPassword123!',
                'password_confirmation' => 'NewPortalPassword123!',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertTrue(Hash::check('NewPortalPassword123!', $warehouse->fresh()->password));
    }

    public function test_portal_customer_can_terminate_other_browser_sessions(): void
    {
        $warehouse = $this->portalWarehouse();

        $warehouse->forceFill([
            'password' => Hash::make('PortalPassword123!'),
            'email_verified_at' => now(),
        ])->save();

        $this->actingAs($warehouse, 'portal')
            ->delete(route('portal.other-browser-sessions.destroy'), [
                'password' => 'PortalPassword123!',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', 'portal-other-browser-sessions-terminated');
    }

    public function test_portal_customer_can_submit_analysis_request(): void
    {
        $warehouse = $this->portalWarehouse();
        $category = $this->portalCategory('Análises');
        $profile = $this->analysisProfile();
        $title = 'Portal Analysis '.Str::upper(Str::random(6));

        $this->actingAs($warehouse, 'portal')
            ->post(route('portal.request.store'), [
                'invitation' => $this->serviceInvitation($warehouse),
                'request_type' => 'analysis_request',
                'title' => $title,
                'description' => 'Solicitamos análise microbiológica e físico-química desta amostra.',
                'email' => $warehouse->email,
                'contact' => $warehouse->primary_phone ?: '900000001',
                'priority' => 'high',
                'preferred_date' => now()->addDay()->toDateString(),
                'category_id' => $category->id,
                'details' => [
                    'sample_name' => 'Amostra Portal',
                    'matrix' => 'Água potável',
                    'requested_profiles' => [$profile->id],
                    'collection_required' => true,
                ],
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $request = CustomerRequest::query()
            ->where('title', $title)
            ->latest('id')
            ->first();

        $this->assertNotNull($request, 'Expected the portal analysis request to be created.');
        $this->assertSame('analysis_request', $request->request_type);
        $this->assertSame('pending', $request->portal_status);
        $this->assertNotNull($request->reference);
        $this->assertSame([$profile->id], $request->extra_data['requested_profiles']);
    }

    public function test_portal_customer_can_submit_batch_analysis_request(): void
    {
        $warehouse = $this->portalWarehouse();
        $category = $this->portalCategory('Análises em lote');
        $profile = $this->analysisProfile();
        $title = 'Portal Batch Analysis '.Str::upper(Str::random(6));

        $this->actingAs($warehouse, 'portal')
            ->post(route('portal.request.store'), [
                'invitation' => $this->serviceInvitation($warehouse),
                'request_type' => 'analysis_request',
                'title' => $title,
                'description' => 'Pedido em lote para validação técnica com múltiplas amostras do mesmo cliente.',
                'email' => $warehouse->email,
                'contact' => $warehouse->primary_phone ?: '900000101',
                'priority' => 'normal',
                'preferred_date' => now()->addDays(2)->toDateString(),
                'category_id' => $category->id,
                'details' => [
                    'requested_profiles' => [$profile->id],
                    'collection_required' => false,
                    'samples' => [
                        [
                            'sample_name' => 'Água torre 01',
                            'product_name' => 'Água industrial',
                            'matrix' => 'Água',
                            'lot' => 'AT-001',
                            'packaging' => 'Frasco estéril',
                            'quantity' => '2 L',
                            'notes' => 'Colheita da linha norte',
                        ],
                        [
                            'sample_name' => 'Água torre 02',
                            'product_name' => 'Água industrial',
                            'matrix' => 'Água',
                            'lot' => 'AT-002',
                            'packaging' => 'Frasco estéril',
                            'quantity' => '2 L',
                            'notes' => 'Colheita da linha sul',
                        ],
                    ],
                ],
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $request = CustomerRequest::query()
            ->where('title', $title)
            ->latest('id')
            ->first();

        $this->assertNotNull($request, 'Expected the portal batch analysis request to be created.');
        $this->assertSame('analysis_request', $request->request_type);
        $this->assertSame(2, $request->extra_data['sample_count']);
        $this->assertCount(2, $request->extra_data['samples']);
        $this->assertSame('Água torre 01', $request->extra_data['samples'][0]['sample_name']);
        $this->assertSame([$profile->id], $request->extra_data['requested_profiles']);
    }

    public function test_portal_customer_can_submit_collection_request(): void
    {
        $warehouse = $this->portalWarehouse();
        $category = $this->portalCategory('Colheitas');
        $title = 'Portal Collection '.Str::upper(Str::random(6));

        $this->actingAs($warehouse, 'portal')
            ->post(route('portal.request.store'), [
                'invitation' => $this->serviceInvitation($warehouse),
                'request_type' => 'collection_request',
                'title' => $title,
                'description' => 'Necessitamos de recolha no armazém principal na próxima janela disponível.',
                'email' => $warehouse->email,
                'contact' => $warehouse->primary_phone ?: '900000002',
                'priority' => 'normal',
                'preferred_date' => now()->addDays(2)->toDateString(),
                'category_id' => $category->id,
                'details' => [
                    'collection_location' => 'Armazém central',
                    'collection_address' => 'Rua Principal, Zona Industrial',
                    'collection_contact_name' => 'Operador Portal',
                    'collection_contact_phone' => '900000003',
                    'preferred_time_window' => '08:00 - 11:00',
                    'items' => [
                        ['name' => 'Amostra de leite', 'quantity' => 2, 'lot' => 'L-001'],
                        ['name' => 'Amostra de iogurte', 'quantity' => 1, 'lot' => 'L-002'],
                    ],
                ],
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $request = CustomerRequest::query()
            ->where('title', $title)
            ->latest('id')
            ->first();

        $this->assertNotNull($request, 'Expected the portal collection request to be created.');
        $this->assertSame('collection_request', $request->request_type);
        $this->assertCount(2, $request->extra_data['items']);
        $this->assertSame('Armazém central', $request->extra_data['collection_location']);
    }

    public function test_portal_customer_export_and_duplicate_protection_work(): void
    {
        $warehouse = $this->portalWarehouse();
        $category = $this->portalCategory('Suporte Geral');
        $title = 'Portal Duplicate Guard '.Str::upper(Str::random(6));

        $payload = [
            'invitation' => $this->serviceInvitation($warehouse),
            'request_type' => 'general_support',
            'title' => $title,
            'description' => 'Precisamos de acompanhamento operacional para um pedido existente.',
            'email' => $warehouse->email,
            'contact' => $warehouse->primary_phone ?: '900000004',
            'priority' => 'normal',
            'preferred_date' => now()->addDay()->toDateString(),
            'category_id' => $category->id,
            'details' => [
                'document_reference' => 'DOC-123',
            ],
        ];

        $this->actingAs($warehouse, 'portal')
            ->post(route('portal.request.store'), $payload)
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->actingAs($warehouse, 'portal')
            ->post(route('portal.request.store'), $payload)
            ->assertRedirect()
            ->assertSessionHasErrors('invitation');

        $this->assertSame(
            1,
            CustomerRequest::query()->where('title', $title)->count(),
            'Expected duplicate portal request submissions to be blocked.'
        );

        $response = $this->actingAs($warehouse, 'portal')
            ->get(route('portal.request.export'));

        $response->assertOk();
        $this->assertStringContainsString('text/csv', (string) $response->headers->get('content-type'));
        $csv = $response->streamedContent();
        $this->assertStringContainsString('Referência,Assunto,Tipo,Estado', $csv);
        $this->assertStringContainsString($title, $csv);
        $this->assertStringContainsString('Pendente', $csv);
    }

    public function test_language_can_be_swapped_from_the_portal_session(): void
    {
        $warehouse = $this->portalWarehouse();

        $response = $this->actingAs($warehouse, 'portal')
            ->post(route('language.store'), [
                'language' => 'en',
            ]);

        $response->assertRedirect();
        $response->assertSessionHas('language', 'en');
    }

    public function test_portal_faqs_support_category_filter(): void
    {
        $warehouse = $this->portalWarehouse();

        $this->actingAs($warehouse, 'portal')
            ->get(route('portal.faqs', [
                'category' => 999999,
            ]))
            ->assertOk();
    }

    public function test_portal_faqs_keep_categories_between_searches_and_only_expose_public_content(): void
    {
        $first = FAQCategory::query()->create(['name' => 'Certificados '.Str::uuid()]);
        $second = FAQCategory::query()->create(['name' => 'Recibos '.Str::uuid()]);
        $question = FAQ::query()->create(['category_id' => $first->id, 'description' => 'Como consultar 100% dos certificados?']);
        $question->answers()->create(['description' => 'Abra os documentos da conta.', 'extra_data' => ['internal' => true]]);
        $question->answers()->create(['description' => '   ']);
        $question->answers()->create(['description' => 'Resposta retirada'])->delete();
        foreach ([' ', null, 'Como consultar 1000 certificados?'] as $text) {
            FAQ::query()->create(['category_id' => $first->id, 'description' => $text]);
        }
        FAQ::query()->create(['category_id' => $first->id, 'description' => 'Como consultar 100% dos antigos?'])->delete();
        FAQ::query()->create(['category_id' => $second->id, 'description' => 'Como consultar 100% dos recibos?']);

        $this->actingAs($this->portalWarehouse(), 'portal')
            ->get(route('portal.faqs', ['category' => $first->id, 'search' => 'CONSULTAR 100%', 'filter' => 'trashed']))
            ->assertOk()->assertInertia(fn (Assert $page) => $page->component('ClientPortal/FAQs/Index')
            ->where('record.meta.total', 1)
            ->where('record.data.0.id', $question->id)
            ->where('record.data.0.category.name', $first->name)
            ->missing('record.data.0.links')->missing('record.data.0.extra_data')
            ->has('record.data.0.answers', 1)
            ->where('record.data.0.answers.0.description', 'Abra os documentos da conta.')
            ->missing('record.data.0.answers.0.extra_data')
            ->where('categories', fn ($items): bool => collect($items)->pluck('value')->contains($second->id))
            ->missing('query.filter'));

        $this->get(route('portal.faqs', ['category' => $first->id, 'filter' => 'trashed']))
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('record.meta.total', 2));
        $this->getJson(route('portal.faqs', ['search' => ['invalid'], 'category' => 'bad']))
            ->assertUnprocessable()->assertJsonValidationErrors(['search', 'category']);
    }
}
