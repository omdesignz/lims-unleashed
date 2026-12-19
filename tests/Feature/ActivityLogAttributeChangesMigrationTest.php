<?php

namespace Tests\Feature;

use App\Models\ISOActivityLog;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ActivityLogAttributeChangesMigrationTest extends TestCase
{
    use DatabaseTransactions;

    private const MIGRATION = 'migrations/2026_12_19_071037_move_activity_log_changes_to_attribute_changes.php';

    /** @var array<string, array<mixed>|null> */
    private const ENTRIES = [
        'model update' => ['attributes' => ['status' => 'VALID'], 'old' => ['status' => 'DRAFT']],
        'model creation' => ['attributes' => ['name' => 'Amostra']],
        'model deletion' => ['old' => ['centre_line' => 4.2]],
        'approval chain' => ['flow' => 'results', 'old' => ['approval_levels' => 3], 'attributes' => ['approval_levels' => 2]],
        'staff qualifications' => ['lab_id' => 7, 'target_user_id' => 9, 'old' => [['id' => 1]], 'new' => [['id' => 2]]],
        'custom data' => ['reason' => 'Revisão anual', 'lab_id' => 7],
        'no properties' => null,
        'list' => ['first', 'second'],
    ];

    public function test_before_and_after_values_move_to_attribute_changes_and_everything_else_stays(): void
    {
        $migration = require database_path(self::MIGRATION);
        $migration->down();
        $this->createArchiveAsSystemActivityDid();
        $ids = $this->insertEntries('activity_log');
        $archived = $this->insertEntries('activity_log_archive');

        $migration->up();

        foreach (['activity_log' => $ids, 'activity_log_archive' => $archived] as $table => $entries) {
            $this->assertEntry($table, $entries['model update'], [], ['attributes' => ['status' => 'VALID'], 'old' => ['status' => 'DRAFT']]);
            $this->assertEntry($table, $entries['model creation'], [], ['attributes' => ['name' => 'Amostra']]);
            $this->assertEntry($table, $entries['model deletion'], [], ['old' => ['centre_line' => 4.2]]);
            $this->assertEntry($table, $entries['approval chain'], ['flow' => 'results'], ['old' => ['approval_levels' => 3], 'attributes' => ['approval_levels' => 2]]);
            $this->assertEntry($table, $entries['staff qualifications'], self::ENTRIES['staff qualifications'], null);
            $this->assertEntry($table, $entries['custom data'], self::ENTRIES['custom data'], null);
            $this->assertEntry($table, $entries['no properties'], null, null);
            $this->assertEntry($table, $entries['list'], self::ENTRIES['list'], null);
        }

        $moved = ISOActivityLog::withoutGlobalScopes()->findOrFail($ids['approval chain']);
        $this->assertSame(['approval_levels' => 2], $moved->attribute_changes->get('attributes'));
        $this->assertSame('results', $moved->properties->get('flow'));
    }

    public function test_rolling_back_puts_every_value_back_in_properties(): void
    {
        $migration = require database_path(self::MIGRATION);
        $migration->down();
        $ids = $this->insertEntries('activity_log');
        $migration->up();

        $migration->down();

        try {
            $this->assertFalse(Schema::hasColumn('activity_log', 'attribute_changes'));
            foreach (self::ENTRIES as $name => $properties) {
                $stored = json_decode((string) DB::table('activity_log')->where('id', $ids[$name])->value('properties'), true);
                $this->assertSame($this->canonical($properties), $this->canonical($stored), $name);
            }
        } finally {
            $migration->up();
        }
        $this->assertTrue(Schema::hasColumn('activity_log', 'attribute_changes'));
    }

    public function test_entries_the_app_writes_follow_the_same_split(): void
    {
        foreach (self::ENTRIES as $name => $properties) {
            if (! is_array($properties) || array_is_list($properties)) {
                continue;
            }
            $split = ISOActivityLog::splitChanges($properties);
            $moves = in_array($name, ['model update', 'model creation', 'model deletion', 'approval chain'], true);

            $this->assertSame($moves ? array_diff_key($properties, array_flip(ISOActivityLog::CHANGE_KEYS)) : $properties, $split['properties'], $name);
            $this->assertSame($moves ? array_intersect_key($properties, array_flip(ISOActivityLog::CHANGE_KEYS)) : [], $split['changes'], $name);
        }

        $logged = ISOActivityLog::withAuditValues(activity('migration_split')->event('updated'), self::ENTRIES['approval chain'])->log('split');
        $stored = ISOActivityLog::withoutGlobalScopes()->findOrFail($logged->id);
        $this->assertSame(['flow' => 'results'], $stored->properties->all());
        $this->assertSame(['old' => ['approval_levels' => 3], 'attributes' => ['approval_levels' => 2]], $stored->attribute_changes->all());
        $this->assertTrue(ISOActivityLog::matchesRecord($stored, ['log_name' => 'migration_split', 'subject_id' => null, 'causer_id' => 0, 'properties' => self::ENTRIES['approval chain']]));

        $plain = ISOActivityLog::withAuditValues(activity('migration_split')->event('updated'), self::ENTRIES['custom data'])->log('plain');
        $this->assertSame([], ISOActivityLog::withoutGlobalScopes()->findOrFail($plain->id)->attribute_changes->all());
    }

    /** The archive as SystemActivityController created it before Activitylog 5. */
    private function createArchiveAsSystemActivityDid(): void
    {
        if (Schema::hasTable('activity_log_archive')) {
            return;
        }
        Schema::create('activity_log_archive', function (Blueprint $table) {
            $table->id();
            $table->string('log_name')->nullable();
            $table->text('description');
            $table->string('subject_type')->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->string('causer_type')->nullable();
            $table->unsignedBigInteger('causer_id')->nullable();
            $table->json('properties')->nullable();
            $table->string('batch_uuid')->nullable();
            $table->string('event')->nullable();
            $table->timestamps();
        });
    }

    /** @return array<string, int> */
    private function insertEntries(string $table): array
    {
        return collect(self::ENTRIES)->map(fn (?array $properties, string $name): int => DB::table($table)->insertGetId([
            'log_name' => 'migration_test', 'description' => $name, 'event' => 'updated',
            'properties' => $properties === null ? null : json_encode($properties),
            'created_at' => now(), 'updated_at' => now(),
        ]))->all();
    }

    /**
     * @param  array<mixed>|null  $properties
     * @param  array<mixed>|null  $changes
     */
    private function assertEntry(string $table, int $id, ?array $properties, ?array $changes): void
    {
        $row = DB::table($table)->where('id', $id)->first(['properties', 'attribute_changes']);
        $this->assertSame($properties, $row->properties === null ? null : json_decode($row->properties, true), "$table #$id properties");
        $this->assertSame($changes, $row->attribute_changes === null ? null : json_decode($row->attribute_changes, true), "$table #$id attribute_changes");
    }

    /**
     * @param  array<mixed>|null  $values
     * @return array<mixed>|null
     */
    private function canonical(?array $values): ?array
    {
        if ($values === null) {
            return null;
        }
        foreach ($values as &$value) {
            if (is_array($value)) {
                $value = $this->canonical($value);
            }
        }
        unset($value);
        if (! array_is_list($values)) {
            ksort($values);
        }

        return $values;
    }
}
