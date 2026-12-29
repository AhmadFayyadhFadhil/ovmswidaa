<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreRequest as StoreRequestRequest;
use App\Http\Requests\UpdateRequestRequest;
use App\Http\Resources\RequestResource;
use App\Models\Request as VehicleRequest;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use App\Actions\Requests\CreateRequestAction;
use App\Actions\Approvals\ApproveRequestAction;
use App\Actions\Assignments\AssignDriverAction;
use App\Enums\RequestStatus;

class RequestController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        // Real-time protection: Auto-cancel scheduled requests expired by >= 24 hours
        \App\Services\RequestExpirationService::checkAndCancelExpired();

        $user    = Auth::user();
        $perPage = min((int) $request->query('per_page', 15), 1000);
        $status  = $request->query('status');
        $search  = $request->query('search');

        // Cache role checks once to avoid repeated DB queries (N× hasRoleDirect calls)
        $isAdmin       = $user->hasRoleDirect('Admin');
        $isGA          = $user->hasRoleDirect('GA');
        $isApprover    = $user->hasRoleDirect('Approver');
        $isDriver      = $user->hasRoleDirect('Driver');
        $isSecurity    = $user->hasRoleDirect('Security');
        $isCoordinator = $user->hasRoleDirect(['Driver Coordinator', 'driver coordinator']) || $user->hasRole('Driver Coordinator');
        $isHrGaHead    = $user->isHrGaHead();
        $myRequestsOnly = $request->boolean('my_requests_only') || $request->input('scope') === 'my_requests';

        $query = VehicleRequest::with([
            'user',
            'department',   // ← fix N+1: department was missing from eager load
            'approvals.approver',
            'operationalTrip.vehicle',
            'operationalTrip.driver',
            'operationalTrips.driver',
            'operationalTrips.vehicle',
            'assignments.driver',
            'passengers.department',
            'passengers.user',
            'driver',
            'vehicle',
            'returnDriver',
            'returnVehicle',
            'itineraries.driver',
            'itineraries.vehicle',
        ]);

        if ($myRequestsOnly) {
            $query->where(function ($q) use ($user) {
                $q->where('user_id', $user->id)
                  ->orWhereHas('passengers', function ($sub) use ($user) {
                      $sub->where('user_id', $user->id)
                          ->orWhere(\Illuminate\Support\Facades\DB::raw('LOWER(name)'), strtolower(trim($user->name)));
                  });
            });
        } elseif ($isApprover && !$isAdmin && !$isGA) {
            $deptIds = $user->departmentGroup();
            if ($isHrGaHead) {
                $query->where(function ($q) use ($user, $deptIds) {
                    $q->whereIn('department_id', $deptIds)
                      ->orWhereHas('user', function ($u) use ($deptIds) {
                          $u->whereIn('department_id', $deptIds);
                      })
                      ->orWhereHas('department', function ($dQuery) {
                          $dQuery->where('name', 'like', '%Outsource%')
                                 ->orWhere('name', 'like', '%Tamu%');
                      })
                      ->orWhere(function ($q) {
                          $q->whereIn('status', [
                              RequestStatus::APPROVED_DEPARTMENT->value,
                              RequestStatus::ASSIGNED_BY_GA->value,
                              RequestStatus::APPROVED_HRD->value,
                              RequestStatus::APPROVED_HRD_GA->value,
                              RequestStatus::WAITING_DRIVER->value,
                              RequestStatus::DRIVER_ASSIGNED->value,
                              RequestStatus::ON_GOING->value,
                              RequestStatus::COMPLETED->value,
                          ])->orWhere(function ($q2) {
                              $q2->where('status', RequestStatus::REJECTED->value)
                                 ->whereHas('approvals', function ($q3) {
                                     $q3->where('role', 'hrd_head');
                                 });
                          });
                      });
                });
            } else {
                $query->where(function ($q) use ($deptIds) {
                    $q->whereIn('department_id', $deptIds)
                      ->orWhereHas('user', function ($u) use ($deptIds) {
                          $u->whereIn('department_id', $deptIds);
                      });
                });
            }
        } elseif ($isCoordinator && !$isAdmin && !$isGA) {
            // Coordinator can view all requests or all fleet requests to allocate drivers
            // (e.g. from Alokasi Armada /gahrd/requests and Kalender /gahrd/calendar)
        } elseif (!$isAdmin && !$isApprover && !$isGA && !$isSecurity && !$isHrGaHead && !$user->hasPermissionDirect('view-all-requests') && !$user->hasPermissionDirect('view-operational-history')) {
            if ($isDriver) {
                $query->where(function ($q) use ($user) {
                    $q->where('user_id', $user->id)
                      ->orWhere('driver_id', $user->id)
                      ->orWhere('return_driver_id', $user->id)
                      ->orWhereHas('assignments', function ($sub) use ($user) {
                          $sub->where('driver_id', $user->id);
                      })
                      ->orWhereHas('operationalTrip', function ($sub) use ($user) {
                          $sub->where('driver_id', $user->id);
                      })
                      ->orWhereHas('operationalTrips', function ($sub) use ($user) {
                          $sub->where('driver_id', $user->id);
                      })
                      ->orWhereHas('itineraries', function ($sub) use ($user) {
                          $sub->where('driver_id', $user->id);
                      });
                });
            } else {
                $query->where(function ($q) use ($user) {
                    $q->where('user_id', $user->id)
                      ->orWhereHas('passengers', function ($sub) use ($user) {
                          $sub->where('user_id', $user->id);
                      });
                });
            }
        }

        if ($status) {
            $upperStatus = strtoupper($status);
            if ($upperStatus === 'PENDING') {
                $query->whereIn('status', [
                    RequestStatus::SUBMITTED->value,
                    RequestStatus::APPROVED_DEPARTMENT->value,
                    RequestStatus::ASSIGNED_BY_GA->value,
                    RequestStatus::WAITING_DRIVER->value,
                ]);
            } elseif ($upperStatus === 'APPROVED') {
                $query->whereIn('status', [
                    RequestStatus::DRIVER_ASSIGNED->value,
                    RequestStatus::APPROVED_HRD->value,
                    RequestStatus::APPROVED_HRD_GA->value,
                ]);
            } elseif ($upperStatus === 'ONGOING') {
                $query->where('status', RequestStatus::ON_GOING->value);
            } elseif ($upperStatus === 'COMPLETED') {
                $query->where('status', RequestStatus::COMPLETED->value);
            } elseif ($upperStatus === 'REJECTED') {
                $query->where('status', RequestStatus::REJECTED->value);
            } else {
                $query->where('status', $status);
            }
        }

        if ($search) {
            $query->where(function ($q) use ($search) {
                $q->where('purpose', 'like', '%' . $search . '%')
                  ->orWhere('destination_city', 'like', '%' . $search . '%')
                  ->orWhere('destination_place', 'like', '%' . $search . '%');
            });
        }

        $requests = $query->orderBy('created_at', 'desc')->paginate($perPage);

        return response()->json([
            'status'     => 'success',
            'data'       => RequestResource::collection($requests->items()),
            'pagination' => [
                'total'        => $requests->total(),
                'per_page'     => $requests->perPage(),
                'current_page' => $requests->currentPage(),
                'last_page'    => $requests->lastPage(),
                'from'         => $requests->firstItem(),
                'to'           => $requests->lastItem(),
            ],
        ], 200);
    }

    public function store(StoreRequestRequest $request, CreateRequestAction $action): JsonResponse
    {
        try {
            $data = $request->validated();

            if ($request->hasFile('itinerary_file')) {
                $filePath = $this->storePublicFileSafely($request->file('itinerary_file'), 'itinerary_files');
                if ($filePath) {
                    $data['itinerary_file_path'] = $filePath;
                }
            }

            if (isset($data['passengers']) && is_string($data['passengers'])) {
                $data['passengers'] = json_decode($data['passengers'], true);
            }

            if (isset($data['itineraries']) && is_string($data['itineraries'])) {
                $data['itineraries'] = json_decode($data['itineraries'], true);
            }

            $newRequest = $action->execute($data);

            return response()->json([
                'status'  => 'success',
                'message' => 'Permintaan berhasil diajukan',
                'data'    => new RequestResource($newRequest->load([
                    'user',
                    'passengers.department',
                    'itineraries.driver',
                    'itineraries.vehicle',
                    'operationalTrips.driver',
                    'operationalTrips.vehicle',
                    'assignments.driver',
                    'approvals.approver',
                    'driver',
                    'vehicle',
                    'operationalTrip.driver',
                    'operationalTrip.vehicle',
                ])),
            ], 201);
        } catch (\Throwable $e) {
            return response()->json([
                'status'  => 'error',
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    public function show(VehicleRequest $vehicleRequest): JsonResponse
    {
        $user = Auth::user();
        if ($user->hasRoleDirect('Approver') && !$user->hasRoleDirect('Admin')) {
            if ($user->isHrGaHead() && in_array($vehicleRequest->status, [
                RequestStatus::APPROVED_DEPARTMENT,
                RequestStatus::APPROVED_HRD,
                RequestStatus::APPROVED_HRD_GA,
                RequestStatus::WAITING_DRIVER,
                RequestStatus::DRIVER_ASSIGNED,
                RequestStatus::ON_GOING,
                RequestStatus::COMPLETED,
            ], true)) {
                // HRD&GA head can view requests after department approval for assignment flow.
            } elseif (!in_array($vehicleRequest->department_id, $user->departmentGroup(), true)) {
                return response()->json(['status' => 'error', 'message' => 'Unauthorized. Request tidak berasal dari departemen Anda.'], 403);
            }
        } elseif (
            Auth::id() !== $vehicleRequest->user_id && 
            !$user->hasRoleDirect('Admin') && 
            !$user->isHrGaHead() && 
            !$user->hasRoleDirect('GA') && 
            !$user->hasRoleDirect(['Driver Coordinator', 'driver coordinator']) &&
            !$user->hasRoleDirect('Security') && 
            !$user->hasPermissionDirect('view-all-requests') &&
            !$user->hasPermissionDirect('view-operational-history') &&
            $vehicleRequest->driver_id !== $user->id && 
            $vehicleRequest->return_driver_id !== $user->id && 
            $vehicleRequest->operationalTrip?->driver_id !== $user->id &&
            !$vehicleRequest->assignments()->where('driver_id', $user->id)->exists() &&
            !$vehicleRequest->itineraries()->where('driver_id', $user->id)->exists() &&
            !$vehicleRequest->passengers()->where('user_id', $user->id)->exists()
        ) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized'], 403);
        }

        $vehicleRequest->load([
            'user',
            'department',
            'approvals.approver',
            'operationalTrip.vehicle',
            'operationalTrip.driver',
            'operationalTrips.driver',
            'operationalTrips.vehicle',
            'assignments.driver',
            'passengers.department',
            'driver',
            'vehicle',
            'returnDriver',
            'returnVehicle',
            'itineraries.driver',
            'itineraries.vehicle',
        ]);

        return response()->json([
            'status' => 'success',
            'data'   => new RequestResource($vehicleRequest),
        ], 200);
    }

    public function update(UpdateRequestRequest $request, VehicleRequest $vehicleRequest): JsonResponse
    {
        if ($vehicleRequest->status !== RequestStatus::SUBMITTED) {
            return response()->json(['status' => 'error', 'message' => 'Hanya dapat mengubah request yang baru diajukan (submitted)'], 422);
        }

        $validated = $request->validated();
        
        // Extract passengers from validated data if present
        $passengers = $validated['passengers'] ?? null;
        unset($validated['passengers']);

        // Validate passenger conflicts before saving changes
        if ($passengers !== null) {
            try {
                CreateRequestAction::validatePassengerConflicts(
                    $passengers,
                    (string) ($validated['start_time'] ?? $vehicleRequest->start_time),
                    $validated['end_time'] ?? ($vehicleRequest->end_time ? (string) $vehicleRequest->end_time : null),
                    (int) $vehicleRequest->id,
                    isset($validated['estimated_duration'])
                        ? (int) $validated['estimated_duration']
                        : ($vehicleRequest->estimated_duration ? (int) $vehicleRequest->estimated_duration : null)
                );
            } catch (\Throwable $e) {
                return response()->json([
                    'status'  => 'error',
                    'message' => $e->getMessage(),
                ], 422);
            }
        }

        // Update request
        $vehicleRequest->update($validated);

        // Update passengers if provided
        if ($passengers !== null) {
             // Delete old passengers and create new ones
             $vehicleRequest->passengers()->delete();
             $picIdx = -1;
             foreach ($passengers as $idx => $passengerData) {
                 if (!empty($passengerData['is_pic']) && filter_var($passengerData['is_pic'], FILTER_VALIDATE_BOOLEAN)) {
                     $picIdx = $idx;
                     break;
                 }
             }
             if ($picIdx === -1) {
                 $picIdx = 0;
             }

             foreach ($passengers as $idx => $passengerData) {
                 $userId = $passengerData['user_id'] ?? null;
                 if (!$userId && !empty($passengerData['name'])) {
                     $resolved = \App\Models\User::where('name', trim($passengerData['name']))->first();
                     if ($resolved) {
                         $userId = $resolved->id;
                     }
                 }
                 \App\Models\Passenger::create([
                     'request_id' => $vehicleRequest->id,
                     'name' => $passengerData['name'],
                     'department_id' => $passengerData['department_id'] ?? null,
                     'user_id' => $userId,
                     'is_pic' => ($idx === $picIdx),
                 ]);
             }
        }

        return response()->json([
            'status'  => 'success',
            'message' => 'Permintaan berhasil diperbarui',
            'data'    => new RequestResource($vehicleRequest->fresh(['user', 'passengers.department', 'operationalTrips.driver', 'operationalTrips.vehicle', 'assignments.driver', 'approvals.approver', 'driver', 'vehicle', 'itineraries.driver', 'itineraries.vehicle', 'operationalTrip.driver', 'operationalTrip.vehicle'])),
        ], 200);
    }

    public function destroy(\Illuminate\Http\Request $httpRequest, VehicleRequest $vehicleRequest): JsonResponse
    {
        $user = Auth::user();
        $isOwner = (int) $vehicleRequest->user_id === (int) $user->id
            || $vehicleRequest->passengers()->where('user_id', $user->id)->exists();
        $deptGroup = method_exists($user, 'departmentGroup') ? ($user->departmentGroup() ?? [(int) $user->department_id]) : [(int) $user->department_id];
        $isSameDept = in_array((int) $vehicleRequest->department_id, $deptGroup, true);
        $isAuthorized = $isOwner || $isSameDept || $user->hasRoleDirect(['Admin', 'GA', 'Employee', 'admin', 'ga', 'employee', 'Approver', 'approver']) || $user->isHrGaHead();

        if (!$isAuthorized) {
            return response()->json([
                'status' => 'error',
                'message' => 'Hanya pemohon atau Administrator yang dapat membatalkan request ini'
            ], 403);
        }

        // Allow deleting requests unless they are already in progress (on_going) or completed
        $rawStatus = is_object($vehicleRequest->status) ? $vehicleRequest->status->value : $vehicleRequest->status;
        if (in_array(strtolower((string)$rawStatus), ['on_going', 'completed'], true)) {
            return response()->json([
                'status' => 'error', 
                'message' => 'Tidak dapat membatalkan request yang sedang berjalan atau sudah selesai'
            ], 422);
        }

        // Resolve cancellation reason from input, json, query, notes, or fallback default
        $reason = $httpRequest->input('rejected_reason') 
            ?? $httpRequest->json('rejected_reason') 
            ?? $httpRequest->input('notes') 
            ?? $httpRequest->json('notes') 
            ?? $httpRequest->query('rejected_reason');

        if (empty($reason) || strlen(trim((string)$reason)) < 3) {
            $reason = 'Dibatalkan oleh pemohon / koordinator';
        }

        try {
            \Illuminate\Support\Facades\DB::transaction(function () use ($vehicleRequest, $reason) {
                // Restore driver availability status if assigned
                if ($vehicleRequest->driver) {
                    $vehicleRequest->driver->update(['availability_status' => 'available']);
                }

                if ($vehicleRequest->relationLoaded('itineraries') || $vehicleRequest->itineraries()->exists()) {
                    foreach ($vehicleRequest->itineraries as $itinerary) {
                        if ($itinerary->driver) {
                            $itinerary->driver->update(['availability_status' => 'available']);
                        }
                    }
                    $vehicleRequest->itineraries()->update(['status' => 'cancelled']);
                }

                // Delete assignments through Eloquent to trigger observers and restore driver status
                foreach ($vehicleRequest->assignments as $assignment) {
                    if ($assignment->driver) {
                        $assignment->driver->update(['availability_status' => 'available']);
                    }
                    $assignment->delete();
                }

                // Delete operational trips and restore driver status
                foreach ($vehicleRequest->operationalTrips as $trip) {
                    if ($trip->driver) {
                        $trip->driver->update(['availability_status' => 'available']);
                    }
                    $trip->delete();
                }

                $updateData = [
                    'status'          => RequestStatus::CANCELLED->value,
                    'rejected_reason' => $reason,
                ];

                if (\Illuminate\Support\Facades\Schema::hasColumn('requests', 'cancelled_by')) {
                    $updateData['cancelled_by'] = \Illuminate\Support\Facades\Auth::id();
                }

                $vehicleRequest->update($updateData);
            });

            // Trigger safe email notification for cancellation
            try {
                \App\Services\EmailNotificationService::sendRequestCancelled($vehicleRequest->fresh(['user', 'department', 'assignments.driver']), $reason);
            } catch (\Throwable $mailErr) {
                \Illuminate\Support\Facades\Log::warning('Failed sending cancellation email: ' . $mailErr->getMessage());
            }

            return response()->json(['status' => 'success', 'message' => 'Permintaan berhasil dibatalkan'], 200);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('Error cancelling request: ' . $e->getMessage(), ['exception' => $e]);
            return response()->json([
                'status' => 'error',
                'message' => 'Gagal membatalkan permintaan: ' . $e->getMessage()
            ], 500);
        }
    }

    public function approve(Request $request, VehicleRequest $vehicleRequest, ApproveRequestAction $action): JsonResponse
    {
        // Check authorization using policy
        if (!Auth::user()->can('approve', $vehicleRequest)) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Anda tidak berhak untuk approve request ini. Pastikan departemen Anda sama dan Anda adalah Kepala Departemen.'
            ], 403);
        }

        $request->validate([
            'role'             => 'nullable|string|in:dept_head,hrd_head,admin,coordinator,ga_final',
            'stage'            => 'nullable|string|in:dept_head,coordinator,hrd_head,ga_final,all',
            'notes'            => 'nullable|string',
            'approved_by_name' => 'nullable|string|max:255',
            'driver_id'        => 'nullable|integer',
            'vehicle_id'       => 'nullable|integer',
        ]);

        $statusStr = $vehicleRequest->status instanceof RequestStatus ? $vehicleRequest->status->value : (string) $vehicleRequest->status;
        $user = Auth::user();
        $isAdmin = $user && $user->hasRoleDirect('Admin');

        $stage = $request->input('stage');
        $role = $request->input('role');

        if (!$role) {
            if ($stage === 'dept_head') {
                $role = 'dept_head';
            } elseif ($stage === 'hrd_head' || $stage === 'ga_final') {
                $role = 'hrd_head';
            } else {
                $role = match($statusStr) {
                    RequestStatus::SUBMITTED->value           => 'dept_head',
                    RequestStatus::APPROVED_DEPARTMENT->value => ($isAdmin && !$request->filled('driver_id') && !$vehicleRequest->driver_id ? 'dept_head' : 'hrd_head'),
                    RequestStatus::ASSIGNED_BY_GA->value      => 'hrd_head',
                    default => null,
                };
            }
        }

        if (!$role && $isAdmin) {
            $role = 'admin';
        }

        if (!$role) {
            return response()->json(['status' => 'error', 'message' => 'Request tidak dapat disetujui pada status ini'], 422);
        }

        try {
            $options = [];
            if ($request->filled('driver_id')) {
                $options['driver_id'] = (int) $request->input('driver_id');
            }
            if ($request->filled('vehicle_id')) {
                $options['vehicle_id'] = (int) $request->input('vehicle_id');
            }

            $updatedRequest = $action->execute(
                $vehicleRequest,
                $role,
                'approved',
                $request->input('notes'),
                $request->input('approved_by_name'),
                $options
            );
            
            return response()->json([
                'status'  => 'success',
                'message' => 'Permintaan berhasil disetujui',
                'data'    => new RequestResource($updatedRequest->fresh(['user', 'approvals.approver', 'operationalTrips.driver', 'operationalTrips.vehicle', 'assignments.driver', 'passengers.department', 'driver', 'vehicle', 'itineraries.driver', 'itineraries.vehicle', 'operationalTrip.driver', 'operationalTrip.vehicle'])),
            ], 200);
        } catch (\Throwable $e) {
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 422);
        }
    }

    public function reject(Request $request, VehicleRequest $vehicleRequest, ApproveRequestAction $action): JsonResponse
    {
        // Check authorization using policy
        if (!Auth::user()->can('reject', $vehicleRequest)) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Anda tidak berhak untuk reject request ini. Pastikan departemen Anda sama dan Anda adalah Kepala Departemen.'
            ], 403);
        }

        $request->validate([
            'role'  => 'nullable|in:dept_head,hrd_head',
            'notes' => 'required|string'
        ]);

        $statusStr = $vehicleRequest->status instanceof RequestStatus ? $vehicleRequest->status->value : (string) $vehicleRequest->status;
        $role = $request->input('role') ?? match($statusStr) {
            RequestStatus::SUBMITTED->value           => 'dept_head',
            RequestStatus::APPROVED_DEPARTMENT->value => 'hrd_head',
            RequestStatus::ASSIGNED_BY_GA->value      => 'hrd_head',
            default => null,
        };

        if (!$role) {
            return response()->json(['status' => 'error', 'message' => 'Request tidak dapat ditolak pada status ini'], 422);
        }

        try {
            $updatedRequest = $action->execute($vehicleRequest, $role, 'rejected', $request->input('notes'));
            
            return response()->json([
                'status'  => 'success',
                'message' => 'Permintaan berhasil ditolak',
                'data'    => new RequestResource($updatedRequest->fresh(['user', 'approvals.approver', 'operationalTrips.driver', 'operationalTrips.vehicle', 'assignments.driver', 'passengers.department', 'driver', 'vehicle', 'itineraries.driver', 'itineraries.vehicle', 'operationalTrip.driver', 'operationalTrip.vehicle'])),
            ], 200);
        } catch (\Throwable $e) {
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 422);
        }
    }

    public function recordStartKm(Request $httpRequest, VehicleRequest $vehicleRequest): JsonResponse
    {
        $user = Auth::user();

        // Check authorization:
        $isAssigned = $vehicleRequest->driver_id === $user->id ||
            $vehicleRequest->return_driver_id === $user->id ||
            $vehicleRequest->operationalTrip?->driver_id === $user->id ||
            $vehicleRequest->assignments()->where('driver_id', $user->id)->exists() ||
            \App\Models\OperationalTrip::where('request_id', $vehicleRequest->id)->where('driver_id', $user->id)->exists() ||
            \App\Models\RequestItinerary::where('request_id', $vehicleRequest->id)->where('driver_id', $user->id)->exists();

        if (!$isAssigned && !$user->hasRoleDirect('Admin') && !$user->isHrGaHead() && !$user->hasRoleDirect('GA')) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized. Hanya driver yang ditugaskan atau Admin/GA yang dapat mencatat KM Awal.'], 403);
        }

        $validated = $httpRequest->validate([
            'start_km' => 'required|integer|min:0',
        ]);

        $startKm = (int) $validated['start_km'];

        // Retrieve assigned vehicle to validate against odometer
        $trips = \App\Models\OperationalTrip::where('request_id', $vehicleRequest->id)->get();
        $myTrip = $trips->firstWhere('driver_id', $user->id) ?? $trips->first();

        $vehicle = null;
        if ($vehicleRequest->trip_mode === 'split_drop_pickup' && (int)$user->id === (int)$vehicleRequest->return_driver_id) {
            $vehicle = $vehicleRequest->returnVehicle 
                ?? ($vehicleRequest->return_vehicle_id ? \App\Models\Vehicle::find($vehicleRequest->return_vehicle_id) : null)
                ?? $myTrip?->vehicle;
        } else {
            $vehicle = $myTrip?->vehicle 
                ?? $vehicleRequest->vehicle 
                ?? ($vehicleRequest->vehicle_id ? \App\Models\Vehicle::find($vehicleRequest->vehicle_id) : null);
        }

        if (!$vehicle && $vehicleRequest->itineraries()->exists()) {
            $activeIt = $vehicleRequest->itineraries()
                ->where(function($q) use ($user) {
                    $q->where('driver_id', $user->id)->orWhereNull('driver_id');
                })
                ->whereIn('status', ['pending', 'assigned', 'on_going'])
                ->orderBy('date', 'asc')
                ->first();
            $vehicle = $activeIt?->vehicle;
        }

        // Enforce validation: Check if vehicle or driver is locked by an uncompleted previous trip
        $lockInfo = \App\Services\TripAvailabilityGuardService::getLockForRequest($vehicleRequest, $user->id);
        if ($lockInfo && !empty($lockInfo['is_locked'])) {
            return response()->json([
                'status'  => 'error',
                'message' => $lockInfo['message']
            ], 422);
        }

        // Enforce validation: KM Awal cannot be less than the vehicle's last recorded odometer
        if ($vehicle && $vehicle->odometer !== null && $vehicle->odometer > 0) {
            if ($startKm < $vehicle->odometer) {
                return response()->json([
                    'status'  => 'error',
                    'message' => 'KM Awal (' . number_format($startKm, 0, ',', '.') . ' KM) tidak boleh lebih kecil dari Odometer terakhir kendaraan (' . number_format($vehicle->odometer, 0, ',', '.') . ' KM).'
                ], 422);
            }
        }

        \Illuminate\Support\Facades\DB::transaction(function () use ($vehicleRequest, $user, $startKm, $myTrip, $vehicle) {
            if ($vehicleRequest->trip_mode === 'split_drop_pickup') {
                $isDepartureDriver = ((int)$user->id === (int)$vehicleRequest->driver_id);
                $isReturnDriver = ((int)$user->id === (int)$vehicleRequest->return_driver_id);
                $isDepartureDone = !empty($vehicleRequest->departure_checked_in_at);

                if (!$isDepartureDone || ($isDepartureDriver && !$isReturnDriver)) {
                    $vehicleRequest->update([
                        'departure_start_km' => $startKm,
                        'start_km'           => $startKm,
                    ]);
                    if ($vehicleRequest->pool_group_id) {
                        VehicleRequest::where('pool_group_id', $vehicleRequest->pool_group_id)
                            ->where('id', '!=', $vehicleRequest->id)
                            ->whereNull('departure_checked_out_at')
                            ->whereNull('security_checked_out_at')
                            ->update([
                                'departure_start_km' => $startKm,
                                'start_km'           => $startKm,
                            ]);
                    }
                    if ($myTrip) {
                        $myTrip->update(['start_km' => $startKm]);
                    }
                    if ($vehicleRequest->vehicle && ($vehicleRequest->vehicle->odometer === null || $startKm >= $vehicleRequest->vehicle->odometer)) {
                        $vehicleRequest->vehicle->update(['odometer' => $startKm]);
                    }
                } else {
                    $vehicleRequest->update([
                        'return_start_km' => $startKm,
                    ]);
                    if ($myTrip) {
                        $myTrip->update(['start_km' => $startKm]);
                    }
                    $retVeh = $vehicleRequest->returnVehicle ?? $vehicle;
                    if ($retVeh && ($retVeh->odometer === null || $startKm >= $retVeh->odometer)) {
                        $retVeh->update(['odometer' => $startKm]);
                    }
                }
            } else {
                // Update request start_km
                $vehicleRequest->update(['start_km' => $startKm]);

                if ($vehicleRequest->pool_group_id) {
                    VehicleRequest::where('pool_group_id', $vehicleRequest->pool_group_id)
                        ->where('id', '!=', $vehicleRequest->id)
                        ->whereNull('departure_checked_out_at')
                        ->whereNull('security_checked_out_at')
                        ->update([
                            'departure_start_km' => $startKm,
                            'start_km'           => $startKm,
                        ]);
                }

                // Update operational trip for this driver
                if ($myTrip) {
                    $myTrip->update(['start_km' => $startKm]);
                    if ($myTrip->vehicle && ($myTrip->vehicle->odometer === null || $startKm >= $myTrip->vehicle->odometer)) {
                        $myTrip->vehicle->update(['odometer' => $startKm]);
                    }
                }

                // Update active itinerary if present
                if ($vehicleRequest->itineraries()->exists()) {
                    $activeIt = $vehicleRequest->itineraries()
                        ->where(function($q) use ($user) {
                            $q->where('driver_id', $user->id)->orWhereNull('driver_id');
                        })
                        ->whereIn('status', ['pending', 'assigned', 'on_going'])
                        ->orderBy('date', 'asc')
                        ->first();
                    if ($activeIt) {
                        $activeIt->update(['start_km' => $startKm]);
                        if ($activeIt->vehicle && ($activeIt->vehicle->odometer === null || $startKm >= $activeIt->vehicle->odometer)) {
                            $activeIt->vehicle->update(['odometer' => $startKm]);
                        }
                    }
                }

                // Update request vehicle odometer if available
                if ($vehicleRequest->vehicle && ($vehicleRequest->vehicle->odometer === null || $startKm >= $vehicleRequest->vehicle->odometer)) {
                    $vehicleRequest->vehicle->update(['odometer' => $startKm]);
                } elseif ($vehicle && ($vehicle->odometer === null || $startKm >= $vehicle->odometer)) {
                    $vehicle->update(['odometer' => $startKm]);
                }
            }
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Kilometer awal berhasil disimpan',
            'data' => new RequestResource($vehicleRequest->fresh([
                'user', 'approvals.approver', 'operationalTrip.vehicle', 'operationalTrip.driver',
                'operationalTrips.driver', 'operationalTrips.vehicle', 'assignments.driver',
                'passengers.department', 'driver', 'vehicle', 'returnDriver', 'returnVehicle',
                'itineraries.driver', 'itineraries.vehicle'
            ])),
        ], 200);
    }

    public function recordEndKm(Request $httpRequest, VehicleRequest $vehicleRequest): JsonResponse
    {
        $user = Auth::user();

        // Check authorization:
        $isAssigned = $vehicleRequest->driver_id === $user->id ||
            $vehicleRequest->return_driver_id === $user->id ||
            $vehicleRequest->operationalTrip?->driver_id === $user->id ||
            $vehicleRequest->assignments()->where('driver_id', $user->id)->exists() ||
            \App\Models\OperationalTrip::where('request_id', $vehicleRequest->id)->where('driver_id', $user->id)->exists() ||
            \App\Models\RequestItinerary::where('request_id', $vehicleRequest->id)->where('driver_id', $user->id)->exists();

        if (!$isAssigned && !$user->hasRoleDirect('Admin') && !$user->isHrGaHead() && !$user->hasRoleDirect('GA')) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized. Hanya driver yang ditugaskan atau Admin/GA yang dapat mencatat KM Akhir.'], 403);
        }

        $validated = $httpRequest->validate([
            'end_km' => 'required|integer|min:0',
        ]);

        $endKm = (int) $validated['end_km'];

        // Retrieve assigned vehicle and trip to validate start_km
        $trips = \App\Models\OperationalTrip::where('request_id', $vehicleRequest->id)->get();
        $myTrip = $trips->firstWhere('driver_id', $user->id) ?? $trips->first();

        $vehicle = null;
        if ($vehicleRequest->trip_mode === 'split_drop_pickup' && (int)$user->id === (int)$vehicleRequest->return_driver_id) {
            $vehicle = $vehicleRequest->returnVehicle 
                ?? ($vehicleRequest->return_vehicle_id ? \App\Models\Vehicle::find($vehicleRequest->return_vehicle_id) : null)
                ?? $myTrip?->vehicle;
            $stKm = $vehicleRequest->return_start_km ?? $myTrip?->start_km ?? 0;
        } else {
            $vehicle = $myTrip?->vehicle 
                ?? $vehicleRequest->vehicle 
                ?? ($vehicleRequest->vehicle_id ? \App\Models\Vehicle::find($vehicleRequest->vehicle_id) : null);
            $stKm = ($vehicleRequest->trip_mode === 'split_drop_pickup')
                ? ($vehicleRequest->departure_start_km ?? $vehicleRequest->start_km ?? 0)
                : ($myTrip?->start_km ?? $vehicleRequest->start_km ?? 0);
        }

        $activeIt = null;
        if ($vehicleRequest->itineraries()->exists()) {
            $activeIt = $vehicleRequest->itineraries()
                ->where(function($q) use ($user) {
                    $q->where('driver_id', $user->id)->orWhereNull('driver_id');
                })
                ->whereIn('status', ['pending', 'assigned', 'on_going'])
                ->orderBy('date', 'asc')
                ->first();
            if ($activeIt) {
                if ($activeIt->start_km) {
                    $stKm = $activeIt->start_km;
                }
                if ($activeIt->vehicle) {
                    $vehicle = $activeIt->vehicle;
                }
            }
        }

        if ($stKm > 0 && $endKm < $stKm) {
            return response()->json([
                'status'  => 'error',
                'message' => 'KM Akhir (' . number_format($endKm, 0, ',', '.') . ' KM) tidak boleh lebih kecil dari KM Awal (' . number_format($stKm, 0, ',', '.') . ' KM).'
            ], 422);
        }

        $diffKm = $endKm - $stKm;
        $forceConfirm = $httpRequest->boolean('force_confirm');
        if ($stKm > 0 && $diffKm > 1000 && !$forceConfirm) {
            return response()->json([
                'status'               => 'error',
                'require_confirmation' => true,
                'diff_km'              => $diffKm,
                'message'              => 'Jarak tempuh terdeteksi sangat tinggi (+' . number_format($diffKm, 0, ',', '.') . ' KM). Harap periksa kembali apakah angka spidometer ini sudah benar dan bukan salah ketik.',
            ], 422);
        }

        $totKm = max(0, $endKm - $stKm);
        $isSecurityCheckedIn = !empty($vehicleRequest->security_checked_in_at) || ($myTrip && !empty($myTrip->security_checked_in_at));

        \Illuminate\Support\Facades\DB::transaction(function () use ($vehicleRequest, $user, $endKm, $totKm, $myTrip, $vehicle, $activeIt, $isSecurityCheckedIn) {
            if ($vehicleRequest->trip_mode === 'split_drop_pickup') {
                $isDepartureDriver = ((int)$user->id === (int)$vehicleRequest->driver_id);
                $isReturnDriver = ((int)$user->id === (int)$vehicleRequest->return_driver_id);
                $isDepartureDone = !empty($vehicleRequest->departure_checked_in_at);

                if (!$isDepartureDone || ($isDepartureDriver && !$isReturnDriver)) {
                    // Sesi 1: Antar
                    $depStartKm = $vehicleRequest->departure_start_km ?? $vehicleRequest->start_km ?? 0;
                    $depEffectiveEndKm = $endKm;
                    $depTotKm = max(0, $depEffectiveEndKm - $depStartKm);

                    $reqUpdates = [
                        'departure_end_km'   => $depEffectiveEndKm,
                        'departure_total_km' => $depTotKm,
                        'status'             => RequestStatus::DRIVER_ASSIGNED,
                    ];
                    $vehicleRequest->update($reqUpdates);

                    if ($myTrip) {
                        $myTrip->update([
                            'end_km'       => $endKm,
                            'total_km'     => $depTotKm,
                            'status'       => 'completed',
                            'end_datetime' => now(),
                        ]);
                    }

                    if ($vehicle) {
                        $vehicle->update([
                            'status'   => 'Available',
                            'odometer' => $depEffectiveEndKm,
                        ]);
                    }
                    \App\Services\DriverTaskQueueService::restorePendingDriverDuty($user->id);

                    return;
                } else {
                    // Sesi 2: Jemput
                    $retStartKm = $vehicleRequest->return_start_km ?? 0;
                    $retEffectiveEndKm = $endKm;
                    $retTotKm = max(0, $retEffectiveEndKm - $retStartKm);
                    $totalKmCombined = ($vehicleRequest->departure_total_km ?? 0) + $retTotKm;

                    $reqUpdates = [
                        'return_end_km'   => $retEffectiveEndKm,
                        'return_total_km' => $retTotKm,
                        'end_km'          => $retEffectiveEndKm,
                        'total_km'        => $totalKmCombined,
                        'status'          => RequestStatus::COMPLETED,
                        'completed_at'    => now(),
                    ];
                    $vehicleRequest->update($reqUpdates);

                    if ($myTrip) {
                        $myTrip->update([
                            'end_km'       => $endKm,
                            'total_km'     => $retTotKm,
                            'status'       => 'completed',
                            'end_datetime' => now(),
                        ]);
                    }

                    if ($vehicle) {
                        $vehicle->update([
                            'status'   => 'Available',
                            'odometer' => $retEffectiveEndKm,
                        ]);
                    }
                    \App\Services\DriverTaskQueueService::restorePendingDriverDuty($user->id);

                    return;
                }
            }

            $reqUpdates = [
                'end_km'   => $endKm,
                'total_km' => $totKm,
            ];
            // If security already checked in gate, check if all operational trips are completed
            if ($isSecurityCheckedIn) {
                $otherTripsPending = false;
                if ($myTrip) {
                    $otherTripsPending = \App\Models\OperationalTrip::where('request_id', $vehicleRequest->id)
                        ->where('id', '!=', $myTrip->id)
                        ->where('status', '!=', 'completed')
                        ->exists();
                }

                if (!$otherTripsPending) {
                    $reqUpdates['status'] = RequestStatus::COMPLETED;
                    $reqUpdates['completed_at'] = now();
                }
            }
            $vehicleRequest->update($reqUpdates);

            if ($myTrip) {
                $tripUpdates = [
                    'end_km'   => $endKm,
                    'total_km' => $totKm,
                ];
                if ($isSecurityCheckedIn) {
                    $tripUpdates['status'] = 'completed';
                    $tripUpdates['end_datetime'] = now();
                }
                $myTrip->update($tripUpdates);
            }

            if ($activeIt) {
                $itUpdates = [
                    'end_km'   => $endKm,
                    'total_km' => $totKm,
                ];
                if ($isSecurityCheckedIn) {
                    if ($activeIt->morning_status === 'on_going') {
                        $itUpdates['morning_status'] = 'completed';
                    }
                    if ($activeIt->afternoon_status === 'on_going' || empty($activeIt->afternoon_destination)) {
                        $itUpdates['afternoon_status'] = 'completed';
                        $itUpdates['status'] = 'completed';
                    }
                }
                $activeIt->update($itUpdates);
            }

            // If security already checked in gate, update vehicle odometer and release!
            if ($isSecurityCheckedIn) {
                if ($myTrip && $myTrip->vehicle) {
                    $myTrip->vehicle->update([
                        'status'   => 'Available',
                        'odometer' => $endKm,
                    ]);
                } elseif ($vehicle) {
                    $vehicle->update([
                        'status'   => 'Available',
                        'odometer' => $endKm,
                    ]);
                }

                if ($myTrip && $myTrip->driver_id) {
                    \App\Services\DriverTaskQueueService::restorePendingDriverDuty($myTrip->driver_id);
                } elseif ($vehicleRequest->driver_id) {
                    \App\Services\DriverTaskQueueService::restorePendingDriverDuty($vehicleRequest->driver_id);
                }
            }

            // Sync pooled siblings (same pool_group_id & driver) when driver records end_km
            if ($vehicleRequest->pool_group_id) {
                $otherPooledReqs = VehicleRequest::where('pool_group_id', $vehicleRequest->pool_group_id)
                    ->where('id', '!=', $vehicleRequest->id)
                    ->whereNotIn('status', [RequestStatus::CANCELLED, RequestStatus::REJECTED])
                    ->get();

                foreach ($otherPooledReqs as $otherReq) {
                    if ($otherReq->driver_id != $vehicleRequest->driver_id) {
                        continue;
                    }
                    $otherStartKm = (int) ($otherReq->start_km ?? $vehicleRequest->start_km ?? 0);
                    $otherTotalKm = $otherStartKm > 0 ? max(0, $endKm - $otherStartKm) : 0;
                    $otherUpdates = [
                        'end_km'   => $endKm,
                        'total_km' => $otherTotalKm,
                    ];
                    if ($otherReq->start_km === null && $otherStartKm > 0) {
                        $otherUpdates['start_km'] = $otherStartKm;
                    }
                    if ($isSecurityCheckedIn) {
                        $otherUpdates['status'] = RequestStatus::COMPLETED;
                        $otherUpdates['completed_at'] = $otherReq->completed_at ?? now();
                        if (!$otherReq->security_checked_in_at) {
                            $otherUpdates['security_checked_in_at'] = $vehicleRequest->security_checked_in_at ?? now();
                            $otherUpdates['security_checkin_by'] = $vehicleRequest->security_checkin_by ?? $user->name;
                            $otherUpdates['security_checkin_notes'] = $vehicleRequest->security_checkin_notes;
                        }
                    }
                    $otherReq->update($otherUpdates);

                    if (!$otherReq->is_external) {
                        $otherTrips = \App\Models\OperationalTrip::where('request_id', $otherReq->id)->get();
                        foreach ($otherTrips as $oTrip) {
                            $oStartKm = (int) ($oTrip->start_km ?? $otherStartKm);
                            $oTripUpdates = [
                                'end_km'   => $endKm,
                                'total_km' => $oStartKm > 0 ? max(0, $endKm - $oStartKm) : 0,
                            ];
                            if ($isSecurityCheckedIn) {
                                $oTripUpdates['status'] = 'completed';
                                $oTripUpdates['end_datetime'] = $oTrip->end_datetime ?? now();
                            }
                            $oTrip->update($oTripUpdates);
                        }
                    }
                }
            }
        });

        // Trigger trip completed email if completed
        try {
            if ($vehicleRequest->fresh()->status === RequestStatus::COMPLETED) {
                \App\Services\EmailNotificationService::sendTripCompleted($vehicleRequest);
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning("Failed to send trip completed email for Request #{$vehicleRequest->id}: " . $e->getMessage());
        }

        $msg = $isSecurityCheckedIn 
            ? 'KM Akhir berhasil disimpan. Rangkaian perjalanan telah selesai (COMPLETED).' 
            : 'KM Akhir berhasil disimpan. Silakan tunjukkan QR Code ke petugas Security saat masuk gerbang pabrik.';

        return response()->json([
            'status'  => 'success',
            'message' => $msg,
            'data'    => new RequestResource($vehicleRequest->fresh([
                'user', 'approvals.approver', 'operationalTrip.vehicle', 'operationalTrip.driver',
                'operationalTrips.driver', 'operationalTrips.vehicle', 'assignments.driver',
                'passengers.department', 'driver', 'vehicle', 'itineraries.driver', 'itineraries.vehicle'
            ])),
        ], 200);
    }

    public function start(VehicleRequest $vehicleRequest): JsonResponse
    {
        $user = Auth::user();

        // Authorize:
        if ($vehicleRequest->is_external) {
            if (Auth::id() !== $vehicleRequest->user_id && !$user->hasRoleDirect('Admin') && !$user->isHrGaHead() && !$user->hasRoleDirect('GA')) {
                return response()->json(['status' => 'error', 'message' => 'Unauthorized. Perjalanan pihak ketiga hanya dapat dimulai oleh Requestor yang mengajukan.'], 403);
            }
        } else {
            $isAssigned = $vehicleRequest->driver_id === $user->id ||
                $vehicleRequest->operationalTrip?->driver_id === $user->id ||
                $vehicleRequest->assignments()->where('driver_id', $user->id)->exists() ||
                \App\Models\OperationalTrip::where('request_id', $vehicleRequest->id)->where('driver_id', $user->id)->exists() ||
                \App\Models\RequestItinerary::where('request_id', $vehicleRequest->id)->where('driver_id', $user->id)->exists();

            if (!$isAssigned && !$user->hasRoleDirect('Admin') && !$user->isHrGaHead()) {
                return response()->json(['status' => 'error', 'message' => 'Unauthorized. Hanya driver yang ditugaskan atau Kepala Departemen HRD&GA yang dapat memulai perjalanan.'], 403);
            }
        }

        if ($vehicleRequest->is_external) {
            if ($vehicleRequest->status !== RequestStatus::DRIVER_ASSIGNED) {
                return response()->json(['status' => 'error', 'message' => 'Perjalanan hanya dapat dimulai jika status adalah driver_assigned (siap berangkat).'], 422);
            }
        } else {
            if ($vehicleRequest->status !== RequestStatus::DRIVER_ASSIGNED && $vehicleRequest->status !== RequestStatus::ON_GOING) {
                return response()->json(['status' => 'error', 'message' => 'Perjalanan hanya dapat dimulai jika status adalah driver_assigned atau sedang berjalan.'], 422);
            }

            if (empty($vehicleRequest->driver_id) && empty($vehicleRequest->vehicle_id) && !$vehicleRequest->itineraries()->exists()) {
                return response()->json(['status' => 'error', 'message' => 'Tidak dapat memulai perjalanan tanpa driver atau kendaraan.'], 422);
            }

            $lockInfo = \App\Services\TripAvailabilityGuardService::getLockForRequest($vehicleRequest, $user->id);
            if ($lockInfo && !empty($lockInfo['is_locked'])) {
                return response()->json([
                    'status'  => 'error',
                    'message' => $lockInfo['message']
                ], 422);
            }
        }

        $errorResponse = null;

        \Illuminate\Support\Facades\DB::transaction(function () use ($vehicleRequest, $user, &$errorResponse) {
            $itineraries = $vehicleRequest->itineraries;
            if ($itineraries->isNotEmpty()) {
                // Find the first itinerary for the logged-in driver that is not completed
                $activeItinerary = $itineraries->first(function ($it) use ($user) {
                    return $it->driver_id === $user->id && $it->status !== 'completed';
                });

                if (!$activeItinerary) {
                    $errorResponse = response()->json(['status' => 'error', 'message' => 'Tidak ditemukan jadwal penugasan harian Anda yang aktif untuk permohonan ini.'], 422);
                    return;
                }

                // Check if any previous day itinerary is uncompleted
                $prevUncompletedIt = \App\Models\RequestItinerary::where('request_id', $vehicleRequest->id)
                    ->where('date', '<', $activeItinerary->date->format('Y-m-d'))
                    ->where('status', '!=', 'completed')
                    ->orderBy('date', 'asc')
                    ->first();

                if ($prevUncompletedIt) {
                    $errorResponse = response()->json(['status' => 'error', 'message' => 'Perjalanan hari sebelumnya (' . $prevUncompletedIt->date->format('d-m-Y') . ') belum selesai. Selesaikan perjalanan hari sebelumnya terlebih dahulu.'], 422);
                    return;
                }

                // Determine if we are starting Sesi 1 or Sesi 2
                if ($activeItinerary->morning_status !== 'completed' && $activeItinerary->morning_status !== 'on_going') {
                    $activeItinerary->update([
                        'morning_status' => 'on_going',
                        'morning_checked_out_at' => now(),
                        'morning_checkout_by' => $user->name,
                        'status' => 'on_going',
                    ]);
                } else if ($activeItinerary->morning_status === 'completed' && $activeItinerary->afternoon_status !== 'completed' && $activeItinerary->afternoon_status !== 'on_going') {
                    $activeItinerary->update([
                        'afternoon_status' => 'on_going',
                        'afternoon_checked_out_at' => now(),
                        'afternoon_checkout_by' => $user->name,
                        'status' => 'on_going',
                    ]);
                } else {
                    $errorResponse = response()->json(['status' => 'error', 'message' => 'Sesi perjalanan hari ini sudah dimulai/selesai.'], 422);
                    return;
                }

                // If overall request status is not on_going, set it to on_going
                if ($vehicleRequest->status !== RequestStatus::ON_GOING) {
                    $vehicleRequest->update([
                        'status' => RequestStatus::ON_GOING,
                        'started_at' => now(),
                    ]);
                }

                // Update driver and vehicle availability
                if ($activeItinerary->driver) {
                    $activeItinerary->driver->update(['availability_status' => 'on_trip']);
                }
                if ($activeItinerary->vehicle) {
                    $activeItinerary->vehicle->update(['status' => 'In Use']);
                }
            } else {
                // Regular single-day request
                $vehicleRequest->update([
                    'status' => RequestStatus::ON_GOING,
                    'started_at' => now(),
                ]);

                if (!$vehicleRequest->is_external) {
                    $trips = \App\Models\OperationalTrip::where('request_id', $vehicleRequest->id)->with(['driver', 'vehicle'])->get();
                    foreach ($trips as $trip) {
                        $trip->update(['status' => 'on_going']);
                        if ($trip->driver) {
                            $trip->driver->update(['availability_status' => 'on_trip']);
                        }
                        if ($trip->vehicle) {
                            $trip->vehicle->update(['status' => 'In Use']);
                        }
                    }
                }
            }
        });

        if ($errorResponse) {
            return $errorResponse;
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Perjalanan dimulai',
            'data' => new RequestResource($vehicleRequest->fresh(['user', 'approvals.approver', 'operationalTrip.vehicle', 'operationalTrip.driver', 'operationalTrips.driver', 'operationalTrips.vehicle', 'assignments.driver', 'passengers.department', 'driver', 'vehicle', 'itineraries.driver', 'itineraries.vehicle'])),
        ], 200);
    }

    public function complete(Request $httpRequest, VehicleRequest $vehicleRequest): JsonResponse
    {
        $user = Auth::user();

        // Authorize:
        if ($vehicleRequest->is_external) {
            if (Auth::id() !== $vehicleRequest->user_id && !$user->hasRoleDirect('Admin') && !$user->isHrGaHead() && !$user->hasRoleDirect('GA')) {
                return response()->json(['status' => 'error', 'message' => 'Unauthorized. Perjalanan pihak ketiga hanya dapat diselesaikan oleh Requestor yang mengajukan.'], 403);
            }
        } else {
            $isAssigned = $vehicleRequest->driver_id === $user->id ||
                $vehicleRequest->return_driver_id === $user->id ||
                $vehicleRequest->operationalTrip?->driver_id === $user->id ||
                $vehicleRequest->assignments()->where('driver_id', $user->id)->exists() ||
                \App\Models\OperationalTrip::where('request_id', $vehicleRequest->id)->where('driver_id', $user->id)->exists() ||
                \App\Models\RequestItinerary::where('request_id', $vehicleRequest->id)->where('driver_id', $user->id)->exists();

            if (!$isAssigned && !$user->hasRoleDirect('Admin') && !$user->isHrGaHead() && !$user->hasRoleDirect('GA')) {
                return response()->json(['status' => 'error', 'message' => 'Unauthorized. Hanya driver yang ditugaskan atau Admin/GA yang dapat menyelesaikan perjalanan.'], 403);
            }
        }

        $inputEndKm = $httpRequest->filled('end_km') ? (int) $httpRequest->input('end_km') : null;
        if ($inputEndKm !== null && $inputEndKm < 0) {
            return response()->json(['status' => 'error', 'message' => 'KM Akhir tidak valid.'], 422);
        }

        $stKm = $vehicleRequest->start_km ?? $vehicleRequest->operationalTrip?->start_km ?? 0;
        if ($inputEndKm !== null && $stKm > 0 && $inputEndKm < $stKm) {
            return response()->json([
                'status' => 'error',
                'message' => "KM Akhir (" . number_format($inputEndKm, 0, ',', '.') . ") tidak boleh lebih kecil dari KM Awal (" . number_format($stKm, 0, ',', '.') . ")."
            ], 422);
        }

        if ($inputEndKm !== null && $stKm > 0) {
            $diffKm = $inputEndKm - $stKm;
            $forceConfirm = $httpRequest->boolean('force_confirm');
            if ($diffKm > 1000 && !$forceConfirm) {
                return response()->json([
                    'status'               => 'error',
                    'require_confirmation' => true,
                    'diff_km'              => $diffKm,
                    'message'              => "Jarak tempuh terdeteksi sangat tinggi (+" . number_format($diffKm, 0, ',', '.') . " KM). Harap periksa kembali apakah angka spidometer ini sudah benar dan bukan salah ketik.",
                ], 422);
            }
        }

        $totKm = ($inputEndKm !== null && $stKm > 0) ? max(0, $inputEndKm - $stKm) : null;

        $isExternalOneWay = $vehicleRequest->is_external && ($vehicleRequest->external_trip_type === 'one_way' || !$vehicleRequest->is_return_to_factory);

        if ($isExternalOneWay) {
            $currentStatus = $vehicleRequest->status->value ?? (string)$vehicleRequest->status;
            $isEnRoute = $currentStatus === RequestStatus::ON_GOING->value || $currentStatus === 'on_going' || !empty($vehicleRequest->security_checked_out_at);

            if (!$isEnRoute) {
                return response()->json(['status' => 'error', 'message' => 'Perjalanan sewa eksternal drop-off hanya dapat diselesaikan jika sudah mulai berjalan (on_going) atau telah di-scan keluar oleh security.'], 422);
            }
        } else {
            $currentStatus = $vehicleRequest->status->value ?? (string)$vehicleRequest->status;
            $canComplete = $currentStatus === RequestStatus::ON_GOING->value 
                || $currentStatus === 'on_going' 
                || !empty($vehicleRequest->security_checked_in_at);

            if (!$canComplete) {
                return response()->json(['status' => 'error', 'message' => 'Perjalanan hanya dapat diselesaikan jika sedang berjalan (on_going) atau telah melewati gate masuk security.'], 422);
            }
        }

        $errorResponse = null;

        \Illuminate\Support\Facades\DB::transaction(function () use ($vehicleRequest, $user, $inputEndKm, $totKm, &$errorResponse) {
            $itineraries = $vehicleRequest->itineraries;
            if ($itineraries->isNotEmpty()) {
                // Find the itinerary for the logged-in driver that is currently 'on_going' or checked-in by gate security
                $activeItinerary = $itineraries->first(function ($it) use ($user) {
                    $isDriver = ((int)$it->driver_id === (int)$user->id);
                    $isActive = $it->status === 'on_going' 
                        || $it->morning_status === 'on_going' 
                        || $it->afternoon_status === 'on_going'
                        || ($it->morning_checked_in_at !== null && empty($it->end_km))
                        || ($it->afternoon_checked_in_at !== null && empty($it->end_km))
                        || ($it->security_checked_in_at !== null && empty($it->end_km));
                    return $isDriver && $isActive;
                });

                if (!$activeItinerary) {
                    // Fallback: any active or pending itinerary of this driver that is not yet completed
                    $activeItinerary = $itineraries->first(function ($it) use ($user) {
                        return ((int)$it->driver_id === (int)$user->id) && $it->status !== 'completed';
                    });
                }

                if (!$activeItinerary) {
                    $errorResponse = response()->json(['status' => 'error', 'message' => 'Tidak ditemukan jadwal penugasan harian Anda yang berstatus sedang berjalan atau menunggu KM Akhir.'], 422);
                    return;
                }

                $itUpdateData = [];
                if ($inputEndKm !== null) {
                    $itUpdateData['end_km'] = $inputEndKm;
                    $itUpdateData['total_km'] = $totKm;
                }

                // Determine if we are completing Sesi 1 or Sesi 2
                if ($activeItinerary->morning_status === 'on_going' || ($activeItinerary->morning_checked_in_at !== null && empty($activeItinerary->end_km))) {
                    $itUpdateData['morning_status'] = 'completed';
                    $itUpdateData['morning_checked_in_at'] = $activeItinerary->morning_checked_in_at ?? now();
                    $itUpdateData['morning_checkin_by'] = $activeItinerary->morning_checkin_by ?? $user->name;

                    // If no afternoon destination, complete the itinerary status
                    if (empty($activeItinerary->afternoon_destination)) {
                        $itUpdateData['status'] = 'completed';
                        $itUpdateData['security_checked_in_at'] = $activeItinerary->security_checked_in_at ?? now();
                    }
                } else if ($activeItinerary->afternoon_status === 'on_going' || ($activeItinerary->afternoon_checked_in_at !== null && empty($activeItinerary->end_km))) {
                    $itUpdateData['afternoon_status'] = 'completed';
                    $itUpdateData['afternoon_checked_in_at'] = $activeItinerary->afternoon_checked_in_at ?? now();
                    $itUpdateData['afternoon_checkin_by'] = $activeItinerary->afternoon_checkin_by ?? $user->name;
                    $itUpdateData['status'] = 'completed';
                    $itUpdateData['security_checked_in_at'] = $activeItinerary->security_checked_in_at ?? now();
                } else {
                    $itUpdateData['status'] = 'completed';
                    $itUpdateData['security_checked_in_at'] = $activeItinerary->security_checked_in_at ?? now();
                }

                $activeItinerary->update($itUpdateData);

                // Release driver and vehicle status safely with auto-revert queue check
                if ($activeItinerary->driver_id) {
                    \App\Services\DriverTaskQueueService::restorePendingDriverDuty($activeItinerary->driver_id);
                }
                if ($activeItinerary->vehicle) {
                    $vData = ['status' => 'Available'];
                    if ($inputEndKm !== null) {
                        $vData['odometer'] = $inputEndKm;
                    }
                    $activeItinerary->vehicle->update($vData);
                }

                // Check if ALL itineraries in this request are completed
                $allCompleted = \App\Models\RequestItinerary::where('request_id', $vehicleRequest->id)->where('status', '!=', 'completed')->count() === 0;
                if ($allCompleted) {
                    $reqEndData = [
                        'status' => RequestStatus::COMPLETED,
                        'completed_at' => now(),
                    ];
                    if ($inputEndKm !== null) {
                        $reqEndData['end_km'] = $inputEndKm;
                        $reqEndData['total_km'] = $totKm;
                    }
                    $vehicleRequest->update($reqEndData);
                }
            } elseif ($vehicleRequest->trip_mode === 'split_drop_pickup') {
                $isDepartureDriver = ((int)$user->id === (int)$vehicleRequest->driver_id);
                $isReturnDriver = ((int)$user->id === (int)$vehicleRequest->return_driver_id);
                $isDepartureDone = !empty($vehicleRequest->departure_checked_in_at);

                if (!$isDepartureDone || ($isDepartureDriver && !$isReturnDriver)) {
                    // Sesi 1: Antar
                    $depStartKm = $vehicleRequest->departure_start_km ?? $vehicleRequest->start_km ?? 0;
                    $depEffectiveEndKm = $inputEndKm ?? $depStartKm;
                    $depTotKm = ($inputEndKm !== null && $depStartKm > 0) ? max(0, $depEffectiveEndKm - $depStartKm) : null;

                    $reqUpdates = [
                        'departure_checked_in_at' => $vehicleRequest->departure_checked_in_at ?? now(),
                        'departure_checkin_by'    => $vehicleRequest->departure_checkin_by ?? $user->name,
                        'status'                  => RequestStatus::ON_GOING, // Tetap ON_GOING!
                    ];
                    if ($inputEndKm !== null) {
                        $reqUpdates['departure_end_km']   = $depEffectiveEndKm;
                        $reqUpdates['departure_total_km'] = $depTotKm;
                    }
                    $vehicleRequest->update($reqUpdates);

                    // Update Trip 1
                    $trip1 = \App\Models\OperationalTrip::where('request_id', $vehicleRequest->id)
                        ->where('driver_id', $vehicleRequest->driver_id)
                        ->orderBy('id', 'asc')
                        ->first();
                    if ($trip1) {
                        $trip1->update([
                            'status'                 => 'completed',
                            'security_checked_in_at' => $trip1->security_checked_in_at ?? now(),
                            'end_datetime'           => now(),
                            'end_km'                 => $inputEndKm ?? $trip1->end_km,
                            'total_km'               => $depTotKm ?? $trip1->total_km,
                        ]);
                    }

                    // Release Driver 1 & Mobil 1 ke AVAILABLE
                    if ($vehicleRequest->driver_id) {
                        \App\Services\DriverTaskQueueService::restorePendingDriverDuty($vehicleRequest->driver_id);
                    }
                    if ($vehicleRequest->vehicle) {
                        $vData = ['status' => 'Available'];
                        if ($inputEndKm !== null) {
                            $vData['odometer'] = $depEffectiveEndKm;
                        }
                        $vehicleRequest->vehicle->update($vData);
                    }
                } else {
                    // Sesi 2: Jemput -> RESMI COMPLETED
                    $retStartKm = $vehicleRequest->return_start_km ?? 0;
                    $retEffectiveEndKm = $inputEndKm ?? $retStartKm;
                    $retTotKm = ($inputEndKm !== null && $retStartKm > 0) ? max(0, $retEffectiveEndKm - $retStartKm) : null;
                    $totalKmCombined = ($vehicleRequest->departure_total_km ?? 0) + ($retTotKm ?? 0);

                    $reqUpdates = [
                        'status'                 => RequestStatus::COMPLETED,
                        'completed_at'           => now(),
                        'security_checked_in_at' => $vehicleRequest->security_checked_in_at ?? now(),
                        'security_checkin_by'    => $vehicleRequest->security_checkin_by ?? $user->name,
                        'return_checked_in_at'   => $vehicleRequest->return_checked_in_at ?? now(),
                        'return_checkin_by'      => $vehicleRequest->return_checkin_by ?? $user->name,
                    ];
                    if ($inputEndKm !== null) {
                        $reqUpdates['return_end_km']   = $retEffectiveEndKm;
                        $reqUpdates['return_total_km'] = $retTotKm;
                        $reqUpdates['end_km']          = $retEffectiveEndKm;
                        $reqUpdates['total_km']        = $totalKmCombined;
                    }
                    $vehicleRequest->update($reqUpdates);

                    // Update Trip 2
                    $retDriverId = $vehicleRequest->return_driver_id ?? $vehicleRequest->driver_id;
                    $trip2 = \App\Models\OperationalTrip::where('request_id', $vehicleRequest->id)
                        ->where('driver_id', $retDriverId)
                        ->orderBy('id', 'desc')
                        ->first();
                    if ($trip2) {
                        $trip2->update([
                            'status'                 => 'completed',
                            'security_checked_in_at' => $trip2->security_checked_in_at ?? now(),
                            'end_datetime'           => now(),
                            'end_km'                 => $inputEndKm ?? $trip2->end_km,
                            'total_km'               => $retTotKm ?? $trip2->total_km,
                        ]);
                    }

                    // Release Driver 2 & Mobil 2 ke AVAILABLE
                    if ($retDriverId) {
                        \App\Services\DriverTaskQueueService::restorePendingDriverDuty($retDriverId);
                    }
                    $retVehicle = $vehicleRequest->returnVehicle ?? $vehicleRequest->vehicle;
                    if ($retVehicle) {
                        $vData = ['status' => 'Available'];
                        if ($inputEndKm !== null) {
                            $vData['odometer'] = $retEffectiveEndKm;
                        }
                        $retVehicle->update($vData);
                    }
                }
            } else {
                // Regular single-day request
                $roleLabel = 'Pemohon / Requestor';
                if (Auth::id() !== $vehicleRequest->user_id) {
                    if ($user->hasRoleDirect('Admin') || $user->hasRoleDirect('Superadmin')) {
                        $roleLabel = 'Administrator System';
                    } else if ($user->hasRoleDirect('GA') || $user->isHrGaHead()) {
                        $roleLabel = 'GA Coordinator';
                    }
                }

                $updateData = [
                    'status' => RequestStatus::COMPLETED,
                    'completed_at' => now(),
                ];
                if ($inputEndKm !== null) {
                    $updateData['end_km'] = $inputEndKm;
                    $updateData['total_km'] = $totKm;
                }

                if (!$vehicleRequest->security_checked_in_at) {
                    $updateData['security_checked_in_at'] = now();
                    $updateData['security_checkin_by'] = $user->name . ' (' . $roleLabel . ')';
                    $updateData['security_checkin_notes'] = 'Diselesaikan secara mandiri oleh ' . $roleLabel . ' di lokasi tujuan (Sewa Eksternal / Drop-Off Only)';
                }

                $vehicleRequest->update($updateData);

                if (!$vehicleRequest->is_external) {
                    $trips = \App\Models\OperationalTrip::where('request_id', $vehicleRequest->id)->with(['driver', 'vehicle'])->get();
                    foreach ($trips as $trip) {
                        $tripData = ['status' => 'completed'];
                        if ($inputEndKm !== null) {
                            $tripData['end_km'] = $inputEndKm;
                            $tripData['total_km'] = $totKm;
                        }
                        $trip->update($tripData);
                        if ($trip->driver_id) {
                            \App\Services\DriverTaskQueueService::restorePendingDriverDuty($trip->driver_id);
                        }
                        if ($trip->vehicle) {
                            $vData = ['status' => 'Available'];
                            if ($inputEndKm !== null) {
                                $vData['odometer'] = $inputEndKm;
                            }
                            $trip->vehicle->update($vData);
                        }
                    }

                    if ($vehicleRequest->driver_id) {
                        \App\Services\DriverTaskQueueService::restorePendingDriverDuty($vehicleRequest->driver_id);
                    }
                    if ($vehicleRequest->vehicle) {
                        $vData = ['status' => 'Available'];
                        if ($inputEndKm !== null) {
                            $vData['odometer'] = $inputEndKm;
                        }
                        $vehicleRequest->vehicle->update($vData);
                    }
                }

                // Sync pooled siblings (same pool_group_id & driver) when driver/admin completes trip
                if ($vehicleRequest->pool_group_id) {
                    $otherPooledReqs = VehicleRequest::where('pool_group_id', $vehicleRequest->pool_group_id)
                        ->where('id', '!=', $vehicleRequest->id)
                        ->whereNotIn('status', [RequestStatus::CANCELLED, RequestStatus::REJECTED])
                        ->get();

                    foreach ($otherPooledReqs as $otherReq) {
                        if ($otherReq->driver_id != $vehicleRequest->driver_id) {
                            continue;
                        }
                        $otherStartKm = (int) ($otherReq->start_km ?? $vehicleRequest->start_km ?? 0);
                        $otherUpdates = [
                            'status'       => RequestStatus::COMPLETED,
                            'completed_at' => $otherReq->completed_at ?? now(),
                        ];
                        if ($inputEndKm !== null) {
                            $otherUpdates['end_km'] = $inputEndKm;
                            $otherUpdates['total_km'] = $otherStartKm > 0 ? max(0, $inputEndKm - $otherStartKm) : 0;
                        }
                        if (!$otherReq->security_checked_in_at) {
                            $otherUpdates['security_checked_in_at'] = $updateData['security_checked_in_at'] ?? $vehicleRequest->security_checked_in_at ?? now();
                            $otherUpdates['security_checkin_by'] = $updateData['security_checkin_by'] ?? $vehicleRequest->security_checkin_by ?? $user->name;
                            $otherUpdates['security_checkin_notes'] = $updateData['security_checkin_notes'] ?? $vehicleRequest->security_checkin_notes;
                        }
                        $otherReq->update($otherUpdates);

                        if (!$otherReq->is_external) {
                            $otherTrips = \App\Models\OperationalTrip::where('request_id', $otherReq->id)->get();
                            foreach ($otherTrips as $oTrip) {
                                $oStartKm = (int) ($oTrip->start_km ?? $otherStartKm);
                                $oTripUpdates = [
                                    'status'       => 'completed',
                                    'end_datetime' => $oTrip->end_datetime ?? now(),
                                ];
                                if ($inputEndKm !== null) {
                                    $oTripUpdates['end_km'] = $inputEndKm;
                                    $oTripUpdates['total_km'] = $oStartKm > 0 ? max(0, $inputEndKm - $oStartKm) : 0;
                                }
                                $oTrip->update($oTripUpdates);
                            }
                        }
                    }
                }
            }
        });

        if ($errorResponse) {
            return $errorResponse;
        }

        // Trigger trip completed email notification if status is completed
        try {
            if ($vehicleRequest->fresh()->status === RequestStatus::COMPLETED) {
                \App\Services\EmailNotificationService::sendTripCompleted($vehicleRequest);
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning("Failed to send trip completed email for Request #{$vehicleRequest->id}: " . $e->getMessage());
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Perjalanan selesai',
            'data' => new RequestResource($vehicleRequest->fresh(['user', 'approvals.approver', 'operationalTrip.vehicle', 'operationalTrip.driver', 'operationalTrips.driver', 'operationalTrips.vehicle', 'assignments.driver', 'passengers.department', 'driver', 'vehicle', 'itineraries.driver', 'itineraries.vehicle'])),
        ], 200);
    }

    public function adjustDriver(Request $request, VehicleRequest $vehicleRequest): JsonResponse
    {
        $user = Auth::user();
        $isAuthorized = $user && (
            $user->hasRoleDirect(['Admin', 'admin', 'GA', 'ga', 'Driver Coordinator', 'driver coordinator']) ||
            $user->isHrGaHead() ||
            ($user->isHrGaDepartment() && $user->hasRoleDirect(['Approver', 'approver']))
        );

        if (!$isAuthorized) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'driver_id'  => 'required|exists:users,id',
            'vehicle_id' => 'required|exists:vehicles,id',
        ]);

        $driver = \App\Models\User::findOrFail($validated['driver_id']);
        if (!$driver->hasRoleDirect(['Driver', 'driver', 'Driver Coordinator', 'driver coordinator'])) {
            return response()->json(['status' => 'error', 'message' => 'User yang ditunjuk bukan Driver.'], 422);
        }

        \Illuminate\Support\Facades\DB::transaction(function () use ($vehicleRequest, $validated) {
            $vehicleRequest->update([
                'driver_id'  => $validated['driver_id'],
                'vehicle_id' => $validated['vehicle_id'],
            ]);

            if ($vehicleRequest->operationalTrip) {
                $vehicleRequest->operationalTrip->update([
                    'driver_id'  => $validated['driver_id'],
                    'vehicle_id' => $validated['vehicle_id'],
                ]);
            }
        });

        return response()->json([
            'status'  => 'success',
            'message' => 'Driver & Kendaraan berhasil disesuaikan di tengah perjalanan.',
            'data'    => new RequestResource($vehicleRequest->fresh(['user', 'approvals.approver', 'operationalTrip.vehicle', 'operationalTrip.driver', 'operationalTrips.driver', 'operationalTrips.vehicle', 'assignments.driver', 'passengers.department', 'driver', 'vehicle', 'itineraries.driver', 'itineraries.vehicle'])),
        ], 200);
    }

    public function rateDriver(Request $request, VehicleRequest $vehicleRequest): JsonResponse
    {
        $user = Auth::user();
        $isGaOrAdmin = $user && (
            $user->hasRoleDirect(['Admin', 'admin', 'GA', 'ga']) ||
            $user->isHrGaHead() ||
            ($user->isHrGaDepartment() && $user->hasRoleDirect(['Approver', 'approver']))
        );

        if ($vehicleRequest->user_id !== $user->id && !$isGaOrAdmin) {
            return response()->json(['status' => 'error', 'message' => 'Hanya pemohon request yang dapat memberikan rating driver.'], 403);
        }

        if ($vehicleRequest->status !== RequestStatus::COMPLETED) {
            return response()->json(['status' => 'error', 'message' => 'Rating driver hanya dapat diberikan pada perjalanan yang telah selesai (COMPLETED).'], 422);
        }

        $validated = $request->validate([
            'rating'       => 'required|integer|min:1|max:5',
            'rating_notes' => 'nullable|string|max:1000',
        ]);

        $vehicleRequest->update([
            'rating'       => $validated['rating'],
            'rating_notes' => $validated['rating_notes'] ?? null,
            'rated_at'     => now(),
        ]);

        return response()->json([
            'status'  => 'success',
            'message' => 'Terima kasih! Rating & ulasan driver berhasil disimpan.',
            'data'    => new RequestResource($vehicleRequest->fresh(['user', 'driver', 'vehicle'])),
        ], 200);
    }

    public function reassignReturnDriver(Request $request, VehicleRequest $vehicleRequest, AssignDriverAction $action): JsonResponse
    {
        $user = Auth::user();
        $isAuthorized = $user && (
            $user->hasRoleDirect(['Admin', 'admin', 'GA', 'ga', 'Driver Coordinator', 'driver coordinator']) ||
            $user->isHrGaHead() ||
            ($user->isHrGaDepartment() && $user->hasRoleDirect(['Approver', 'approver']))
        );

        if (!$isAuthorized) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'return_driver_id'  => 'required|exists:users,id',
            'return_vehicle_id' => 'nullable|exists:vehicles,id',
            'notes'             => 'nullable|string|max:1000',
        ]);

        try {
            $updated = $action->reassignReturnTrip(
                $vehicleRequest,
                (int)$validated['return_driver_id'],
                !empty($validated['return_vehicle_id']) ? (int)$validated['return_vehicle_id'] : null,
                $validated['notes'] ?? null
            );

            return response()->json([
                'status'  => 'success',
                'message' => 'Supir & armada sesi penjemputan berhasil diperbarui.',
                'data'    => new RequestResource($updated->fresh([
                    'user', 'driver', 'vehicle', 'returnDriver', 'returnVehicle', 'assignments.driver', 'passengers.department'
                ])),
            ], 200);
        } catch (\Throwable $e) {
            return response()->json([
                'status'  => 'error',
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    private function storePublicFileSafely(\Illuminate\Http\UploadedFile $file, string $folder): ?string
    {
        try {
            $originalName = $file->getClientOriginalName();
            $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION) ?: 'jpg');
            if (!in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'pdf', 'xlsx', 'xls', 'doc', 'docx'])) {
                $ext = 'pdf';
            }

            $filename = time() . '_' . uniqid() . '.' . $ext;
            $relativeDir = trim($folder, '/');
            $targetDir = storage_path('app/public/' . $relativeDir);

            if (!file_exists($targetDir)) {
                @mkdir($targetDir, 0777, true);
            }

            $targetPath = $targetDir . '/' . $filename;

            $success = false;
            if ($file->getRealPath()) {
                $success = @move_uploaded_file($file->getRealPath(), $targetPath) || @copy($file->getRealPath(), $targetPath);
            }

            if (!$success) {
                $storedPath = $file->store($relativeDir, 'public');
                return $storedPath ?: null;
            }

            return $relativeDir . '/' . $filename;
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error("Request File Storage Error ({$folder}): " . $e->getMessage());
            try {
                return $file->store($folder, 'public');
            } catch (\Throwable $ex) {
                return null;
            }
        }
    }

    /**
     * Check internal vehicle & driver availability for a requested time slot (pre-submit warning).
     */
    public function checkAvailability(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'start_time'  => 'required|date',
            'end_time'    => 'nullable|date',
            'itineraries' => 'nullable|array',
        ]);

        try {
            $result = \App\Services\TripAvailabilityGuardService::checkSlotAvailability(
                $validated['start_time'],
                $validated['end_time'] ?? null,
                $validated['itineraries'] ?? []
            );

            return response()->json([
                'status' => 'success',
                'data'   => $result,
            ], 200);
        } catch (\Throwable $e) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Gagal memeriksa ketersediaan armada: ' . $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Pool return penjemputan across multiple requests.
     */
    public function poolReturn(Request $request, AssignDriverAction $action): JsonResponse
    {
        $user = Auth::user();
        $isAuthorized = $user && (
            $user->hasRoleDirect(['Admin', 'admin', 'GA', 'ga', 'Driver Coordinator', 'driver coordinator']) ||
            $user->isHrGaHead() ||
            ($user->isHrGaDepartment() && $user->hasRoleDirect(['Approver', 'approver']))
        );

        if (!$isAuthorized) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'request_ids'       => 'required|array|min:2',
            'request_ids.*'     => 'required|integer|exists:requests,id',
            'return_driver_id'  => 'required|integer|exists:users,id',
            'return_vehicle_id' => 'nullable|integer|exists:vehicles,id',
            'notes'             => 'nullable|string|max:1000',
        ]);

        try {
            $updatedList = $action->poolReturnTrips(
                $validated['request_ids'],
                (int)$validated['return_driver_id'],
                !empty($validated['return_vehicle_id']) ? (int)$validated['return_vehicle_id'] : null,
                $validated['notes'] ?? null
            );

            return response()->json([
                'status'  => 'success',
                'message' => 'Penjemputan berhasil digabungkan (Shared Return Pickup) untuk ' . count($updatedList) . ' permohonan.',
                'data'    => \App\Http\Resources\RequestResource::collection(collect($updatedList)),
            ], 200);
        } catch (\Throwable $e) {
            return response()->json([
                'status'  => 'error',
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Emergency rollback for Admin/GA when a driver accidentally starts the wrong trip
     * or records start_km on the wrong request (resets back to driver_assigned).
     */
    public function resetStart(Request $httpRequest, VehicleRequest $vehicleRequest): JsonResponse
    {
        $user = Auth::user();
        $isAllowed = $user && (
            $user->hasRoleDirect(['Admin', 'admin', 'GA', 'ga']) ||
            $user->isHrGaHead()
        );

        if (!$isAllowed) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Unauthorized. Hanya Admin atau GA yang dapat mereset status perjalanan.',
            ], 403);
        }

        $validated = $httpRequest->validate([
            'reason' => 'required|string|min:3|max:500',
        ], [
            'reason.required' => 'Alasan reset wajib diisi.',
            'reason.min'      => 'Alasan reset minimal 3 karakter.',
        ]);

        $rawStatus = strtolower($vehicleRequest->status instanceof \BackedEnum ? $vehicleRequest->status->value : (string) $vehicleRequest->status);
        if (in_array($rawStatus, ['completed', 'cancelled', 'rejected'], true)) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Permohonan yang sudah selesai, dibatalkan, atau ditolak tidak dapat direset.',
            ], 422);
        }

        $hasStartedState = $rawStatus === RequestStatus::ON_GOING->value
            || $vehicleRequest->start_km !== null
            || $vehicleRequest->departure_start_km !== null
            || $vehicleRequest->started_at !== null
            || $vehicleRequest->security_checked_out_at !== null
            || $vehicleRequest->departure_checked_out_at !== null;

        if (!$hasStartedState) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Permohonan ini belum memiliki status berjalan atau KM Awal yang perlu direset.',
            ], 422);
        }

        $oldValues = [
            'status'                  => $rawStatus,
            'start_km'                => $vehicleRequest->start_km,
            'departure_start_km'      => $vehicleRequest->departure_start_km,
            'started_at'              => optional($vehicleRequest->started_at)->toDateTimeString(),
            'security_checked_out_at' => optional($vehicleRequest->security_checked_out_at)->toDateTimeString(),
        ];

        $updatedRequest = DB::transaction(function () use ($vehicleRequest, $user, $validated, $oldValues) {
            $vehicleRequest->update([
                'status'                   => RequestStatus::DRIVER_ASSIGNED,
                'start_km'                 => null,
                'departure_start_km'       => null,
                'started_at'               => null,
                'security_checked_out_at'  => null,
                'security_checkout_by'     => null,
                'security_checkout_notes'  => null,
                'departure_checked_out_at' => null,
                'departure_checkout_by'    => null,
                'departure_checkout_notes' => null,
            ]);

            \App\Models\OperationalTrip::where('request_id', $vehicleRequest->id)
                ->whereNotIn('status', ['completed', 'cancelled'])
                ->update([
                    'status'                  => 'scheduled',
                    'start_km'                => null,
                    'security_checked_out_at' => null,
                ]);

            // Release vehicle back to Available only if no other unfinished trip holds it
            if ($vehicleRequest->vehicle_id) {
                $otherActive = \App\Services\TripAvailabilityGuardService::getUnfinishedTripForVehicle(
                    (int) $vehicleRequest->vehicle_id,
                    (int) $vehicleRequest->id
                );
                if (!$otherActive) {
                    \App\Models\Vehicle::where('id', $vehicleRequest->vehicle_id)
                        ->where('status', 'In Use')
                        ->update(['status' => 'Available']);
                }
            }

            \App\Models\AuditLog::create([
                'user_id'        => $user->id,
                'auditable_id'   => $vehicleRequest->id,
                'auditable_type' => VehicleRequest::class,
                'action'         => 'reset_trip_start',
                'old_values'     => $oldValues,
                'new_values'     => [
                    'status'   => RequestStatus::DRIVER_ASSIGNED->value,
                    'start_km' => null,
                    'reason'   => trim($validated['reason']),
                ],
            ]);

            return $vehicleRequest->fresh([
                'user', 'approvals.approver', 'operationalTrip.vehicle', 'operationalTrip.driver',
                'operationalTrips.driver', 'operationalTrips.vehicle', 'assignments.driver',
                'passengers.department', 'driver', 'vehicle', 'returnDriver', 'returnVehicle',
                'itineraries.driver', 'itineraries.vehicle'
            ]);
        });

        return response()->json([
            'status'  => 'success',
            'message' => 'Status permohonan berhasil direset ke Terjadwal dan KM Awal telah dibersihkan.',
            'data'    => new RequestResource($updatedRequest),
        ], 200);
    }
}
