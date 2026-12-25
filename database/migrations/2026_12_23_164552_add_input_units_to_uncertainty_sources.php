<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('uncertainty_sources', function (Blueprint $table): void {
            $table->string('input_unit', 30)->nullable();
            $table->string('output_unit', 30)->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('uncertainty_sources')->whereNotNull('input_unit')->orWhereNotNull('output_unit')->exists()) {
            throw new RuntimeException('Cannot remove recorded uncertainty source units.');
        }
        Schema::table('uncertainty_sources', function (Blueprint $table): void {
            $table->dropColumn(['input_unit', 'output_unit']);
        });
    }
};
