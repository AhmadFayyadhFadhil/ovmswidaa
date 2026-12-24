<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Role;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

class RolePermissionSeeder extends Seeder
{
    public const PERMISSIONS = [
        // Dashboard
        'view-dashboard',

        // Permohonan
        'create-request', 'view-own-request', 'view-all-requests',
        'update-request', 'delete-request',
        'create-urgent-request', 'bypass-request-limit',

        // Persetujuan
        'approve-request', 'reject-request', 'approve-ga-final',

        // Operasional & Alokasi
        'create-assignment', 'update-assignment', 'delete-assignment', 'pool-trip',

        // Manajemen Kendaraan
        'view-vehicle', 'create-vehicle', 'update-vehicle', 'delete-vehicle',

        // Driver & Tugas
        'view-driver', 'manage-driver', 'execute-driver-trip',

        // Pemeriksaan Gerbang (Security)
        'scan-request', 'view-scan-history',

        // Riwayat & Laporan KM
        'view-operational-history', 'export-report',

        // Administrasi & Sistem
        'view-user', 'create-user', 'update-user', 'delete-user',
        'manage-roles', 'manage-settings', 'view-audit-log',
    ];

    public const ROLE_NAMES = [
        'Admin',
        'GA',
        'Approver',
        'Driver Coordinator',
        'Driver',
        'Security',
        'Employee',
    ];

    public static function defaultMatrix(): array
    {
        return [
            'Admin' => self::PERMISSIONS,
            'GA' => [
                'view-dashboard',
                'view-own-request', 'create-request', 'update-request',
                'view-all-requests', 'create-urgent-request', 'bypass-request-limit',
                'approve-request', 'reject-request', 'approve-ga-final',
                'create-assignment', 'update-assignment', 'delete-assignment', 'pool-trip',
                'view-vehicle', 'create-vehicle', 'update-vehicle', 'delete-vehicle',
                'view-driver', 'manage-driver',
                'scan-request', 'view-scan-history',
                'view-operational-history', 'export-report',
                'view-user', 'create-user', 'update-user',
                'manage-settings', 'view-audit-log',
            ],
            'Driver Coordinator' => [
                'view-dashboard',
                'view-own-request', 'create-request',
                'view-all-requests', 'bypass-request-limit',
                'create-assignment', 'update-assignment', 'pool-trip',
                'view-vehicle', 'create-vehicle', 'update-vehicle', 'delete-vehicle',
                'view-driver', 'manage-driver', 'execute-driver-trip',
                'view-operational-history', 'export-report',
            ],
            'Approver' => [
                'view-dashboard',
                'view-own-request', 'create-request',
                'view-all-requests', 'bypass-request-limit',
                'approve-request', 'reject-request',
                'view-vehicle', 'view-audit-log',
            ],
            'Driver' => [
                'view-dashboard',
                'view-own-request', 'create-request', 'bypass-request-limit',
                'view-vehicle', 'execute-driver-trip',
            ],
            'Security' => [
                'view-dashboard',
                'view-own-request', 'create-request', 'bypass-request-limit',
                'view-all-requests',
                'scan-request', 'view-scan-history',
            ],
            'Employee' => [
                'view-dashboard',
                'view-own-request', 'create-request',
                'view-vehicle',
            ],
        ];
    }

    public function run(): void
    {
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        foreach (['web', 'sanctum'] as $guard) {
            foreach (self::PERMISSIONS as $permission) {
                Permission::firstOrCreate([
                    'name'       => $permission,
                    'guard_name' => $guard,
                ]);
            }

            foreach (self::ROLE_NAMES as $roleName) {
                Role::firstOrCreate([
                    'name'       => $roleName,
                    'guard_name' => $guard,
                ]);
            }
        }

        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $matrix = self::defaultMatrix();

        foreach (['web', 'sanctum'] as $guard) {
            $allPerms = Permission::where('guard_name', $guard)->get();

            foreach ($matrix as $roleName => $permNames) {
                $role = Role::where('name', $roleName)->where('guard_name', $guard)->first();
                if ($role) {
                    $role->syncPermissions($allPerms->whereIn('name', $permNames));
                }
            }
        }

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
    }
}
