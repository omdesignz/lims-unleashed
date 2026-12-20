<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agent_requests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('lab_id')->constrained('labs')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            // The access may be ended later: what it did stays, with the name it had.
            $table->unsignedBigInteger('token_id')->index();
            $table->string('agent');
            $table->string('tool', 80);
            $table->boolean('writes')->default(false);
            $table->json('arguments')->nullable();
            $table->char('fingerprint', 64);
            $table->string('outcome', 20)->default('running');
            $table->string('message', 1000)->nullable();
            $table->nullableMorphs('record');
            $table->string('reference')->nullable();
            $table->string('ip', 45)->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->timestamps();

            $table->index(['lab_id', 'created_at']);
            $table->index(['token_id', 'fingerprint', 'created_at']);
        });

        // Apart from the history itself: several actions compare a history row with what they meant to write.
        Schema::create('agent_request_activities', function (Blueprint $table): void {
            $table->foreignId('activity_id')->primary()->constrained('activity_log')->cascadeOnDelete();
            $table->foreignId('agent_request_id')->constrained('agent_requests')->cascadeOnDelete();
            $table->index('agent_request_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_request_activities');
        Schema::dropIfExists('agent_requests');
    }
};
