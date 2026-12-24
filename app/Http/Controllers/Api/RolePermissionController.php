<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class RolePermissionController extends Controller
{
    private const ROLE_META = [
        'Admin' => [
            'label' => 'Administrator',
            'description' => 'Akses penuh dan kontrol seluruh sistem (terkunci).',
            'icon' => 'admin_panel_settings',
        ],
        'GA' => [
            'label' => 'GA & HRD',
            'description' => 'Review final, permohonan urgent, armada & laporan.',
            'icon' => 'assignment_ind',
        ],
        'Driver Coordinator' => [
            'label' => 'Driver Coordinator',
            'description' => 'Alokasi armada, car pooling, kelola kendaraan & export KM.',
            'icon' => 'hub',
        ],
        'Approver' => [
            'label' => 'Approver (Kadep)',
            'description' => 'Persetujuan permohonan khusus departemen sendiri.',
            'icon' => 'gavel',
        ],
        'Driver' => [
            'label' => 'Driver',
            'description' => 'Eksekusi tugas menyetir, input KM & QR gerbang.',
            'icon' => 'directions_car',
        ],
        'Security' => [
            'label' => 'Security / Satpam',
            'description' => 'Scanner QR gerbang pabrik & riwayat keluar-masuk.',
            'icon' => 'security',
        ],
        'Employee' => [
            'label' => 'Employee',
            'description' => 'Pengajuan kendaraan dinas standar (aturan H-24 berlaku).',
            'icon' => 'work',
        ],
    ];

    private const ACTION_COLUMNS = [
        ['key' => 'VIEW',    'label' => 'LIHAT'],
        ['key' => 'CREATE',  'label' => 'BUAT'],
        ['key' => 'EDIT',    'label' => 'EDIT'],
        ['key' => 'DELETE',  'label' => 'HAPUS'],
        ['key' => 'APPROVE', 'label' => 'SETUJUI'],
        ['key' => 'MANAGE',  'label' => 'KELOLA'],
    ];

    private const MODULES = [
        [
            'key' => 'dashboard',
            'label' => 'Dashboard',
            'description' => 'Ringkasan metrik dan status operasional sesuai peran.',
            'icon' => 'dashboard',
            'submodules' => [
                [
                    'key' => 'dashboard_overview',
                    'label' => 'Ringkasan Dashboard',
                    'description' => 'Melihat kartu statistik dan jadwal terdekat.',
                    'actions' => ['VIEW' => 'view-dashboard'],
                ],
            ],
        ],
        [
            'key' => 'requests',
            'label' => 'Permohonan',
            'description' => 'Pengajuan kendaraan dinas, monitoring, urgent, dan batas H-24.',
            'icon' => 'description',
            'submodules' => [
                [
                    'key' => 'own_requests',
                    'label' => 'Pengajuan Saya',
                    'description' => 'Membuat, melihat, mengubah, dan membatalkan permohonan sendiri.',
                    'actions' => [
                        'VIEW'   => 'view-own-request',
                        'CREATE' => 'create-request',
                        'EDIT'   => 'update-request',
                        'DELETE' => 'delete-request',
                    ],
                ],
                [
                    'key' => 'all_requests',
                    'label' => 'Monitoring Semua Permohonan',
                    'description' => 'Melihat daftar permohonan lintas departemen.',
                    'actions' => ['VIEW' => 'view-all-requests'],
                ],
                [
                    'key' => 'urgent_request',
                    'label' => 'Permohonan Urgent (VIP)',
                    'description' => 'Membuat permohonan mendesak dengan bypass persetujuan Kadep.',
                    'actions' => ['CREATE' => 'create-urgent-request'],
                ],
                [
                    'key' => 'request_limits',
                    'label' => 'Bebas H-24 & Kuota Harian',
                    'description' => 'Mengajukan kendaraan di hari-H tanpa batas kuota 10/hari.',
                    'actions' => ['MANAGE' => 'bypass-request-limit'],
                ],
            ],
        ],
        [
            'key' => 'approvals',
            'label' => 'Persetujuan',
            'description' => 'Review berjenjang Kepala Departemen dan ACC final GA.',
            'icon' => 'fact_check',
            'submodules' => [
                [
                    'key' => 'dept_approval',
                    'label' => 'Persetujuan Departemen',
                    'description' => 'Menyetujui atau menolak permohonan (terbatas departemen sendiri).',
                    'actions' => [
                        'APPROVE' => 'approve-request',
                        'DELETE'  => 'reject-request',
                    ],
                ],
                [
                    'key' => 'ga_final_approval',
                    'label' => 'ACC Final GA & Terbit QR',
                    'description' => 'Menyetujui plotting armada final hingga QR Code gerbang terbit.',
                    'actions' => ['APPROVE' => 'approve-ga-final'],
                ],
            ],
        ],
        [
            'key' => 'operations',
            'label' => 'Operasional & Alokasi',
            'description' => 'Plotting driver & armada, Split Trip, serta Car Pooling.',
            'icon' => 'route',
            'submodules' => [
                [
                    'key' => 'fleet_assignment',
                    'label' => 'Alokasi Armada & Plotting Driver',
                    'description' => 'Menugaskan, memperbarui, atau membatalkan jadwal driver & mobil.',
                    'actions' => [
                        'CREATE' => 'create-assignment',
                        'EDIT'   => 'update-assignment',
                        'DELETE' => 'delete-assignment',
                    ],
                ],
                [
                    'key' => 'car_pooling',
                    'label' => 'Gabung Jadwal (Car Pooling)',
                    'description' => 'Menggabungkan beberapa permohonan searah ke 1 Master QR.',
                    'actions' => ['MANAGE' => 'pool-trip'],
                ],
            ],
        ],
        [
            'key' => 'vehicles',
            'label' => 'Manajemen Kendaraan',
            'description' => 'Master unit armada, koreksi odometer KM, foto, dan STNK.',
            'icon' => 'directions_car',
            'submodules' => [
                [
                    'key' => 'vehicle_master',
                    'label' => 'Data Unit & Koreksi KM',
                    'description' => 'Melihat, menambah, mengedit KM/data/STNK, atau menghapus unit.',
                    'actions' => [
                        'VIEW'   => 'view-vehicle',
                        'CREATE' => 'create-vehicle',
                        'EDIT'   => 'update-vehicle',
                        'DELETE' => 'delete-vehicle',
                    ],
                ],
            ],
        ],
        [
            'key' => 'drivers',
            'label' => 'Driver & Tugas',
            'description' => 'Ketersediaan driver, masa berlaku SIM, dan eksekusi perjalanan.',
            'icon' => 'badge',
            'submodules' => [
                [
                    'key' => 'driver_availability',
                    'label' => 'Ketersediaan & Status Driver',
                    'description' => 'Memantau dan mengatur status standby/dinas driver.',
                    'actions' => [
                        'VIEW'   => 'view-driver',
                        'MANAGE' => 'manage-driver',
                    ],
                ],
                [
                    'key' => 'driver_trip',
                    'label' => 'Eksekusi Trip & Input KM/QR',
                    'description' => 'Mengisi KM Awal, membuka QR gerbang, dan mengisi KM Akhir.',
                    'actions' => ['MANAGE' => 'execute-driver-trip'],
                ],
            ],
        ],
        [
            'key' => 'security',
            'label' => 'Pemeriksaan Gerbang',
            'description' => 'Verifikasi keluar/masuk kendaraan di pos Security.',
            'icon' => 'qr_code_scanner',
            'submodules' => [
                [
                    'key' => 'gate_scan',
                    'label' => 'Scanner QR & Konfirmasi Gate',
                    'description' => 'Scan QR Code driver dan mencatat check-out/check-in gerbang.',
                    'actions' => ['MANAGE' => 'scan-request'],
                ],
                [
                    'key' => 'scan_history',
                    'label' => 'Riwayat Scan Gerbang',
                    'description' => 'Melihat log foto dan jam keluar-masuk kendaraan.',
                    'actions' => ['VIEW' => 'view-scan-history'],
                ],
            ],
        ],
        [
            'key' => 'reports',
            'label' => 'Riwayat & Laporan',
            'description' => 'Arsip perjalanan operasional serta ekspor data KM.',
            'icon' => 'assessment',
            'submodules' => [
                [
                    'key' => 'operational_history',
                    'label' => 'Riwayat Operasional & KM',
                    'description' => 'Melihat seluruh riwayat perjalanan lengkap dengan KM awal/akhir.',
                    'actions' => ['VIEW' => 'view-operational-history'],
                ],
                [
                    'key' => 'export_km',
                    'label' => 'Export Excel / PDF KM',
                    'description' => 'Mengunduh laporan operasional dan odometer ke .xlsx / .pdf.',
                    'actions' => ['CREATE' => 'export-report'],
                ],
            ],
        ],
        [
            'key' => 'administration',
            'label' => 'Administrasi & Sistem',
            'description' => 'Pengelolaan pengguna, RBAC, konfigurasi sistem, dan log audit.',
            'icon' => 'settings',
            'submodules' => [
                [
                    'key' => 'user_management',
                    'label' => 'Manajemen Pengguna',
                    'description' => 'Melihat, membuat, mengubah, dan menghapus akun pengguna.',
                    'actions' => [
                        'VIEW'   => 'view-user',
                        'CREATE' => 'create-user',
                        'EDIT'   => 'update-user',
                        'DELETE' => 'delete-user',
                    ],
                ],
                [
                    'key' => 'role_management',
                    'label' => 'Peran & Hak Akses (RBAC)',
                    'description' => 'Mengonfigurasi matriks hak akses per peran.',
                    'actions' => ['MANAGE' => 'manage-roles'],
                ],
                [
                    'key' => 'system_settings',
                    'label' => 'Pengaturan Sistem',
                    'description' => 'Mengatur kuota harian, minimal H-24, logo, dan hero login.',
                    'actions' => ['MANAGE' => 'manage-settings'],
                ],
                [
                    'key' => 'audit_logs',
                    'label' => 'Log Audit',
                    'description' => 'Melihat rekam jejak perubahan data dan aktivitas penting.',
                    'actions' => ['VIEW' => 'view-audit-log'],
                ],
            ],
        ],
    ];

    private function canManageRoles(): bool
    {
        $user = Auth::user();
        return $user && (
            $user->hasRoleDirect(['Admin']) ||
            $user->hasPermissionDirect('manage-roles')
        );
    }

    public function matrix(): JsonResponse
    {
        if (!$this->canManageRoles()) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized'], 403);
        }

        // Count users per role across model_has_roles (deduplicated by model_id, case-insensitive)
        $userCountsRaw = DB::table('model_has_roles')
            ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
            ->where('model_has_roles.model_type', \App\Models\User::class)
            ->select(DB::raw('LOWER(roles.name) as role_key'), DB::raw('COUNT(DISTINCT model_has_roles.model_id) as total'))
            ->groupBy(DB::raw('LOWER(roles.name)'))
            ->pluck('total', 'role_key')
            ->all();

        $orderedNames = RolePermissionSeeder::ROLE_NAMES;
        $rolesFromDb = Role::where('guard_name', 'sanctum')
            ->with('permissions:id,name')
            ->get()
            ->keyBy(fn ($r) => strtolower($r->name));

        // Fallback to web guard if sanctum roles are absent in a fresh environment
        if ($rolesFromDb->isEmpty()) {
            $rolesFromDb = Role::where('guard_name', 'web')
                ->with('permissions:id,name')
                ->get()
                ->keyBy(fn ($r) => strtolower($r->name));
        }

        $roles = [];
        foreach ($orderedNames as $name) {
            $roleKey = strtolower($name);
            $role = $rolesFromDb->get($roleKey);
            if (!$role) {
                continue;
            }
            $meta = self::ROLE_META[$name] ?? [
                'label' => $name,
                'description' => 'Peran sistem OVMS.',
                'icon' => 'shield',
            ];

            $roles[] = [
                'id' => $role->id,
                'name' => $name,
                'label' => $meta['label'],
                'description' => $meta['description'],
                'icon' => $meta['icon'],
                'users_count' => (int) ($userCountsRaw[$roleKey] ?? 0),
                'is_locked' => $roleKey === 'admin',
                'permissions' => $role->permissions->pluck('name')->values()->all(),
            ];
        }

        return response()->json([
            'status' => 'success',
            'data' => [
                'roles' => $roles,
                'actions' => self::ACTION_COLUMNS,
                'modules' => self::MODULES,
            ],
        ], 200);
    }

    public function updatePermissions(Request $request, Role $role): JsonResponse
    {
        if (!$this->canManageRoles()) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized'], 403);
        }

        if (strtolower($role->name) === 'admin') {
            return response()->json([
                'status' => 'error',
                'message' => 'Hak akses peran Administrator dikunci penuh untuk mencegah lock-out sistem.',
            ], 422);
        }

        $validated = $request->validate([
            'permissions' => 'present|array',
            'permissions.*' => 'string',
        ], [
            'permissions.present' => 'Daftar hak akses wajib dikirim.',
            'permissions.array' => 'Format daftar hak akses tidak valid.',
        ]);

        $validPermissions = Permission::whereIn('name', $validated['permissions'])
            ->pluck('name')
            ->unique()
            ->values()
            ->all();

        $oldPermissions = $role->permissions()->pluck('name')->sort()->values()->all();

        DB::transaction(function () use ($role, $validPermissions) {
            app()[PermissionRegistrar::class]->forgetCachedPermissions();

            foreach (['web', 'sanctum'] as $guard) {
                $guardRole = Role::whereRaw('LOWER(name) = ?', [strtolower($role->name)])
                    ->where('guard_name', $guard)
                    ->first();

                if ($guardRole) {
                    $guardPerms = Permission::where('guard_name', $guard)
                        ->whereIn('name', $validPermissions)
                        ->get();
                    $guardRole->syncPermissions($guardPerms);
                }
            }

            app()[PermissionRegistrar::class]->forgetCachedPermissions();
        });

        $newPermissions = collect($validPermissions)->sort()->values()->all();
        $added = array_values(array_diff($newPermissions, $oldPermissions));
        $removed = array_values(array_diff($oldPermissions, $newPermissions));

        AuditLog::create([
            'user_id' => Auth::id(),
            'auditable_id' => $role->id,
            'auditable_type' => Role::class,
            'action' => "updated permissions for role {$role->name}",
            'old_values' => ['permissions' => $oldPermissions],
            'new_values' => [
                'permissions' => $newPermissions,
                'added' => $added,
                'removed' => $removed,
            ],
        ]);

        return response()->json([
            'status' => 'success',
            'message' => "Hak akses peran {$role->name} berhasil disimpan.",
            'data' => [
                'role_id' => $role->id,
                'role_name' => $role->name,
                'permissions' => $newPermissions,
                'added' => $added,
                'removed' => $removed,
            ],
        ], 200);
    }

    /**
     * Get per-user permission breakdown (from role vs direct override) ala CMMS.
     */
    public function userPermissions(\App\Models\User $user): JsonResponse
    {
        if (!$this->canManageRoles()) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized'], 403);
        }

        $user->loadMissing('department:id,name');
        $roleIds = $user->roles()->pluck('roles.id');
        $roleNames = $user->getRoleNames()->values()->all();
        $isAdmin = $user->hasRoleDirect(['Admin']);

        $rolePermissions = Permission::query()
            ->whereHas('roles', function ($q) use ($roleIds) {
                $q->whereIn('roles.id', $roleIds);
            })
            ->pluck('name')
            ->unique()
            ->sort()
            ->values()
            ->all();

        $directPermissions = $user->permissions()
            ->pluck('name')
            ->unique()
            ->sort()
            ->values()
            ->all();

        $effectivePermissions = array_values(array_unique(array_merge($rolePermissions, $directPermissions)));
        sort($effectivePermissions);

        return response()->json([
            'status' => 'success',
            'data' => [
                'user' => [
                    'id' => $user->id,
                    'nik' => $user->nik,
                    'name' => $user->name,
                    'email' => $user->email,
                    'department_name' => $user->department?->name,
                    'roles' => $roleNames,
                    'is_admin' => $isAdmin,
                ],
                'role_permissions' => $rolePermissions,
                'direct_permissions' => $directPermissions,
                'effective_permissions' => $effectivePermissions,
                'actions' => self::ACTION_COLUMNS,
                'modules' => self::MODULES,
            ],
        ], 200);
    }

    /**
     * Update direct per-user permission overrides in model_has_permissions.
     * Permissions already inherited from the user's role are automatically excluded.
     */
    public function updateUserPermissions(Request $request, \App\Models\User $user): JsonResponse
    {
        if (!$this->canManageRoles()) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized'], 403);
        }

        if ($user->hasRoleDirect(['Admin'])) {
            return response()->json([
                'status' => 'error',
                'message' => 'Akun Administrator sudah memiliki akses penuh permanen.',
            ], 422);
        }

        $validated = $request->validate([
            'permissions' => 'present|array',
            'permissions.*' => 'string',
        ], [
            'permissions.present' => 'Daftar izin khusus wajib dikirim.',
            'permissions.array' => 'Format daftar izin khusus tidak valid.',
        ]);

        $roleIds = $user->roles()->pluck('roles.id');
        $rolePermissions = Permission::query()
            ->whereHas('roles', function ($q) use ($roleIds) {
                $q->whereIn('roles.id', $roleIds);
            })
            ->pluck('name')
            ->unique()
            ->all();

        $validRequested = Permission::whereIn('name', $validated['permissions'])
            ->pluck('name')
            ->unique()
            ->all();

        // Keep only true overrides beyond what the user's role already grants
        $targetDirect = array_values(array_diff($validRequested, $rolePermissions));
        sort($targetDirect);

        $oldDirect = $user->permissions()
            ->pluck('name')
            ->unique()
            ->sort()
            ->values()
            ->all();

        DB::transaction(function () use ($user, $targetDirect) {
            app()[PermissionRegistrar::class]->forgetCachedPermissions();

            // Prefer sanctum guard permission rows, fall back to web if absent
            $targetPermIds = Permission::where('guard_name', 'sanctum')
                ->whereIn('name', $targetDirect)
                ->pluck('id')
                ->all();

            if (empty($targetPermIds) && !empty($targetDirect)) {
                $targetPermIds = Permission::whereIn('name', $targetDirect)
                    ->get()
                    ->unique('name')
                    ->pluck('id')
                    ->all();
            }

            DB::table('model_has_permissions')
                ->where('model_type', \App\Models\User::class)
                ->where('model_id', $user->id)
                ->delete();

            if (!empty($targetPermIds)) {
                $rows = array_map(fn ($pid) => [
                    'permission_id' => $pid,
                    'model_type' => \App\Models\User::class,
                    'model_id' => $user->id,
                ], $targetPermIds);
                DB::table('model_has_permissions')->insert($rows);
            }

            app()[PermissionRegistrar::class]->forgetCachedPermissions();
        });

        $added = array_values(array_diff($targetDirect, $oldDirect));
        $removed = array_values(array_diff($oldDirect, $targetDirect));

        AuditLog::create([
            'user_id' => Auth::id(),
            'auditable_id' => $user->id,
            'auditable_type' => \App\Models\User::class,
            'action' => "updated direct permissions for {$user->name}",
            'old_values' => ['direct_permissions' => $oldDirect],
            'new_values' => [
                'direct_permissions' => $targetDirect,
                'added' => $added,
                'removed' => $removed,
            ],
        ]);

        return response()->json([
            'status' => 'success',
            'message' => "Izin khusus untuk {$user->name} berhasil disimpan.",
            'data' => [
                'user_id' => $user->id,
                'role_permissions' => collect($rolePermissions)->sort()->values()->all(),
                'direct_permissions' => $targetDirect,
                'effective_permissions' => $user->fresh()->getAllPermissionNames(),
                'added' => $added,
                'removed' => $removed,
            ],
        ], 200);
    }
}
