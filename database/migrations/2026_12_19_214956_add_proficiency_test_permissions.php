<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/** The proficiency screens have always asked for these permissions, but nothing created them: only administrators could get in. */
return new class extends Migration
{
    private const PERMISSIONS = [
        'view_proficiency_tests' => 'Ver ensaios de proficiência',
        'add_proficiency_tests' => 'Criar ensaios de proficiência',
        'edit_proficiency_tests' => 'Editar ensaios de proficiência',
        'delete_proficiency_tests' => 'Arquivar ensaios de proficiência',
        'restore_proficiency_tests' => 'Repor ensaios de proficiência',
    ];

    public function up(): void
    {
        $now = now();
        foreach (self::PERMISSIONS as $name => $label) {
            DB::table('permissions')->insertOrIgnore([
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
