<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Keys that hold before and after values in an entry written the way Activitylog's model events write them. */
    private const CHANGE_KEYS = ['attributes', 'old'];

    /**
     * Activitylog 5 keeps before and after values in attribute_changes and only the other data in properties.
     * Existing entries move the same way: `attributes` and `old` leave properties, unless `old` is paired with
     * `new`, the app's own shape for a list of earlier records, which stays where it is. Nothing is dropped:
     * batch_uuid stays, and every value an entry held is still held by one of the two columns.
     */
    public function up(): void
    {
        foreach ($this->tables() as $table) {
            Schema::table($table, function (Blueprint $table) {
                $table->json('attribute_changes')->nullable()->after('causer_id');
            });

            DB::table($table)->select(['id', 'properties'])->orderBy('id')->chunkById(500, function ($rows) use ($table): void {
                foreach ($rows as $row) {
                    $properties = $this->decode($row->properties);
                    if ($properties === null || ! $this->holdsChanges($properties)) {
                        continue;
                    }

                    $changes = array_intersect_key($properties, array_flip(self::CHANGE_KEYS));
                    $remaining = array_diff_key($properties, array_flip(self::CHANGE_KEYS));
                    DB::table($table)->where('id', $row->id)->update([
                        'attribute_changes' => $this->encode($changes),
                        'properties' => $this->encode($remaining),
                    ]);
                }
            });
        }
    }

    public function down(): void
    {
        foreach ($this->tables() as $table) {
            DB::table($table)->select(['id', 'properties', 'attribute_changes'])->whereNotNull('attribute_changes')
                ->orderBy('id')->chunkById(500, function ($rows) use ($table): void {
                    foreach ($rows as $row) {
                        $changes = $this->decode($row->attribute_changes) ?? [];
                        DB::table($table)->where('id', $row->id)->update([
                            'properties' => $this->encode([...($this->decode($row->properties) ?? []), ...$changes]),
                        ]);
                    }
                });

            Schema::table($table, function (Blueprint $table) {
                $table->dropColumn('attribute_changes');
            });
        }
    }

    /**
     * The activity log, and the archive System Activity creates when someone first archives old entries.
     *
     * @return list<string>
     */
    private function tables(): array
    {
        return array_values(array_filter(['activity_log', 'activity_log_archive'], fn (string $table): bool => Schema::hasTable($table)));
    }

    /** @param  array<string, mixed>  $properties */
    private function holdsChanges(array $properties): bool
    {
        return array_key_exists('attributes', $properties)
            || (array_key_exists('old', $properties) && ! array_key_exists('new', $properties));
    }

    /** @return array<string, mixed>|null */
    private function decode(?string $json): ?array
    {
        $value = $json === null ? null : json_decode($json, true);

        return is_array($value) && ($value === [] || ! array_is_list($value)) ? $value : null;
    }

    /**
     * Encoded as Eloquent's collection cast encodes them, so a moved entry reads exactly like one Activitylog wrote.
     *
     * @param  array<string, mixed>  $value
     */
    private function encode(array $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR);
    }
};
