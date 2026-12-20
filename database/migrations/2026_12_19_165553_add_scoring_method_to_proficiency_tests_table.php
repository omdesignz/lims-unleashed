<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * How a round is scored (ISO 13528): z, z', zeta or En. The score itself
     * stays in `z_score`, as the rounds already recorded have it.
     */
    public function up(): void
    {
        Schema::table('proficiency_tests', function (Blueprint $table) {
            $table->string('scoring_method', 20)->default('z')->after('role');
        });
    }

    public function down(): void
    {
        Schema::table('proficiency_tests', function (Blueprint $table) {
            $table->dropColumn('scoring_method');
        });
    }
};
