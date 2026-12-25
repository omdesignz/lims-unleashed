<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('quality_risks', function (Blueprint $table): void {
            $table->unsignedTinyInteger('likelihood')->nullable()->change();
            $table->unsignedTinyInteger('impact')->nullable()->change();
            $table->text('criterion')->nullable();
            $table->foreignId('reviewer_id')->nullable()->constrained('users')->nullOnDelete();
            $table->date('verify_on')->nullable();
            $table->string('outcome', 20)->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->string('checked_sources', 64)->nullable();
            $table->unsignedInteger('workflow_revision')->default(0);
            $table->jsonb('events')->nullable();
            $table->unique(['id', 'lab_id']);
            $table->index(['lab_id', 'status', 'verify_on'], 'quality_risk_follow_up');
        });
        DB::statement('ALTER TABLE quality_risks ADD CONSTRAINT quality_risk_rating_pair CHECK ((likelihood IS NULL) = (impact IS NULL))');

        Schema::create('quality_risk_measures', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('lab_id');
            $table->foreignId('risk_id');
            $table->foreign(['risk_id', 'lab_id'], 'measure_risk_lab')->references(['id', 'lab_id'])->on('quality_risks')->cascadeOnDelete();
            $table->text('description');
            $table->foreignId('owner_id')->nullable()->constrained('users')->nullOnDelete();
            $table->date('due_on');
            $table->timestamp('completed_at')->nullable();
            $table->foreignId('completed_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['lab_id', 'risk_id', 'completed_at'], 'quality_risk_plan');
            $table->index(['lab_id', 'owner_id', 'due_on'], 'quality_risk_assignment');
        });

        Schema::create('quality_risk_links', function (Blueprint $table): void {
            $table->foreignId('lab_id');
            $table->foreignId('risk_id');
            $table->foreign(['risk_id', 'lab_id'], 'link_risk_lab')->references(['id', 'lab_id'])->on('quality_risks')->cascadeOnDelete();
            $table->string('source_type', 30);
            $table->unsignedBigInteger('source_id');
            $table->boolean('await_resolution')->default(false);
            $table->primary(['risk_id', 'source_type', 'source_id']);
            $table->index(['lab_id', 'source_type', 'source_id'], 'quality_risk_origin');
        });
    }

    public function down(): void
    {
        if (DB::table('quality_risks')->whereNull('likelihood')->exists()) {
            throw new RuntimeException('Existem registos sem avaliação. A versão anterior requer uma avaliação para cada registo.');
        }
        Schema::dropIfExists('quality_risk_links');
        Schema::dropIfExists('quality_risk_measures');
        DB::statement('ALTER TABLE quality_risks DROP CONSTRAINT quality_risk_rating_pair');
        Schema::table('quality_risks', function (Blueprint $table): void {
            $table->dropIndex('quality_risk_follow_up');
            $table->dropUnique(['id', 'lab_id']);
            $table->dropConstrainedForeignId('reviewer_id');
            $table->dropColumn(['criterion', 'verify_on', 'outcome', 'verified_at', 'checked_sources', 'workflow_revision', 'events']);
            $table->unsignedTinyInteger('likelihood')->change();
            $table->unsignedTinyInteger('impact')->change();
        });
    }
};
