<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Preserve intake of existing catalogue entries while new registrations require an explicit local decision. */
    public function up(): void
    {
        Schema::table('i_suppliers', function (Blueprint $table): void {
            $table->boolean('qualification_required')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('i_suppliers', function (Blueprint $table): void {
            $table->dropColumn('qualification_required');
        });
    }
};
