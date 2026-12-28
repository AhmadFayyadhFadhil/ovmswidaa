<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\RequestController;
use App\Http\Controllers\Api\VehicleController;
use App\Http\Controllers\Api\AssignmentController;
use App\Http\Controllers\Api\AuditLogController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Api\SecurityController;
use App\Http\Controllers\Api\SecurityGuardController;

// ===== AUTH ENDPOINTS (public) =====
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:login');
Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:3,1');
Route::post('/forgot-password', [AuthController::class, 'forgotPassword'])->middleware('throttle:3,1');
Route::post('/reset-password', [AuthController::class, 'resetPassword'])->middleware('throttle:3,1');
Route::get('/departments', [\App\Http\Controllers\Api\DepartmentController::class, 'index']);
Route::get('/trip-purposes', [\App\Http\Controllers\Api\TripPurposeController::class, 'index']);
Route::get('/destination-cities', [\App\Http\Controllers\Api\DestinationCityController::class, 'index']);
Route::get('/ga-team-approvers', [\App\Http\Controllers\Api\GaTeamApproverController::class, 'index']);
Route::get('/public-stats', [\App\Http\Controllers\Api\SettingController::class, 'getPublicStats']);
// ===== FLUSH CACHE ENDPOINT (Public for easy cache clearing without root access) =====
Route::get('/flush-cache', function () {
    $opcacheCleared = false;
    if (function_exists('opcache_reset')) {
        $opcacheCleared = @opcache_reset();
    }
    try {
        \Illuminate\Support\Facades\Artisan::call('optimize:clear');
    } catch (\Throwable $e) {}

    return response()->json([
        'status' => 'success',
        'message' => 'OPCache & Laravel Cache cleared successfully!',
        'opcache_cleared' => $opcacheCleared,
    ], 200);
});

// ===== DEBUG: Check vehicles in database (temporary, remove after prelive) =====
Route::get('/debug-vehicles', function () {
    $vehicles = \App\Models\Vehicle::all();
    return response()->json([
        'total_vehicles' => $vehicles->count(),
        'vehicles' => $vehicles->map(fn($v) => [
            'id' => $v->id,
            'name' => $v->name,
            'plate_number' => $v->plate_number,
            'status' => $v->status,
            'type' => $v->type,
            'capacity' => $v->capacity,
        ]),
    ]);
});

// ===== SECURITY PORTAL ENDPOINTS (Public & Authenticated) =====
Route::get('/security/lookup', [SecurityController::class, 'lookup']);
Route::post('/security/scan', [SecurityController::class, 'scan']);

