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
        Schema::create('laboratory_guide_progress', function (Blueprint $table): void {
            $table->foreignId('membership_id')->primary()->constrained('lab_user')->cascadeOnDelete();
            $table->jsonb('progress');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('laboratory_guide_progress');
    }
};
