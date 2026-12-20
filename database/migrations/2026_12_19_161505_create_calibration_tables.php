<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The calibration service of a laboratory (ISO/IEC 17025:2017, 6.5, 7.6 and 7.8.4).
     *
     * A procedure says how an instrument is calibrated and how its uncertainty is built; a
     * standard keeps every certificate it was given, because that is what makes a result
     * traceable; a job is one instrument going through the laboratory; a certificate is what
     * was issued, frozen as it was issued.
     */
    public function up(): void
    {
        Schema::create('calibration_procedures', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lab_id')->constrained('labs')->cascadeOnDelete();
            $table->string('code', 40);
            $table->string('title', 200);
            $table->unsignedInteger('revision')->default(1);
            $table->string('discipline', 30);
            $table->string('model', 20);
            $table->string('unit', 20);
            $table->string('method_reference')->nullable();
            $table->text('description')->nullable();
            $table->jsonb('configuration');
            $table->string('status', 20)->default('draft');
            $table->foreignId('approved_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('created_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['lab_id', 'code']);
            $table->index(['lab_id', 'status']);
        });

        Schema::create('calibration_standards', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lab_id')->constrained('labs')->cascadeOnDelete();
            $table->foreignId('inventory_item_id')->nullable()->constrained('i_items')->nullOnDelete();
            $table->string('code', 60);
            $table->string('name', 200);
            $table->string('discipline', 30);
            $table->string('kind', 20);
            $table->string('unit', 20);
            $table->string('manufacturer', 120)->nullable();
            $table->string('model', 120)->nullable();
            $table->string('serial_number', 120)->nullable();
            $table->string('status', 20)->default('active');
            $table->string('status_reason')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['lab_id', 'code']);
            $table->index(['lab_id', 'status']);
        });

        Schema::create('calibration_standard_certificates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('calibration_standard_id')->constrained('calibration_standards')->cascadeOnDelete();
            $table->string('number', 120);
            $table->string('issuer', 200);
            $table->string('accreditation', 120)->nullable();
            $table->date('calibrated_at');
            $table->date('due_at');
            $table->decimal('coverage_factor', 6, 3)->default(2);
            $table->decimal('drift', 20, 10)->nullable();
            $table->jsonb('values');
            $table->text('notes')->nullable();
            $table->foreignId('created_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['calibration_standard_id', 'number']);
            $table->index(['calibration_standard_id', 'calibrated_at']);
        });

        Schema::create('calibration_instruments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lab_id')->constrained('labs')->cascadeOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $table->foreignId('inventory_item_id')->nullable()->constrained('i_items')->nullOnDelete();
            $table->foreignId('calibration_procedure_id')->nullable()->constrained('calibration_procedures')->nullOnDelete();
            $table->string('code', 30);
            $table->string('name', 200);
            $table->string('discipline', 30);
            $table->string('manufacturer', 120)->nullable();
            $table->string('model', 120)->nullable();
            $table->string('serial_number', 120)->nullable();
            $table->string('customer_tag', 120)->nullable();
            $table->string('location', 200)->nullable();
            $table->string('unit', 20);
            $table->decimal('range_min', 20, 10)->nullable();
            $table->decimal('range_max', 20, 10)->nullable();
            $table->decimal('resolution', 20, 10)->nullable();
            $table->string('accuracy_class', 60)->nullable();
            $table->jsonb('tolerance')->nullable();
            $table->unsignedSmallInteger('interval_months')->nullable();
            $table->string('status', 20)->default('active');
            $table->text('notes')->nullable();
            $table->foreignId('created_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['lab_id', 'code']);
            $table->index(['lab_id', 'customer_id']);
        });

        Schema::create('calibration_jobs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lab_id')->constrained('labs')->cascadeOnDelete();
            $table->string('number', 30);
            $table->foreignId('calibration_instrument_id')->constrained('calibration_instruments')->restrictOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $table->foreignId('calibration_procedure_id')->constrained('calibration_procedures')->restrictOnDelete();
            $table->string('status', 20)->default('received');
            $table->unsignedInteger('revision')->default(1);
            $table->date('received_at');
            $table->date('due_at')->nullable();
            $table->string('site', 20)->default('laboratory');
            $table->string('site_address')->nullable();
            $table->string('customer_reference', 120)->nullable();
            $table->text('condition_notes')->nullable();
            $table->boolean('conformity_requested')->default(true);
            $table->boolean('interval_agreed')->default(false);
            $table->jsonb('procedure_snapshot')->nullable();
            $table->jsonb('instrument_snapshot')->nullable();
            $table->jsonb('environment')->nullable();
            $table->jsonb('measurements')->nullable();
            $table->jsonb('results')->nullable();
            $table->boolean('adjusted')->default(false);
            $table->text('adjustment_notes')->nullable();
            $table->text('remarks')->nullable();
            $table->text('deviation_notes')->nullable();
            $table->date('calibrated_at')->nullable();
            $table->foreignId('technician_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('measured_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('submitted_at')->nullable();
            $table->text('review_notes')->nullable();
            $table->text('amendment_reason')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->string('delivered_to')->nullable();
            $table->text('cancel_reason')->nullable();
            $table->foreignId('created_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['lab_id', 'number']);
            $table->index(['lab_id', 'status', 'due_at']);
        });

        // Which certificate of which standard each job relied on: what makes it possible to find
        // every result affected when a standard turns out to be wrong.
        Schema::create('calibration_job_standards', function (Blueprint $table) {
            $table->foreignId('calibration_job_id')->constrained('calibration_jobs')->cascadeOnDelete();
            $table->foreignId('calibration_standard_certificate_id')->constrained('calibration_standard_certificates')->restrictOnDelete();

            $table->primary(['calibration_job_id', 'calibration_standard_certificate_id'], 'calibration_job_standards_primary');
        });

        Schema::create('calibration_certificates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lab_id')->constrained('labs')->cascadeOnDelete();
            $table->foreignId('calibration_job_id')->constrained('calibration_jobs')->restrictOnDelete();
            $table->foreignId('replaces_id')->nullable()->constrained('calibration_certificates')->restrictOnDelete();
            $table->string('number', 40);
            $table->unsignedSmallInteger('version')->default(0);
            $table->string('status', 20)->default('issued');
            $table->jsonb('payload');
            $table->char('content_hash', 64);
            $table->string('verification_code', 40)->unique();
            $table->text('amendment_reason')->nullable();
            $table->timestamp('issued_at');
            $table->foreignId('issued_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('voided_at')->nullable();
            $table->text('void_reason')->nullable();
            $table->timestamps();

            $table->unique(['lab_id', 'number']);
            $table->index(['calibration_job_id', 'status']);
        });
    }

    public function down(): void
    {
        foreach (['calibration_certificates', 'calibration_job_standards', 'calibration_jobs', 'calibration_instruments', 'calibration_standard_certificates', 'calibration_standards', 'calibration_procedures'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
