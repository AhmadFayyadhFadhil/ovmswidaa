<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable
{
    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasFactory, Notifiable, HasRoles, HasApiTokens;

    /**
     * Guard name untuk Spatie Permission.
     * Wajib di-set ke 'sanctum' agar hasRole/hasAnyRole
     * bisa mengenali role saat request lewat API (auth:sanctum).
     */
    protected string $guard_name = 'sanctum';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'nik',
        'sim_number',
        'sim_type',
        'sim_expiry_date',
        'name',
        'email',
        'password',
        'department_id',
        'availability_status',
        'rank',
        'is_department_head',
        'sim_a_photo',
        'phone',
        'location',
        'avatar',
        'is_active',
        'can_request',
        'availability_start',
        'availability_end',
        'read_notification_ids',
        'deleted_notification_ids',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'sim_expiry_date' => 'date:Y-m-d',
            'password' => 'hashed',
            'is_department_head' => 'boolean',
            'is_active' => 'boolean',
            'can_request' => 'boolean',
            'read_notification_ids' => 'array',
            'deleted_notification_ids' => 'array',
        ];
    }

    // Relationships
    public function getLocationAttribute($value)
    {
        if (empty($value) || str_contains($value, 'Jakarta')) {
            return 'Pandaan Head Office';
        }
        return $value;
    }

    public function department()
    {
        return $this->belongsTo(Department::class, 'department_id');
    }

    public function requests()
    {
        return $this->hasMany(Request::class);
    }

    public function approvedRequests()
    {
        return $this->hasMany(Request::class, 'approver_id');
    }

    public function auditLogs()
    {
        return $this->hasMany(AuditLog::class);
    }

    public function assignments()
    {
        return $this->hasMany(Assignment::class, 'driver_id');
    }

    /**
     * Kembalikan daftar departemen valid yang digunakan di front/back.
     */
    public static function validDepartments(): array
    {
        $names = Department::pluck('name')->toArray();
        if (empty($names)) {
            return [
                'Information and Technology',
                'Finance and Accounting',
                'HRD & GA',
                'Supply Chain',
                'Technical and Development',
                'Quality Assurance',
                'Quality Control',
                'Production',
                'Regulatory Affairs & PV',
                'Legal & Compliance',
                'Plant Management',
            ];
        }
        return $names;
    }

    public function departmentGroup(): array
    {
        return $this->department_id ? [$this->department_id] : [];
    }

    /**
     * Find the active Department Head / Approver user for a request's department.
     * Uses a per-signature in-memory cache so collection serialization avoids N+1 queries.
     */
    public static function findDepartmentHeadFor(?int $deptId, ?string $deptName = null, ?int $excludeUserId = null): ?self
    {
        static $cachedSignature = null;
        static $approverCandidates = null;

        $sig = self::where('is_active', true)->count() . '|' . (string) self::max('updated_at');
        if ($cachedSignature !== $sig || $approverCandidates === null) {
            $approverCandidates = self::with(['roles:id,name', 'department:id,name'])
                ->where('is_active', true)
                ->where(function ($q) {
                    $q->where('is_department_head', true)
                      ->orWhereHas('roles', function ($rq) {
                          $rq->whereIn(\Illuminate\Support\Facades\DB::raw('LOWER(name)'), ['approver', 'manager']);
                      });
                })
                ->get(['id', 'name', 'email', 'phone', 'department_id', 'is_department_head']);
            $cachedSignature = $sig;
        }

        if ($approverCandidates->isEmpty()) {
            return null;
        }

        $targetDeptId = $deptId;
        $targetDeptName = $deptName ? strtolower(trim($deptName)) : '';

        // For Outsource / Tamu requests, the initial approver is HRD & GA Head
        if ($targetDeptName !== '' && (str_contains($targetDeptName, 'outsource') || str_contains($targetDeptName, 'tamu'))) {
            $hrGaMatch = $approverCandidates
                ->sortByDesc(fn ($u) => ($u->id !== $excludeUserId ? 10 : 0) + ($u->is_department_head ? 5 : 0))
                ->first(function ($u) {
                    $dName = strtolower((string) ($u->department?->name ?? ''));
                    return in_array($dName, ['hrd & ga', 'hrd&ga', 'hrd', 'ga', 'hr&ga'], true);
                });
            if ($hrGaMatch) {
                return $hrGaMatch;
            }
        }

        $matchDept = function ($u) use ($targetDeptId, $targetDeptName) {
            if ($targetDeptId && (int) $u->department_id === (int) $targetDeptId) {
                return true;
            }
            if ($targetDeptName !== '' && strtolower(trim((string) ($u->department?->name ?? ''))) === $targetDeptName) {
                return true;
            }
            return false;
        };

        $deptMatches = $approverCandidates->filter($matchDept);
        if ($deptMatches->isEmpty()) {
            return null;
        }

        // Priority: (not requester) > is_department_head > approver/manager role
        return $deptMatches
            ->sortByDesc(function ($u) use ($excludeUserId) {
                $score = 0;
                if (!$excludeUserId || (int) $u->id !== (int) $excludeUserId) {
                    $score += 100;
                }
                if ($u->is_department_head) {
                    $score += 50;
                }
                if (!empty($u->phone)) {
                    $score += 10;
                }
                return $score;
            })
            ->first();
    }

    public function hasRoleDirect(string|array $roles): bool
    {
        $roles = is_array($roles) ? $roles : [$roles];
        $lowercaseRoles = array_map('strtolower', $roles);
        return $this->roles()
            ->whereIn(\Illuminate\Support\Facades\DB::raw('LOWER(name)'), $lowercaseRoles)
            ->exists();
    }

    public function hasPermissionDirect(string $permission): bool
    {
        $hasDirect = $this->permissions()
            ->where('name', $permission)
            ->exists();

        if ($hasDirect) {
            return true;
        }

        return $this->roles()
            ->whereHas('permissions', function ($q) use ($permission) {
                $q->where('name', $permission);
            })
            ->exists();
    }

    public function isHrGaDepartment(): bool
    {
        $validDeptNames = ['HRD & GA', 'HRD', 'GA', 'HRD&GA', 'HR&GA', 'Human Resources', 'General Affairs'];
        if ($this->department && in_array($this->department->name, $validDeptNames, true)) {
            return true;
        }
        if ($this->department_id) {
            $deptName = Department::where('id', $this->department_id)->value('name');
            return in_array($deptName, $validDeptNames, true);
        }
        return false;
    }

    public function isHrGaHead(): bool
    {
        return $this->isHrGaDepartment() && $this->is_department_head && $this->hasRoleDirect(['Approver', 'GA']);
    }

    /**
     * Get merged permission names from user's roles and direct assignments.
     */
    public function getAllPermissionNames(): array
    {
        $direct = $this->permissions()->pluck('name')->all();
        $viaRoles = \Spatie\Permission\Models\Permission::query()
            ->whereHas('roles', function ($q) {
                $q->whereIn('roles.id', $this->roles()->pluck('roles.id'));
            })
            ->pluck('name')
            ->all();

        return array_values(array_unique(array_merge($direct, $viaRoles)));
    }

    /**
     * Determine whether this user can create, update, or delete fleet vehicles.
     * Uses dynamic Spatie permissions with safe fallback to legacy role checks.
     */
    public function canManageVehicles(): bool
    {
        if (
            $this->hasPermissionDirect('create-vehicle') ||
            $this->hasPermissionDirect('update-vehicle') ||
            $this->hasPermissionDirect('delete-vehicle')
        ) {
            return true;
        }

        $hasSeededPerms = \Spatie\Permission\Models\Permission::query()
            ->whereIn('name', ['create-vehicle', 'update-vehicle', 'delete-vehicle'])
            ->exists();

        if ($hasSeededPerms && $this->roles()->whereHas('permissions')->exists()) {
            return $this->hasRoleDirect(['Admin']) ||
                $this->isHrGaHead() ||
                ($this->isHrGaDepartment() && $this->hasRoleDirect(['Approver']));
        }

        return $this->hasRoleDirect([
            'Admin', 'GA',
            'Driver Coordinator', 'driver_coordinator', 'coordinator',
        ]) ||
            $this->isHrGaHead() ||
            ($this->isHrGaDepartment() && $this->hasRoleDirect(['Approver']));
    }

    /**
     * Determine whether this user can bypass the 24-hour (H-1) lead-time and daily request quota.
     * Preserves individual exemptions (e.g. Pak Denny Herlambang 0879) until Phase 2 per-user overrides.
     */
    public function canBypassRequestLimits(): bool
    {
        $email = strtolower(trim($this->email ?? ''));
        $name = strtolower(trim($this->name ?? ''));
        $nik = strtolower(trim((string) ($this->nik ?? '')));

        if (
            $this->hasPermissionDirect('bypass-request-limit')
            || $this->is_department_head
            || $this->isHrGaHead()
            || str_contains($email, 'gateam')
            || str_contains($email, 'melodi')
            || str_contains($email, 'winaryo')
            || $email === 'denny@widatra.com'
            || str_contains($email, 'herlambang')
            || $nik === '0879'
            || str_contains($name, 'denny herlambang')
            || str_contains($name, 'deny herlambang')
        ) {
            return true;
        }

        $hasSeededPerm = \Spatie\Permission\Models\Permission::query()
            ->where('name', 'bypass-request-limit')
            ->exists();

        if ($hasSeededPerm && $this->roles()->whereHas('permissions')->exists()) {
            return false;
        }

        return $this->hasRoleDirect([
            'GA', 'ga',
            'Admin', 'admin',
            'Driver Coordinator', 'driver coordinator', 'coordinator',
            'Driver', 'driver',
            'Approver', 'approver',
            'Security', 'security',
        ]);
    }

    /**
     * Determine whether this account has unlimited login attempts (bypass rate limiter).
     */
    public function canBypassLoginThrottle(): bool
    {
        $email = strtolower(trim($this->email ?? ''));
        $name = strtolower(trim($this->name ?? ''));
        $nik = strtolower(trim((string) ($this->nik ?? '')));

        return $this->is_department_head
            || $this->hasRoleDirect([
                'Approver', 'approver',
                'Driver', 'driver',
                'Driver Coordinator', 'driver coordinator', 'coordinator',
                'Security', 'security',
                'GA', 'ga',
                'Admin', 'admin',
            ])
            || in_array($nik, ['0394', '73333', '0879', '1430', 'gateam', 'satpam', 'sec001'], true)
            || in_array($email, [
                'winaryo@widatra.com',
                'resepsionis@widatra.com',
                'denny@widatra.com',
                'melody@widatra.com',
                'gateam@widatra.com',
                'security@widatra.com',
            ], true)
            || str_contains($email, 'gateam')
            || str_contains($email, 'melodi')
            || str_contains($email, 'winaryo')
            || str_contains($name, 'denny herlambang')
            || str_contains($name, 'deny herlambang')
            || str_contains($name, 'arif rizzal');
    }

    public function getAvailabilityStatusAttribute($value)
    {
        return $value ?? 'available';
    }
}
