<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    private const PERMISSIONS = [
        'manage_audits' => 'Gerir auditorias internas',
        'manage_risks' => 'Gerir riscos e oportunidades',
        'manage_quality_objectives' => 'Gerir objectivos da qualidade',
        'manage_method_validations' => 'Gerir a validação de métodos',
    ];

    public function up(): void
    {
        $now = now();
        foreach (self::PERMISSIONS as $name => $label) {
            DB::table('permissions')->insert([
                'name' => $name, 'guard_name' => 'web', 'label' => $label,
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        foreach (self::PERMISSIONS as $name => $label) {
            DB::table('permissions')->where('name', $name)->where('guard_name', 'web')->where('label', $label)->delete();
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
