<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Spatie\Permission\Models\Role;

class AuthController extends Controller
{
    public function login(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'nik'      => 'required|string',
            'password' => 'required|string|min:6',
        ]);

        $loginInput = trim($validated['nik']);
        $password   = $validated['password'];

        // Flexible authentication: support NIK, Username, or Email with automatic trimming
        $user = User::where('nik', $loginInput)
            ->orWhere('email', $loginInput)
            ->orWhere(function ($q) use ($loginInput) {
                if (in_array(strtolower($loginInput), ['satpam', 'security', 'sec001'])) {
                    $q->where('nik', 'satpam')->orWhere('email', 'security@widatra.com');
                }
            })
            ->first();

        if (!$user || !Hash::check($password, $user->password)) {
            return response()->json([
                'status'  => 'error',
                'message' => 'NIK / Username / Email atau password salah',
            ], 401);
        }

        if (!$user->is_active) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Akun Anda belum aktif. Silakan hubungi GA Koordinator atau Administrator untuk aktivasi.',
            ], 403);
        }
        $user->loadMissing('department');
        $deptName = $user->department?->name ?? ($user->department_id ? \App\Models\Department::find($user->department_id)?->name : null);
        $token = $user->createToken('api-token')->plainTextToken;

        return response()->json([
            'status'  => 'success',
            'message' => 'Login berhasil',
            'data'    => [
                'user' => [
                    'id'                 => $user->id,
                    'nik'                => $user->nik,
                    'name'               => $user->name,
                    'email'              => $user->email,
                    'department_id'      => $user->department_id,
                    'department_name'    => $deptName,
                    'rank'               => $user->rank,
                    'is_department_head' => $user->is_department_head,
                    'roles'              => $user->getRoleNames(),
                    'permissions'        => $user->getAllPermissionNames(),
                    'availability_status' => $user->availability_status,
                    'avatar_url'         => $user->avatar ? url('storage/' . $user->avatar) : null,
                ],
                'token'      => $token,
                'token_type' => 'Bearer',
            ],
        ], 200);
    }

    public function register(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'nik'      => ['required', 'string', Rule::unique('users', 'nik')],
            'name'     => 'required|string|max:255',
            'email'    => ['required', 'email', Rule::unique('users', 'email')],
            'password' => 'required|string|min:6|confirmed',
            'department_id' => ['nullable', 'integer', 'exists:departments,id'],
        ], [
            'nik.required'       => 'NIK harus diisi',
            'nik.unique'         => 'NIK sudah terdaftar',
            'name.required'      => 'Nama harus diisi',
            'email.required'     => 'Email harus diisi',
            'email.email'        => 'Format email tidak valid',
            'email.unique'       => 'Email sudah terdaftar',
            'password.required'  => 'Password harus diisi',
            'password.min'       => 'Password minimal 6 karakter',
            'password.confirmed' => 'Konfirmasi password tidak cocok',
        ]);

        // Plain text - cast 'hashed' di User model yang akan hash
        $user = User::create([
            'nik'      => $validated['nik'],
            'name'     => $validated['name'],
            'email'    => $validated['email'],
            'password' => $validated['password'],
            'department_id' => $validated['department_id'] ?? null,
            'location' => 'Pandaan Head Office',
        ]);

        // Ensure the Employee role exists for the sanctum guard before assigning (avoid runtime errors)
        if (!Role::where('name', 'Employee')->where('guard_name', 'sanctum')->exists()) {
            Role::firstOrCreate(['name' => 'Employee', 'guard_name' => 'sanctum']);
        }
        $user->assignRole('Employee');

        return response()->json([
            'status' => 'success',
            'message' => 'Pendaftaran berhasil. Akun Anda sedang menunggu aktivasi dari GA Koordinator.',
            'data'   => [
                'user' => [
                    'id'    => $user->id,
                    'name'  => $user->name,
                    'email' => $user->email,
                    'roles' => $user->getRoleNames(),
                ]
            ],
        ], 201);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json([
            'status'  => 'success',
            'message' => 'Logout berhasil',
        ], 200);
    }

    public function profile(Request $request): JsonResponse
    {
        $user = $request->user();
        if (empty($user->location) || str_contains($user->location, 'Jakarta')) {
            try {
                $user->location = 'Pandaan Head Office';
                $user->save();
            } catch (\Exception $e) {}
        }

        $user->loadMissing('department');
        $deptName = $user->department?->name ?? ($user->department_id ? \App\Models\Department::find($user->department_id)?->name : null);

        $simStatus = 'not_set';
        $simExpiryDaysLeft = null;
        $simExpiryDateStr = null;

        if ($user->sim_expiry_date) {
            $simExpiryDateStr = $user->sim_expiry_date instanceof \DateTimeInterface 
                ? $user->sim_expiry_date->format('Y-m-d') 
                : date('Y-m-d', strtotime((string)$user->sim_expiry_date));
            
            $today = \Carbon\Carbon::today();
            $expiry = \Carbon\Carbon::parse($user->sim_expiry_date)->startOfDay();
            $simExpiryDaysLeft = (int) $today->diffInDays($expiry, false);

            if ($simExpiryDaysLeft < 0) {
                $simStatus = 'expired';
            } elseif ($simExpiryDaysLeft <= 30) {
                $simStatus = 'expiring_soon';
            } else {
                $simStatus = 'valid';
            }
        }

        return response()->json([
            'status' => 'success',
            'data'   => [
                'id'                 => $user->id,
                'nik'                => $user->nik,
                'name'               => $user->name,
                'email'              => $user->email,
                'phone'              => $user->phone,
                'location'           => $user->location ?: 'Pandaan Head Office',
                'avatar_url'         => $user->avatar ? url('storage/' . $user->avatar) : null,
                'sim_number'          => $user->sim_number,
                'sim_type'            => $user->sim_type ?? 'SIM A',
                'sim_expiry_date'     => $simExpiryDateStr,
                'sim_status'          => $simStatus,
                'sim_expiry_days_left' => $simExpiryDaysLeft,
                'sim_a_photo_url'     => null,
                'department_id'      => $user->department_id,
                'department_name'    => $deptName,
                'rank'               => $user->rank,
                'is_department_head' => $user->is_department_head,
                'roles'              => $user->getRoleNames(),
                'permissions'        => $user->getAllPermissionNames(),
                'availability_status' => $user->availability_status,
                'created_at'         => $user->created_at,
                'updated_at'         => $user->updated_at,
            ],
        ], 200);
    }

    public function updateProfile(Request $request): JsonResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'name'     => 'required|string|max:255',
            'email'    => 'required|email|unique:users,email,' . $user->id,
            'password' => 'nullable|string|min:6|confirmed',
            'phone'    => 'nullable|string|max:50',
            'location' => 'nullable|string|max:255',
        ], [
            'name.required'      => 'Nama harus diisi',
            'email.required'     => 'Email harus diisi',
            'email.email'        => 'Format email tidak valid',
            'email.unique'       => 'Email sudah terdaftar',
            'password.min'       => 'Password minimal 6 karakter',
            'password.confirmed' => 'Konfirmasi password tidak cocok',
        ]);

        $user->name = $validated['name'];
        $user->email = $validated['email'];
        $user->phone = $validated['phone'] ?? null;
        $user->location = $validated['location'] ?? null;

        if (!empty($validated['password'])) {
            $user->password = $validated['password'];
        }

        $user->save();

        return response()->json([
            'status'  => 'success',
            'message' => 'Profil berhasil diperbarui',
            'data'    => [
                'id'                => $user->id,
                'nik'               => $user->nik,
                'name'              => $user->name,
                'email'             => $user->email,
                'phone'             => $user->phone,
                'location'          => $user->location,
                'avatar_url'        => $user->avatar ? url('storage/' . $user->avatar) : null,
                'department_id'     => $user->department_id,
                'department_name'   => $user->department?->name,
                'is_department_head' => $user->is_department_head,
                'roles'             => $user->getRoleNames(),
                'created_at'        => $user->created_at,
                'updated_at'        => $user->updated_at,
            ],
        ], 200);
    }

    public function updateAvatar(Request $request): JsonResponse
    {
        $user = $request->user();

        if (!$request->hasFile('avatar')) {
            return response()->json([
                'status'  => 'error',
                'message' => 'File foto profil wajib diunggah',
            ], 422);
        }

        try {
            $file = $request->file('avatar');
            $storedPath = $this->storePublicFileSafely($file, 'users/avatars');

            if (!$storedPath) {
                return response()->json([
                    'status'  => 'error',
                    'message' => 'Gagal menyimpan file foto ke folder storage server.',
                ], 500);
            }

            // Hapus avatar lama via native unlink (tanpa Flysystem / finfo)
            if ($user->avatar && $user->avatar !== $storedPath) {
                $oldAppPath = storage_path('app/public/' . $user->avatar);
                $oldPubPath = public_path('storage/' . $user->avatar);
                if (file_exists($oldAppPath)) @unlink($oldAppPath);
                if (file_exists($oldPubPath)) @unlink($oldPubPath);
            }

            $user->avatar = $storedPath;
            $user->save();

            return response()->json([
                'status'  => 'success',
                'message' => 'Foto profil berhasil diperbarui',
                'data'    => [
                    'avatar_url' => asset('storage/' . $storedPath),
                ],
            ], 200);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('Avatar Upload Error: ' . $e->getMessage());
            return response()->json([
                'status'  => 'error',
                'message' => 'Gagal menyimpan foto profil: ' . $e->getMessage(),
            ], 500);
        }
    }

    public function forgotPassword(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => 'required|email|exists:users,email',
        ], [
            'email.required' => 'Email harus diisi',
            'email.email'    => 'Format email tidak valid',
            'email.exists'   => 'Email tidak terdaftar',
        ]);

        $user = User::where('email', $validated['email'])->firstOrFail();

        // Generate a 6-digit numeric OTP token
        $token = str_pad((string) random_int(100000, 999999), 6, '0', STR_PAD_LEFT);
        $expiresMinutes = 15;

        // Store hashed OTP in password_reset_tokens
        DB::table('password_reset_tokens')->updateOrInsert(
            ['email' => $validated['email']],
            [
                'token'      => Hash::make($token),
                'created_at' => now(),
            ]
        );

        try {
            $recipientName = e($user->name ?: 'Pengguna OVMS');
            $safeOtp = e($token);
            $html = "
                <div style=\"font-family: Arial, sans-serif; max-width: 520px; margin: 0 auto; border: 1px solid #e2e8f0; border-radius: 12px; overflow: hidden;\">
                    <div style=\"background: #1e3a8a; color: #ffffff; padding: 20px 24px;\">
                        <h2 style=\"margin: 0; font-size: 18px;\">OVMS — PT Widatra Bhakti</h2>
                        <p style=\"margin: 4px 0 0; font-size: 12px; opacity: 0.9;\">Kode Verifikasi Reset Kata Sandi</p>
                    </div>
                    <div style=\"padding: 24px; color: #0f172a;\">
                        <p style=\"margin: 0 0 12px; font-size: 14px;\">Halo <strong>{$recipientName}</strong>,</p>
                        <p style=\"margin: 0 0 16px; font-size: 13px; color: #475569; line-height: 1.5;\">
                            Kami menerima permintaan untuk mereset kata sandi akun OVMS Anda. Gunakan kode OTP 6 digit di bawah ini untuk melanjutkan:
                        </p>
                        <div style=\"background: #f1f5f9; border: 1px dashed #94a3b8; border-radius: 10px; padding: 16px; text-align: center; margin: 18px 0;\">
                            <span style=\"font-size: 28px; font-weight: bold; letter-spacing: 8px; color: #1e3a8a;\">{$safeOtp}</span>
                        </div>
                        <p style=\"margin: 0 0 8px; font-size: 12px; color: #dc2626; font-weight: bold;\">
                            Kode ini hanya berlaku selama {$expiresMinutes} menit dan bersifat rahasia.
                        </p>
                        <p style=\"margin: 12px 0 0; font-size: 12px; color: #64748b;\">
                            Jika Anda tidak merasa meminta reset kata sandi, abaikan email ini.
                        </p>
                    </div>
                </div>
            ";

            \Illuminate\Support\Facades\Mail::html($html, function ($message) use ($user) {
                $message->to($user->email, $user->name ?: $user->email)
                    ->subject('Kode OTP Reset Password OVMS PT Widatra Bhakti');
            });
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('Forgot Password Mail Error: ' . $e->getMessage(), [
                'email' => $validated['email'],
            ]);

            return response()->json([
                'status'  => 'error',
                'message' => 'Gagal mengirim email kode OTP. Silakan coba lagi beberapa saat atau hubungi tim IT.',
            ], 500);
        }

        return response()->json([
            'status'  => 'success',
            'message' => "Kode OTP 6 digit telah dikirim ke {$validated['email']}. Silakan cek Inbox atau folder Spam (berlaku {$expiresMinutes} menit).",
            'data'    => [
                'email'              => $validated['email'],
                'expires_in_minutes' => $expiresMinutes,
            ],
        ], 200);
    }

    public function resetPassword(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email'    => 'required|email|exists:users,email',
            'token'    => 'required|string|size:6',
            'password' => 'required|string|min:6|confirmed',
        ], [
            'email.required'     => 'Email harus diisi',
            'email.email'        => 'Format email tidak valid',
            'email.exists'       => 'Email tidak terdaftar',
            'token.required'     => 'Kode OTP reset password harus diisi',
            'token.size'         => 'Kode OTP harus terdiri dari 6 digit',
            'password.required'  => 'Password baru harus diisi',
            'password.min'       => 'Password baru minimal 6 karakter',
            'password.confirmed' => 'Konfirmasi password tidak cocok',
        ]);

        $reset = DB::table('password_reset_tokens')
            ->where('email', $validated['email'])
            ->first();

        if (!$reset) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Kode OTP tidak ditemukan atau sudah digunakan. Silakan minta kode baru.',
            ], 422);
        }

        if ($reset->created_at && \Carbon\Carbon::parse($reset->created_at)->addMinutes(15)->isPast()) {
            DB::table('password_reset_tokens')->where('email', $validated['email'])->delete();

            return response()->json([
                'status'  => 'error',
                'message' => 'Kode OTP telah kedaluwarsa (melebihi 15 menit). Silakan minta kode baru.',
            ], 422);
        }

        if (!Hash::check(trim($validated['token']), $reset->token)) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Kode OTP tidak valid. Periksa kembali kode di email Anda.',
            ], 422);
        }

        // Token is valid! Delete the token
        DB::table('password_reset_tokens')->where('email', $validated['email'])->delete();

        $user = User::where('email', $validated['email'])->firstOrFail();
        $user->password = $validated['password'];
        $user->save();

        // Invalidate previous API tokens so old sessions must re-login with the new password
        $user->tokens()->delete();

        return response()->json([
            'status'  => 'success',
            'message' => 'Password Anda berhasil diperbarui. Silakan login kembali.',
        ], 200);
    }

    public function updateStatus(Request $request): JsonResponse
    {
        $user = $request->user();

        // Only drivers can toggle status (check DB roles directly to avoid Sanctum guard resolution issues)
        if (!$user->roles()->whereIn('name', ['Driver', 'driver'])->exists()) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Hanya pengemudi yang dapat memperbarui status ketersediaan.',
            ], 403);
        }

        $validated = $request->validate([
            'availability_status' => 'required|string|in:available,unavailable',
        ], [
            'availability_status.required' => 'Status ketersediaan wajib diisi',
            'availability_status.in'       => 'Status ketersediaan tidak valid',
        ]);

        // If driver is currently on_trip or assigned, they cannot go offline/off-duty
        if (in_array($user->availability_status, ['on_trip', 'assigned'], true)) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Tidak dapat mengubah status saat sedang bertugas atau memiliki perjalanan aktif.',
            ], 422);
        }

        $user->update([
            'availability_status' => $validated['availability_status'],
        ]);

        return response()->json([
            'status'  => 'success',
            'message' => 'Status ketersediaan berhasil diperbarui',
            'data'    => [
                'availability_status' => $user->availability_status,
            ],
        ], 200);
    }

    /**
     * Store public file safely with pure native PHP filesystem (Zero framework/finfo dependency)
     */
    private function storePublicFileSafely($file, string $folder): ?string
    {
        try {
            $originalName = $file->getClientOriginalName();
            $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION) ?: 'jpg');
            if (!in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'pdf'])) {
                $ext = 'jpg';
            }

            $filename = time() . '_' . uniqid() . '.' . $ext;
            $relativeDir = trim($folder, '/');
            $relativePath = $relativeDir . '/' . $filename;

            $realPath = $file->getRealPath() ?: $file->getPathname();
            $fileContent = null;

            if (method_exists($file, 'getContent')) {
                try {
                    $fileContent = $file->getContent();
                } catch (\Throwable $e) {}
            }

            if ($fileContent === null && $realPath && file_exists($realPath)) {
                $fileContent = @file_get_contents($realPath);
            }

            $written = false;

            // Target 1: storage/app/public/...
            $appDir = storage_path('app/public/' . $relativeDir);
            if (!file_exists($appDir)) {
                @mkdir($appDir, 0777, true);
            }
            $appPath = $appDir . '/' . $filename;
            if ($fileContent !== null && $fileContent !== false) {
                if (@file_put_contents($appPath, $fileContent) !== false) {
                    $written = true;
                }
            }
            if (!$written && $realPath) {
                if (@move_uploaded_file($realPath, $appPath) || @copy($realPath, $appPath)) {
                    $written = true;
                }
            }

            // Target 2: public/storage/... (Dual write for instant direct serving)
            $pubDir = public_path('storage/' . $relativeDir);
            if (!file_exists($pubDir)) {
                @mkdir($pubDir, 0777, true);
            }
            $pubPath = $pubDir . '/' . $filename;
            if ($fileContent !== null && $fileContent !== false) {
                @file_put_contents($pubPath, $fileContent);
            } elseif (file_exists($appPath)) {
                @copy($appPath, $pubPath);
            }

            return $written ? $relativePath : null;
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error("Avatar Native Storage Error ({$folder}): " . $e->getMessage());
            return null;
        }
    }
}
