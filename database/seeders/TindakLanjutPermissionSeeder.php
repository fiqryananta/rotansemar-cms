<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/**
 * Memberi role Puskesmas izin melihat menu Tindak Lanjut.
 *
 * RoleSeeder sudah memuat izin ini untuk instalasi baru; seeder ini dipakai
 * untuk database yang sudah berjalan supaya penugasan permission lain di role
 * non-admin tidak ikut tertimpa (RoleSeeder memakai syncPermissions).
 */
class TindakLanjutPermissionSeeder extends Seeder
{
    public function run(): void
    {
        $permissions = [
            'tindak-lanjut.view',
        ];

        foreach ($permissions as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }

        // Nama role di database bisa 'Puskesmas' atau 'puskesmas', jadi dicari
        // tanpa peduli huruf besar/kecil.
        $puskesmasRole = Role::query()
            ->whereRaw('LOWER(name) = ?', ['puskesmas'])
            ->where('guard_name', 'web')
            ->first();

        if ($puskesmasRole) {
            $puskesmasRole->givePermissionTo($permissions);
        }
    }
}
