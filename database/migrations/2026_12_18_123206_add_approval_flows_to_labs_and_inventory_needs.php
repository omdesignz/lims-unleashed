<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * How many sign-offs a laboratory's non-conformities and procurement needs
     * take, and who reviewed a need when it takes two approvals. The defaults
     * keep each flow as it worked before.
     */
    public function up(): void
    {
        Schema::table('labs', function (Blueprint $table) {
            $table->unsignedTinyInteger('non_conformity_closure_steps')->default(3)->after('approval_levels');
            $table->unsignedTinyInteger('inventory_need_approvals')->default(1)->after('non_conformity_closure_steps');
        });

        Schema::table('inventory_needs', function (Blueprint $table) {
            $table->foreignId('reviewed_by_id')->nullable()->after('approved_by_id')->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable()->after('submitted_at');
            $table->text('review_notes')->nullable()->after('approval_notes');
        });
    }

    public function down(): void
    {
        Schema::table('inventory_needs', function (Blueprint $table) {
            $table->dropConstrainedForeignId('reviewed_by_id');
            $table->dropColumn(['reviewed_at', 'review_notes']);
        });

        Schema::table('labs', function (Blueprint $table) {
            $table->dropColumn(['non_conformity_closure_steps', 'inventory_need_approvals']);
        });
    }
};
