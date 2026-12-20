<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A responsibility names its deputy and the people consulted and informed, not only
     * their roles, and the clause of ISO/IEC 17025 it answers to.
     */
    public function up(): void
    {
        Schema::table('responsibility_matrix_entries', function (Blueprint $table) {
            $table->string('clause', 20)->nullable();
            $table->foreignId('deputy_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->jsonb('consulted_user_ids')->nullable();
            $table->jsonb('informed_user_ids')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('responsibility_matrix_entries', function (Blueprint $table) {
            $table->dropConstrainedForeignId('deputy_user_id');
            $table->dropColumn(['clause', 'consulted_user_ids', 'informed_user_ids']);
        });
    }
};
