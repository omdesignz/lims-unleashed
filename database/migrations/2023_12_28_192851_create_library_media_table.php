<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $this->adoptEarlierTable();
        if (Schema::hasTable('library_media')) {
            return;
        }

        Schema::create('library_media', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('file_name');
            $table->string('mime_type');
            $table->integer('size');

            $table->foreignId('author_id')->nullable()->constrained('users');

            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // A later migration's column is still here, so only the new name is being undone: the files stay.
        if (Schema::hasColumn('library_media', 'disk')) {
            return;
        }

        Schema::dropIfExists('library_media');
    }

    /**
     * Installations that ran this migration under the table's earlier name keep the table and its files.
     */
    private function adoptEarlierTable(): void
    {
        $history = DB::table('migrations');
        $ran = (clone $history)->where('migration', 'like', '2023\_12\_28\_192851\_create\_%\_table')
            ->where('migration', '<>', pathinfo(__FILE__, PATHINFO_FILENAME))->value('migration');
        if ($ran === null) {
            return;
        }

        $earlier = Str::between($ran, '_create_', '_table');
        if (Schema::hasTable($earlier)) {
            Schema::rename($earlier, 'library_media');
            DB::statement("ALTER INDEX \"{$earlier}_pkey\" RENAME TO library_media_pkey");
            DB::statement("ALTER SEQUENCE \"{$earlier}_id_seq\" RENAME TO library_media_id_seq");
            DB::statement("ALTER TABLE library_media RENAME CONSTRAINT \"{$earlier}_author_id_foreign\" TO library_media_author_id_foreign");
        }
        $history->where('migration', $ran)->delete();
    }
};
