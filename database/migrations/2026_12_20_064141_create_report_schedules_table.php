<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('report_schedules', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('lab_id')->constrained('labs')->cascadeOnDelete();
            $table->foreignId('created_by_id')->constrained('users')->cascadeOnDelete();
            $table->string('report', 40);
            $table->foreignId('customer_id')->nullable()->constrained('customers')->cascadeOnDelete();
            $table->string('frequency', 20);
            $table->json('recipient_ids');
            $table->date('next_run_on');
            $table->timestamp('last_sent_at')->nullable();
            $table->string('last_problem', 500)->nullable();
            $table->timestamps();

            $table->index(['lab_id', 'report']);
            $table->index('next_run_on');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('report_schedules');
    }
};
