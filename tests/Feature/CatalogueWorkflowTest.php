<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\FAQ;
use App\Models\FAQCategory;
use App\Models\Formula;
use App\Models\Role;
use App\Models\TransportCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Every controlled catalogue answers the same way: a record can be created, found whatever
 * the case it is typed in, changed, offered in pickers, archived out of them and restored.
 */
class CatalogueWorkflowTest extends TestCase
{
    use DatabaseTransactions;

    /** @return array<string, array{string, string, string, ?string, array<string, mixed>}> */
    public static function catalogues(): array
    {
        // prefix => [route parameter, the field that identifies the record, picker, extra fields]
        $catalogues = [
            'analysiscategories' => ['category', 'name', 'getAnalysisCategory', ['department_id' => 'department']],
            'collectioncollaborations' => ['collaboration', 'name', 'getCollectionCollaboration'],
            'collectionendresults' => ['endresult', 'name', 'getCollectionEndResult'],
            'collectionreasons' => ['reason', 'name', 'getCollectionReason', ['department_id' => 'department']],
            'contactcategories' => ['category', 'name', null],
            'countries' => ['country', 'name', 'getCountry', ['phone_code' => '+244']],
            'currencies' => ['currency', 'name', 'getCurrency', ['symbol' => 'Kz', 'thousand_separator' => '.', 'decimal_separator' => ',', 'swap_currency_symbol' => true]],
            'customercategories' => ['category', 'name', 'getCustomerCategory'],
            'customerrequestcategories' => ['category', 'name', 'getCustomerRequestCategory'],
            'departments' => ['department', 'name', 'getDepartment', ['email' => 'email', 'supervisor_id' => 'user']],
            'discountcategories' => ['category', 'name', null, ['symbol' => '%']],
            'equipmentcategories' => ['parent', 'name', 'getEquipmentCategory'],
            'faqanswers' => ['answer', 'description', 'getFAQAnswer', ['faq_id' => 'faq']],
            'faqcategories' => ['category', 'name', 'getFAQCategory'],
            'faqs' => ['faq', 'description', 'getFAQ', ['category_id' => 'faqCategory']],
            'ilocations' => ['ilocation', 'name', 'getInventoryItemLocation', ['address' => 'Sala 2', 'department_id' => 'department']],
            'invoicecategories' => ['category', 'code', 'getInvoiceCategory'],
            'itemcategories' => ['parent', 'name', 'getItemCategory', ['inventory_type' => 'material']],
            'itemstatuses' => ['status', 'name', 'getItemStatus'],
            'itransactiontypes' => ['type', 'name', 'getInventoryTransactionType'],
            'itypes' => ['itype', 'name', 'getInventoryItemType'],
            'iunits' => ['iunit', 'code', 'getInventoryUnit'],
            'nwps' => ['nwp', 'code', 'getNwp'],
            'occurrencecategories' => ['category', 'name', 'getOccurrenceCategory'],
            'occurrenceorigins' => ['category', 'name', 'getOccurrenceOrigin'],
            'occurrencestatuses' => ['status', 'name', 'getOccurrenceStatus'],
            'packagingcategories' => ['category', 'name', 'getPackagingCategory'],
            'paymentcategories' => ['category', 'name', 'getPaymentCategory'],
            'phytosanitary_products' => ['product', 'name', 'getPhytosanitaryProduct'],
            'protocols' => ['protocol', 'code', 'getProtocol'],
            'resultcategories' => ['category', 'name', 'getResultCategory'],
            'standards' => ['standard', 'code', 'getStandard'],
            'taxexemptions' => ['taxexemption', 'code', 'getExemption', ['reason' => 'Isento', 'law' => 'CIVA art. 12']],
            'taxtypes' => ['taxtype', 'name', 'getTaxType', ['percent' => 14, 'compound_tax' => false, 'collective_tax' => false]],
            'temperatures' => ['temperature', 'name', 'getTemperature'],
            'transportcategories' => ['category', 'name', 'getTransportCategory'],
            'units' => ['unit', 'code', 'getUnit'],
            'variables' => ['variableVariable', 'name', 'getVariable', ['value' => 12.5, 'formula_id' => 'formula']],
            'vehicles' => ['vehicle', 'number_plate', 'getVehicle', ['category_id' => 'transport', 'department_id' => 'department']],
        ];

        return collect($catalogues)->map(fn (array $row, string $prefix): array => [$prefix, $row[0], $row[1], $row[2], $row[3] ?? []])->all();
    }

