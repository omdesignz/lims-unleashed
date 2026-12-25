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
        Schema::table('equipment_controls', function (Blueprint $table): void {
            $table->foreignId('active_calibration_job_id')->nullable()->unique()->constrained('calibration_jobs')->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('equipment_controls', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('active_calibration_job_id');
        });
    }
};
