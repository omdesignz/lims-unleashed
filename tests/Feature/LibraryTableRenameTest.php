<?php

namespace Tests\Feature;

use App\Models\LibraryMedia;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class LibraryTableRenameTest extends TestCase
{
    use DatabaseTransactions;

    private const CREATED = '2023_12_28_192851_create_library_media_table';

    private const EXTENDED = '2026_06_05_105001_add_studio_asset_metadata_to_library_media_table';

    public function test_an_older_installation_keeps_its_files_under_the_new_name(): void
    {
        $file = LibraryMedia::query()->create(['name' => 'Manual', 'file_name' => 'manual.pdf', 'mime_type' => 'application/pdf', 'size' => 7]);
        Schema::rename('library_media', 'earlier_media');
        DB::statement('ALTER INDEX library_media_pkey RENAME TO earlier_media_pkey');
        DB::statement('ALTER SEQUENCE library_media_id_seq RENAME TO earlier_media_id_seq');
        DB::statement('ALTER TABLE earlier_media RENAME CONSTRAINT library_media_author_id_foreign TO earlier_media_author_id_foreign');
        foreach ([self::CREATED, self::EXTENDED] as $migration) {
            DB::table('migrations')->where('migration', $migration)->update(['migration' => str_replace('library_media', 'earlier_media', $migration)]);
        }

        $this->migration(self::CREATED)->up();
        $this->migration(self::EXTENDED)->up();

        $this->assertFalse(Schema::hasTable('earlier_media'));
        $this->assertSame('Manual', LibraryMedia::query()->findOrFail($file->id)->name);
        $this->assertGreaterThan($file->id, LibraryMedia::query()->create(['name' => 'Outro', 'file_name' => 'outro.pdf', 'mime_type' => 'application/pdf', 'size' => 7])->id);
        $this->assertSame(0, DB::table('migrations')->where('migration', 'like', '%earlier%')->count());
        $this->assertSame(0, (int) DB::scalar("select count(*) from pg_class where relname like 'earlier\\_media%' and relnamespace = current_schema()::regnamespace"));
        $this->assertSame(0, (int) DB::scalar("select count(*) from pg_constraint where conname like 'earlier\\_media%' and connamespace = current_schema()::regnamespace"));
    }

    public function test_undoing_only_the_rename_never_drops_the_files(): void
    {
        $file = LibraryMedia::query()->create(['name' => 'Manual', 'file_name' => 'manual.pdf', 'mime_type' => 'application/pdf', 'size' => 7]);

        $this->migration(self::EXTENDED)->down();
        $this->migration(self::CREATED)->down();
        $this->migration(self::CREATED)->up();
        $this->migration(self::EXTENDED)->up();

        $this->assertModelExists($file);
        $this->assertTrue(Schema::hasColumns('library_media', ['studio_asset_kind', 'studio_asset_source', 'disk']));
    }

    private function migration(string $name): Migration
    {
        return require database_path("migrations/{$name}.php");
    }
}