    /** @param array<string, mixed> $extra */
    #[DataProvider('catalogues')]
    public function test_a_catalogue_record_is_created_found_changed_archived_and_restored(string $prefix, string $parameter, string $key, ?string $picker, array $extra): void
    {
        $this->actingAs($this->administrator());
        $mark = 'Zeta'.Str::upper(Str::random(8));
        $payload = [
            'name' => $mark, 'code' => $mark, 'number_plate' => $mark, 'description' => "Descrição {$mark}",
            ...collect($extra)->map(fn (mixed $value): mixed => $this->related($value, $mark))->all(),
        ];
        $payload['description'] = $key === 'description' ? $mark : $payload['description'];

        $this->from(route("{$prefix}.index"))->post(route("{$prefix}.store"), $payload)->assertRedirect()->assertSessionHasNoErrors();
        $record = $this->listed($prefix, Str::lower($mark));
        $this->assertNotNull($record, 'A search in lower case must find the new record.');
        $this->assertNull($this->listed($prefix, "{$mark}-nada"), 'A search must leave out what does not match.');

        $this->assertLessThan(400, $this->get(route("{$prefix}.edit", [$parameter => $record['id']]))->getStatusCode(), 'Its address must open the record or its list.');

        $changed = $mark.'B';
        $this->from(route("{$prefix}.index"))
            ->put(route("{$prefix}.update", [$parameter => $record['id']]), [...$payload, $key => $changed])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame($record['id'], $this->listed($prefix, $changed)['id'] ?? null);
        $this->assertOffered(true, $prefix, $picker, $changed, $record['id']);

        $this->get(route("{$prefix}.destroy", ['recordIds' => [$record['id']]]))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNull($this->listed($prefix, $changed));
        $this->assertOffered(false, $prefix, $picker, $changed, $record['id']);
        $this->assertTrue($this->listed($prefix, $changed, 'trashed')['deleted'] ?? null, 'The archive filter must show it.');

        $this->get(route("{$prefix}.restore", ['recordIds' => [$record['id']]]))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame($record['id'], $this->listed($prefix, $changed)['id'] ?? null);
        $this->assertOffered(true, $prefix, $picker, $changed, $record['id']);
    }

    /** @return array<string, mixed>|null */
    private function listed(string $prefix, string $search, ?string $filter = null): ?array
    {
        $page = $this->get(route("{$prefix}.index", array_filter(['search' => $search, 'filter' => $filter])))->assertOk()->viewData('page');

        return data_get($page, 'props.record.data.0');
    }

    private function assertOffered(bool $expected, string $prefix, ?string $picker, string $search, int $id): void
    {
        if ($picker === null) {
            return;
        }

        $options = $this->getJson(route("{$prefix}.{$picker}", ['q' => Str::lower($search)]))->assertOk()->json();
        $ids = collect($options['data'] ?? $options)->map(fn (array $option): mixed => $option['id'] ?? $option['value'] ?? null);

        $this->assertSame($expected, $ids->contains($id), $expected ? 'The picker must offer it.' : 'The picker must not offer an archived record.');
    }

    private function related(mixed $value, string $mark): mixed
    {
        $record = match ($value) {
            'email' => Str::lower($mark).'@example.test',
            'user' => User::factory()->create(),
            'department' => Department::factory()->create(),
            'faqCategory' => FAQCategory::query()->create(['name' => "Tema {$mark}"]),
            'faq' => FAQ::query()->create(['description' => "Pergunta {$mark}", 'category_id' => FAQCategory::query()->create(['name' => "Tema {$mark}"])->id]),
            'transport' => TransportCategory::query()->create(['name' => "Transporte {$mark}"]),
            'formula' => Formula::query()->create(['name' => "Fórmula {$mark}", 'expression' => 'a']),
            default => $value,
        };

        return is_object($record) ? ['value' => $record->id, 'label' => $record->name ?? $record->description] : $record;
    }

    private function administrator(): User
    {
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole(Role::findOrCreate('admin', 'web'));

        return $admin;
    }
}
