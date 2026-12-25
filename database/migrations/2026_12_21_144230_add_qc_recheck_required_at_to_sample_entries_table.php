<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sample_entries', function (Blueprint $table): void {
            $table->timestamp('qc_recheck_required_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('sample_entries', function (Blueprint $table): void {
            $table->dropColumn('qc_recheck_required_at');
        });
    }
};
