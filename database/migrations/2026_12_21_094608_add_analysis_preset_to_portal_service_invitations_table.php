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
        Schema::table('portal_service_invitations', function (Blueprint $table) {
            $table->json('analysis_preset')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('portal_service_invitations', function (Blueprint $table) {
            $table->dropColumn('analysis_preset');
        });
    }
};
