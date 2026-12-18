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
        Schema::table('environmental_conditions', function (Blueprint $table) {
            $table->softDeletes();
            $table->index(['lab_id', 'deleted_at', 'recorded_at'], 'environmental_lab_register');
            $table->string('status')->default('pending')->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::table('environmental_conditions')->whereNotNull('deleted_at')->exists()) {
            throw new RuntimeException('Archived environmental readings must remain archived.');
        }

        Schema::table('environmental_conditions', function (Blueprint $table) {
            $table->dropIndex('environmental_lab_register');
            $table->dropSoftDeletes();
            $table->string('status')->default('within_limits')->change();
        });
    }
};
