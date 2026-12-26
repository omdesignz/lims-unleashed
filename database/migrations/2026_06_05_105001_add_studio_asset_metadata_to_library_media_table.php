<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // Recorded under the table's earlier name by installations that already have these columns.
        DB::table('migrations')->where('migration', 'like', '2026\_06\_05\_105001\_add\_studio\_asset\_metadata\_to\_%\_table')
            ->where('migration', '<>', pathinfo(__FILE__, PATHINFO_FILENAME))->delete();
        if (Schema::hasColumn('library_media', 'studio_asset_kind')) {
            return;
        }

        Schema::table('library_media', function (Blueprint $table) {
            $table->string('studio_asset_kind')->nullable()->after('author_id');
            $table->string('studio_asset_source')->nullable()->after('studio_asset_kind');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasColumn('library_media', 'disk')) {
            return;
        }

        Schema::table('library_media', function (Blueprint $table) {
            $table->dropColumn(['studio_asset_kind', 'studio_asset_source']);
        });
    }
};
