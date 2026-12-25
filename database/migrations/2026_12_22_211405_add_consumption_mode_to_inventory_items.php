<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('i_items', function (Blueprint $table): void {
            $table->string('consumption_mode', 16)->nullable();
        });
        DB::statement("ALTER TABLE i_items ADD CONSTRAINT inventory_consumption_mode CHECK (consumption_mode IN ('stock', 'consumable', 'reagent'))");
    }

    public function down(): void
    {
        if (DB::table('i_items')->whereNotNull('consumption_mode')->exists()) {
            throw new RuntimeException('Cannot remove explicit item classifications from retained inventory.');
        }
        Schema::table('i_items', function (Blueprint $table): void {
            $table->dropColumn('consumption_mode');
        });
    }
};
