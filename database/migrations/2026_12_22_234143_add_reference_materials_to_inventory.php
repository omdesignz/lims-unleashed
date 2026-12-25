<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE i_items DROP CONSTRAINT inventory_consumption_mode,
            ADD CONSTRAINT inventory_consumption_mode CHECK (consumption_mode IN ('stock', 'consumable', 'reagent', 'reference'))");

        Schema::create('reference_material_certificates', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('lab_id');
            $table->foreignId('batch_id');
            $table->integer('version');
            $table->string('kind', 16);
            $table->string('number', 120);
            $table->string('producer', 200);
            $table->string('producer_lot', 120);
            $table->string('matrix', 200);
            $table->date('issued_on');
            $table->date('expires_on');
            $table->text('storage');
            $table->text('intended_use');
            $table->text('traceability');
            $table->jsonb('properties');
            $table->string('evidence_reference')->nullable();
            $table->jsonb('files')->nullable();
            $table->jsonb('chain_snapshot');
            $table->foreignId('created_by_id')->constrained('users')->restrictOnDelete();
            $table->string('decision', 16)->default('pending');
            $table->foreignId('reviewed_by_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('review_note')->nullable();
            $table->jsonb('checks')->nullable();
            $table->jsonb('withdrawal')->nullable();
            $table->timestamps();

            $table->unique(['id', 'lab_id'], 'material_version_lab');
            $table->unique(['batch_id', 'version'], 'material_batch_version');
            $table->foreign(['batch_id', 'lab_id'], 'material_receipt')->references(['id', 'lab_id'])->on('i_inventory_batches')->restrictOnDelete();
            $table->index(['lab_id', 'decision', 'expires_on'], 'material_review_queue');
        });
        DB::statement("CREATE UNIQUE INDEX material_active_version ON reference_material_certificates(batch_id)
            WHERE decision IN ('pending', 'approved')");
        DB::statement("ALTER TABLE reference_material_certificates ADD CONSTRAINT material_certificate_valid CHECK (
            version > 0 AND kind IN ('certified', 'reference') AND expires_on > issued_on AND jsonb_array_length(properties) > 0
            AND ((decision = 'pending' AND num_nonnulls(reviewed_at, reviewed_by_id, review_note, checks) = 0)
                OR (decision IN ('returned', 'approved', 'withdrawn') AND num_nonnulls(reviewed_at, reviewed_by_id, review_note) = 3
                    AND (decision = 'returned' OR checks IS NOT NULL)))
            AND (decision = 'withdrawn') = (withdrawal IS NOT NULL)
        )");

        Schema::table('i_inventory_batches', function (Blueprint $table): void {
            $table->boolean('is_reference_material')->default(false);
            $table->date('material_released_on')->nullable();
            $table->index(['lab_id', 'is_reference_material', 'expiry_date'], 'material_monitor');
        });
        foreach (['i_inventory_batches', 'reagent_consumption', 'calibration_trace_uses'] as $name) {
            Schema::table($name, function (Blueprint $table) use ($name): void {
                $table->foreignId('material_certificate_id')->nullable()->index();
                $table->foreign(['material_certificate_id', 'lab_id'], $name.'_material_version')
                    ->references(['id', 'lab_id'])->on('reference_material_certificates')->restrictOnDelete();
            });
        }
        DB::statement("ALTER TABLE i_inventory_batches ADD CONSTRAINT material_release_check CHECK (
            (NOT is_reference_material AND material_certificate_id IS NULL AND material_released_on IS NULL)
            OR (is_reference_material AND preparation_request_id IS NULL AND received_date IS NOT NULL
                AND (release_state <> 'released' OR (material_certificate_id IS NOT NULL AND material_released_on IS NOT NULL AND expiry_date IS NOT NULL)))
        )");
        $this->usageConstraint(true);
        Schema::table('calibration_trace_uses', function (Blueprint $table): void {
            $table->unique(['material_certificate_id', 'reference_id'], 'trace_material_reference');
        });
    }

    private function usageConstraint(bool $materials): void
    {
        $targets = $materials ? ', material_certificate_id' : '';
        $materialUse = $materials ? 'OR (material_certificate_id IS NOT NULL AND expiry_at_use IS NOT NULL AND num_nonnulls(preparation_batch_id, sample_entry_id) <= 1)' : '';
        $normal = $materials ? 'material_certificate_id IS NULL AND ' : '';
        DB::statement("ALTER TABLE reagent_consumption DROP CONSTRAINT reagent_usage_target,
            ADD CONSTRAINT reagent_usage_target CHECK (
                ({$normal}num_nonnulls(preparation_batch_id, sample_entry_id, expiry_at_use, batch_event_count) = 0) OR
                ((({$normal}num_nonnulls(preparation_batch_id, sample_entry_id) = 1) $materialUse)
                    AND batch_id IS NOT NULL AND batch_event_count IS NOT NULL AND batch_event_count >= 0
                    AND (sample_entry_id IS NULL OR expiry_at_use IS NOT NULL)
                    AND (preparation_batch_id IS NULL OR batch_id <> preparation_batch_id))
            )");
        DB::statement("ALTER TABLE calibration_trace_uses DROP CONSTRAINT calibration_trace_uses_check,
            ADD CONSTRAINT calibration_trace_uses_check CHECK (num_nonnulls(issued_id, task_id, sample_entry_id, batch_id$targets) = 1)");
    }

    public function down(): void
    {
        if (DB::table('reference_material_certificates')->exists() || DB::table('i_inventory_batches')->where('is_reference_material', true)->exists()
            || DB::table('i_items')->where('consumption_mode', 'reference')->exists()) {
            throw new RuntimeException('Cannot remove retained reference material records.');
        }
        $this->usageConstraint(false);
        DB::statement('ALTER TABLE i_inventory_batches DROP CONSTRAINT material_release_check');
        foreach (['calibration_trace_uses', 'reagent_consumption', 'i_inventory_batches'] as $name) {
            Schema::table($name, function (Blueprint $table) use ($name): void {
                $table->dropForeign($name.'_material_version');
                $table->dropColumn('material_certificate_id');
            });
        }
        Schema::table('i_inventory_batches', function (Blueprint $table): void {
            $table->dropColumn(['is_reference_material', 'material_released_on']);
        });
        Schema::drop('reference_material_certificates');
        DB::statement("ALTER TABLE i_items DROP CONSTRAINT inventory_consumption_mode,
            ADD CONSTRAINT inventory_consumption_mode CHECK (consumption_mode IN ('stock', 'consumable', 'reagent'))");
    }
};
