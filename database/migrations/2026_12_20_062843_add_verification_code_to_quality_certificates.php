<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    /** The code printed on an authorised report. It cannot be guessed from the report's number. */
    public function up(): void
    {
        Schema::table('quality_certificates', function (Blueprint $table): void {
            $table->string('verification_code', 32)->nullable()->unique();
        });

        DB::table('quality_certificates')->whereNotNull('validated_at')->select('id')->chunkById(500, function ($certificates): void {
            foreach ($certificates as $certificate) {
                DB::table('quality_certificates')->where('id', $certificate->id)->update(['verification_code' => Str::lower(Str::random(32))]);
            }
        });
    }

    public function down(): void
    {
        Schema::table('quality_certificates', function (Blueprint $table): void {
            $table->dropColumn('verification_code');
        });
    }
};
