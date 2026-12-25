<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('permissions')->insertOrIgnore([
            'name' => 'manage_improvements', 'guard_name' => 'web', 'label' => 'Gerir a melhoria contínua',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        DB::table('permissions')->where('name', 'manage_improvements')->where('guard_name', 'web')
            ->where('label', 'Gerir a melhoria contínua')
            ->whereNotIn('id', DB::table('role_has_permissions')->select('permission_id'))
            ->whereNotIn('id', DB::table('model_has_permissions')->select('permission_id'))->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
