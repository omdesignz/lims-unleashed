<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('environmental_conditions', function (Blueprint $table): void {
            $table->foreignId('follow_up_id')->nullable()->constrained('environmental_conditions')->restrictOnDelete();
            $table->index(['lab_id', 'follow_up_id'], 'environmental_confirmation_readings');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('environmental_conditions', function (Blueprint $table): void {
            $table->dropIndex('environmental_confirmation_readings');
            $table->dropConstrainedForeignId('follow_up_id');
        });
    }
};