// Protected API routes
Route::middleware('auth:sanctum')->group(function () {

    // ===== AUTH =====
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/profile', [AuthController::class, 'profile']);
    Route::put('/profile', [AuthController::class, 'updateProfile']);
    Route::post('/profile/avatar', [AuthController::class, 'updateAvatar']);
    Route::put('/profile/status', [AuthController::class, 'updateStatus']);

    // Get current authenticated user (legacy, keep for compatibility)
    Route::get('/user', function (Request $request) {
        return $request->user();
    });

    // ===== USER MANAGEMENT ENDPOINTS (Admin only) =====
    Route::get('/users-search', [UserController::class, 'search']);
    Route::get('/users', [UserController::class, 'index']);
    Route::post('/users', [UserController::class, 'store']);
    Route::get('/users/{user}', [UserController::class, 'show']);
    Route::put('/users/{user}', [UserController::class, 'update']);
    Route::patch('/users/{user}', [UserController::class, 'update']);
    Route::post('/users/{user}', [UserController::class, 'update']);
    Route::delete('/users/{user}', [UserController::class, 'destroy']);
    Route::post('/users/{user}/toggle-active', [UserController::class, 'toggleActive']);
    Route::post('/users/{user}/toggle-request', [UserController::class, 'toggleRequest']);
    Route::post('/users/{user}/driver-duty', [UserController::class, 'updateDriverDuty']);
    Route::put('/users/{user}/driver-duty', [UserController::class, 'updateDriverDuty']);
    Route::post('/users/{user}/status', [UserController::class, 'updateDriverDuty']);
    Route::put('/users/{user}/status', [UserController::class, 'updateDriverDuty']);

    // ===== REQUEST ENDPOINTS =====
    Route::get('/requests', [RequestController::class, 'index']);
    Route::post('/requests/check-availability', [RequestController::class, 'checkAvailability']);
    Route::post('/requests', [RequestController::class, 'store']);
    Route::get('/requests/{vehicleRequest}', [RequestController::class, 'show']);
    Route::put('/requests/{vehicleRequest}', [RequestController::class, 'update']);
    Route::patch('/requests/{vehicleRequest}', [RequestController::class, 'update']);
    Route::delete('/requests/{vehicleRequest}', [RequestController::class, 'destroy']);
    Route::post('/requests/{vehicleRequest}/approve', [RequestController::class, 'approve']);
    Route::post('/requests/{vehicleRequest}/reject', [RequestController::class, 'reject']);
    Route::post('/requests/{vehicleRequest}/start', [RequestController::class, 'start']);
    Route::post('/requests/{vehicleRequest}/reset-start', [RequestController::class, 'resetStart']);
    Route::post('/requests/{vehicleRequest}/complete', [RequestController::class, 'complete']);
    Route::post('/requests/{vehicleRequest}/record-start-km', [RequestController::class, 'recordStartKm']);
    Route::post('/requests/{vehicleRequest}/record-end-km', [RequestController::class, 'recordEndKm']);
    Route::post('/requests/{vehicleRequest}/adjust-driver', [RequestController::class, 'adjustDriver']);
    Route::post('/requests/{vehicleRequest}/rate-driver', [RequestController::class, 'rateDriver']);
    Route::post('/requests/{vehicleRequest}/reassign-return-driver', [RequestController::class, 'reassignReturnDriver']);
    Route::post('/requests/pool-return', [RequestController::class, 'poolReturn']);
    Route::post('/requests/{vehicleRequest}/daily-assignments', [AssignmentController::class, 'storeDailyAssignments']);



    // ===== SECURITY GUARDS ENDPOINTS =====
    Route::get('/security-guards', [SecurityGuardController::class, 'index']);
    Route::post('/security-guards', [SecurityGuardController::class, 'store']);
    Route::delete('/security-guards/{securityGuard}', [SecurityGuardController::class, 'destroy']);

    // ===== GA TEAM APPROVERS MASTER ENDPOINTS =====
    Route::post('/ga-team-approvers', [\App\Http\Controllers\Api\GaTeamApproverController::class, 'store']);
    Route::put('/ga-team-approvers/{gaTeamApprover}', [\App\Http\Controllers\Api\GaTeamApproverController::class, 'update']);
    Route::delete('/ga-team-approvers/{gaTeamApprover}', [\App\Http\Controllers\Api\GaTeamApproverController::class, 'destroy']);
    Route::post('/ga-team-approvers/{gaTeamApprover}/toggle-active', [\App\Http\Controllers\Api\GaTeamApproverController::class, 'toggleActive']);

    // ===== VEHICLE ENDPOINTS =====
    Route::get('/vehicles', [VehicleController::class, 'index']);
    Route::post('/vehicles', [VehicleController::class, 'store']);
    Route::get('/vehicles/{vehicle}', [VehicleController::class, 'show']);
    Route::put('/vehicles/{vehicle}', [VehicleController::class, 'update']);
    Route::patch('/vehicles/{vehicle}', [VehicleController::class, 'update']);
    Route::delete('/vehicles/{vehicle}', [VehicleController::class, 'destroy']);

    // ===== ASSIGNMENT ENDPOINTS =====
    Route::get('/assignments', [AssignmentController::class, 'index']);
    Route::post('/assignments/pool', [AssignmentController::class, 'poolStore']);
    Route::post('/assignments', [AssignmentController::class, 'store']);
    Route::get('/assignments/{assignment}', [AssignmentController::class, 'show']);
    Route::put('/assignments/{assignment}', [AssignmentController::class, 'update']);
    Route::patch('/assignments/{assignment}', [AssignmentController::class, 'update']);
    Route::delete('/assignments/{assignment}', [AssignmentController::class, 'destroy']);
    Route::post('/assignments/{assignment}/cancel', [AssignmentController::class, 'cancel']);

    // ===== ROLE & PERMISSION MATRIX ENDPOINTS (Admin only) =====
    Route::get('/roles/matrix', [\App\Http\Controllers\Api\RolePermissionController::class, 'matrix']);
    Route::put('/roles/{role}/permissions', [\App\Http\Controllers\Api\RolePermissionController::class, 'updatePermissions']);
    Route::get('/users/{user}/permissions', [\App\Http\Controllers\Api\RolePermissionController::class, 'userPermissions']);
    Route::put('/users/{user}/permissions', [\App\Http\Controllers\Api\RolePermissionController::class, 'updateUserPermissions']);

    // ===== AUDIT LOG ENDPOINTS =====
    Route::get('/audit-logs', [AuditLogController::class, 'index']);
    Route::get('/audit-logs/{type}/{id}', [AuditLogController::class, 'show']);
    Route::get('/my-activities', [AuditLogController::class, 'myActivities']);

    // ===== NOTIFICATION ENDPOINTS =====
    Route::get('/notifications', [\App\Http\Controllers\Api\NotificationController::class, 'index']);
    Route::post('/notifications/mark-read', [\App\Http\Controllers\Api\NotificationController::class, 'markAsRead']);
    Route::post('/notifications/mark-all-read', [\App\Http\Controllers\Api\NotificationController::class, 'markAllAsRead']);
    Route::post('/notifications/delete-all', [\App\Http\Controllers\Api\NotificationController::class, 'deleteAll']);
    Route::post('/notifications/{id}/delete', [\App\Http\Controllers\Api\NotificationController::class, 'destroy']);
    Route::delete('/notifications/{id}', [\App\Http\Controllers\Api\NotificationController::class, 'destroy']);
    Route::get('/notifications/test', [\App\Http\Controllers\Api\NotificationController::class, 'test']);

    // ===== SYSTEM CONFIG ENDPOINTS (Admin only) =====
    Route::get('/system-config', [\App\Http\Controllers\Api\SettingController::class, 'index']);
    Route::put('/system-config', [\App\Http\Controllers\Api\SettingController::class, 'update']);

    // ===== MASTER DATA: TRIP PURPOSES & DESTINATION CITIES =====
    Route::post('/trip-purposes', [\App\Http\Controllers\Api\TripPurposeController::class, 'store']);
    Route::put('/trip-purposes/{tripPurpose}', [\App\Http\Controllers\Api\TripPurposeController::class, 'update']);
    Route::delete('/trip-purposes/{tripPurpose}', [\App\Http\Controllers\Api\TripPurposeController::class, 'destroy']);

    Route::post('/destination-cities', [\App\Http\Controllers\Api\DestinationCityController::class, 'store']);
    Route::put('/destination-cities/{destinationCity}', [\App\Http\Controllers\Api\DestinationCityController::class, 'update']);
    Route::delete('/destination-cities/{destinationCity}', [\App\Http\Controllers\Api\DestinationCityController::class, 'destroy']);
    Route::post('/system-config/logo', [\App\Http\Controllers\Api\SettingController::class, 'uploadLogo']);
    Route::post('/system-config/login-hero', [\App\Http\Controllers\Api\SettingController::class, 'uploadLoginHero']);
    Route::delete('/system-config/login-hero', [\App\Http\Controllers\Api\SettingController::class, 'deleteLoginHero']);
    Route::get('/system-config/stats', [\App\Http\Controllers\Api\SettingController::class, 'getStats']);
    Route::post('/system-config/purge-logs', [\App\Http\Controllers\Api\SettingController::class, 'purgeLogs']);
    Route::post('/system-config/flush-cache', [\App\Http\Controllers\Api\SettingController::class, 'flushCache']);
});