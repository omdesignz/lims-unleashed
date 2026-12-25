<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_request_messages', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('customer_request_id')->constrained()->restrictOnDelete();
            $table->foreignId('staff_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('body');
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
            $table->index(['customer_request_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_request_messages');
    }
};
