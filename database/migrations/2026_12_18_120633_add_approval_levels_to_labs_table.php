<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * How many signed approvals a laboratory requires before a test report is
     * issued: 3 (verification, approval, authorisation) keeps the existing
     * behaviour; 2 drops the verification step.
     */
    public function up(): void
    {
        Schema::table('labs', function (Blueprint $table) {
            $table->unsignedTinyInteger('approval_levels')->default(3)->after('technical_head_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('labs', function (Blueprint $table) {
            $table->dropColumn('approval_levels');
        });
    }
};
