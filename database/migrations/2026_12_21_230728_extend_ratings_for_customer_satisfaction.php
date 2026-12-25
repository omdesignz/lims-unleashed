<?php

use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    private const PERMISSIONS = [
        'view_ratings' => 'Consultar a satisfação dos clientes',
        'add_ratings' => 'Convidar clientes a avaliar o serviço',
        'edit_ratings' => 'Acompanhar avaliações dos clientes',
    ];

    public function up(): void
    {
        Schema::table('ratings', function (Blueprint $table): void {
            $table->unsignedSmallInteger('score_total')->default(0);
            $table->unsignedSmallInteger('score_count')->default(0);
            $table->unsignedSmallInteger('lowest_score')->nullable();
            $table->boolean('reply_requested')->default(false);
            $table->string('follow_up_status', 24)->default('logged');
            $table->foreignId('owner_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->date('due_on')->nullable();
            $table->foreignId('complaint_id')->nullable()->unique()->constrained('complaints')->restrictOnDelete();
            $table->string('checked_complaint', 64)->nullable();
            $table->unsignedInteger('workflow_revision')->default(0);
            $table->jsonb('follow_up_events')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->index(['lab_id', 'channel', 'follow_up_status', 'due_on'], 'ratings_lab_work');
            $table->index(['lab_id', 'channel', 'created_at'], 'ratings_lab_period');
        });

        DB::table('ratings')->select('id', 'criteria', 'channel', 'created_at')->chunkById(250, function ($records): void {
            foreach ($records as $record) {
                $scores = array_filter((array) json_decode($record->criteria ?? '[]', true), fn (mixed $value): bool => is_int($value) && $value >= 1 && $value <= 5);
                if (! $scores) {
                    continue;
                }
                $low = $record->channel === 'portal' && min($scores) <= 2;
                DB::table('ratings')->where('id', $record->id)->update([
                    'score_total' => array_sum($scores), 'score_count' => count($scores), 'lowest_score' => min($scores),
                    'follow_up_status' => $low ? 'open' : 'logged',
                    'due_on' => $low ? CarbonImmutable::parse($record->created_at)->addDays(7)->toDateString() : null,
                ]);
            }
        });

        foreach (self::PERMISSIONS as $name => $label) {
            DB::table('permissions')->insertOrIgnore([
                'name' => $name, 'guard_name' => 'web', 'label' => $label,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        if (DB::table('ratings')->where('workflow_revision', '>', 0)->orWhere('reply_requested', true)->exists()) {
            throw new RuntimeException('Retain customer follow-up history before removing these columns.');
        }
        Schema::table('ratings', function (Blueprint $table): void {
            $table->dropIndex('ratings_lab_work');
            $table->dropIndex('ratings_lab_period');
            $table->dropConstrainedForeignId('owner_id');
            $table->dropConstrainedForeignId('complaint_id');
            $table->dropColumn(['score_total', 'score_count', 'lowest_score', 'reply_requested', 'follow_up_status',
                'due_on', 'checked_complaint', 'workflow_revision', 'follow_up_events', 'closed_at']);
        });
        foreach (self::PERMISSIONS as $name => $label) {
            DB::table('permissions')->where('name', $name)->where('guard_name', 'web')->where('label', $label)->delete();
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
