<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What the control material is known to be worth, so that the chart shows
     * the bias and the uncertainty as well as the precision, and how often a
     * control value is expected, so that a forgotten control is noticed.
     */
    public function up(): void
    {
        Schema::table('control_charts', function (Blueprint $table) {
            $table->decimal('reference_value', 20, 8)->nullable()->after('standard_deviation');
            $table->decimal('reference_uncertainty', 20, 8)->nullable()->after('reference_value');
            $table->unsignedSmallInteger('control_interval_days')->nullable()->after('reference_uncertainty');
        });
    }

    public function down(): void
    {
        Schema::table('control_charts', function (Blueprint $table) {
            $table->dropColumn(['reference_value', 'reference_uncertainty', 'control_interval_days']);
        });
    }
};
