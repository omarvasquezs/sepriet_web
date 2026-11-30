<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('roles') || !Schema::hasColumn('roles', 'permisos')) {
            return;
        }

        $colName = Schema::hasColumn('roles', 'role_name') ? 'role_name' : 'nom_rol';
        $roles = DB::table('roles')->get();

        foreach ($roles as $role) {
            $name = strtoupper(trim((string) ($role->{$colName} ?? '')));
            $permisos = json_decode($role->permisos ?? '[]', true);
            if (!is_array($permisos)) {
                $permisos = [];
            }

            $shouldHaveDiscount = ((int) $role->id === 1)
                || str_contains($name, 'ADMIN')
                || str_contains($name, 'SUPERVISOR');

            if ($shouldHaveDiscount) {
                if (!in_array('comprobantes_descuento', $permisos, true)) {
                    $permisos[] = 'comprobantes_descuento';
                }
            } else {
                $permisos = array_values(array_filter(
                    $permisos,
                    fn ($p) => $p !== 'comprobantes_descuento'
                ));
            }

            DB::table('roles')
                ->where('id', $role->id)
                ->update(['permisos' => json_encode($permisos)]);
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable('roles') || !Schema::hasColumn('roles', 'permisos')) {
            return;
        }

        $roles = DB::table('roles')->get();

        foreach ($roles as $role) {
            $permisos = json_decode($role->permisos ?? '[]', true);
            if (!is_array($permisos)) {
                continue;
            }

            $filtered = array_values(array_filter(
                $permisos,
                fn ($p) => $p !== 'comprobantes_descuento'
            ));

            DB::table('roles')
                ->where('id', $role->id)
                ->update(['permisos' => json_encode($filtered)]);
        }
    }
};
