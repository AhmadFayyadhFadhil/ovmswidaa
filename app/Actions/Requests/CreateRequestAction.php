<?php

namespace App\Actions\Requests;

use App\Models\Request;
use App\Models\Passenger;
use App\Enums\RequestStatus;
use Illuminate\Support\Facades\DB;

class CreateRequestAction
{
    /**
     * Validate intra-request duplicate names and active time-window overlaps for passengers.
     * Allows the same passenger on different non-overlapping hours in the same day (e.g. morning & afternoon).
     */
    public static function validatePassengerConflicts(
        array $passengers,
        string $startTimeStr,
        ?string $endTimeStr = null,
        ?int $excludeRequestId = null,
        ?int $estimatedDuration = null
    ): void {
        $newStart = \Carbon\Carbon::parse($startTimeStr);
        $newEnd = !empty($endTimeStr)
            ? \Carbon\Carbon::parse($endTimeStr)
            : $newStart->copy()->addHours(max(1, (int) ($estimatedDuration ?: 3)));
        if ($newEnd->lte($newStart)) {
            $newEnd = $newStart->copy()->addHours(3);
        }

        $activeStatuses = [
            RequestStatus::SUBMITTED->value,
            RequestStatus::APPROVED_DEPARTMENT->value,
            RequestStatus::ASSIGNED_BY_GA->value,
            RequestStatus::APPROVED_HRD->value,
            RequestStatus::APPROVED_HRD_GA->value,
            RequestStatus::WAITING_DRIVER->value,
            RequestStatus::DRIVER_ASSIGNED->value,
            RequestStatus::ON_GOING->value,
        ];

        $seenNames = [];
        foreach ($passengers as $passengerData) {
            if (!is_array($passengerData) || empty($passengerData['name'])) {
                continue;
            }

            $name = trim((string) $passengerData['name']);
            $lowerName = strtolower($name);

            // Allow logistics/document delivery without physical passenger conflict
            if (str_contains($lowerName, 'tanpa penumpang')) {
                continue;
            }

            if (in_array($lowerName, $seenNames, true)) {
                throw new \Exception("Nama penumpang '{$name}' tidak boleh diduplikasi dalam satu pengajuan.");
            }
            $seenNames[] = $lowerName;

            $candidateRows = Passenger::whereRaw('LOWER(TRIM(name)) = ?', [$lowerName])
                ->whereHas('request', function ($q) use ($activeStatuses, $excludeRequestId) {
                    if ($excludeRequestId !== null) {
                        $q->where('id', '!=', $excludeRequestId);
                    }
                    $q->whereIn('status', $activeStatuses);
                })
                ->with(['request.itineraries'])
                ->get();

            foreach ($candidateRows as $row) {
                $existingReq = $row->request;
                if (!$existingReq || !$existingReq->start_time) {
                    continue;
                }

                $overlapLabel = self::findOverlappingWindowLabel($existingReq, $newStart, $newEnd);
                if ($overlapLabel !== null) {
                    throw new \Exception(
                        "Penumpang '{$name}' sudah terdaftar pada perjalanan lain (#REQ-{$existingReq->id}) di jam yang bertabrakan ({$overlapLabel}). Silakan pilih jam lain atau penumpang lain."
                    );
                }
            }
        }
    }

    /**
     * Return a human-readable time window label if the existing request overlaps [$newStart, $newEnd].
     */
    private static function findOverlappingWindowLabel(Request $existingReq, \Carbon\Carbon $newStart, \Carbon\Carbon $newEnd): ?string
    {
        if ($existingReq->itineraries && $existingReq->itineraries->isNotEmpty()) {
            foreach ($existingReq->itineraries as $it) {
                if (!$it->date || $it->status === 'completed') {
                    continue;
                }
                $itDate = \Carbon\Carbon::parse($it->date)->toDateString();

                $mTime = !empty($it->morning_time) ? substr((string) $it->morning_time, 0, 5) : '08:00';
                $mStart = \Carbon\Carbon::parse("{$itDate} {$mTime}:00");
                $mEnd = $mStart->copy()->addHours(3);
                if ($it->morning_status !== 'completed' && $mStart->lt($newEnd) && $mEnd->gt($newStart)) {
                    return $mStart->format('d/m/Y H:i') . ' - ' . $mEnd->format('H:i') . ' WIB';
                }

                if (!empty($it->afternoon_time)) {
                    $aTime = substr((string) $it->afternoon_time, 0, 5);
                    $aStart = \Carbon\Carbon::parse("{$itDate} {$aTime}:00");
                    $aEnd = $aStart->copy()->addHours(3);
                    if ($it->afternoon_status !== 'completed' && $aStart->lt($newEnd) && $aEnd->gt($newStart)) {
                        return $aStart->format('d/m/Y H:i') . ' - ' . $aEnd->format('H:i') . ' WIB';
                    }
                }
            }

            return null;
        }

        $reqStart = \Carbon\Carbon::parse($existingReq->start_time);
        $reqEnd = $existingReq->end_time
            ? \Carbon\Carbon::parse($existingReq->end_time)
            : $reqStart->copy()->addHours(max(1, (int) ($existingReq->estimated_duration ?: 3)));
        if ($reqEnd->lte($reqStart)) {
            $reqEnd = $reqStart->copy()->addHours(3);
        }

        if ($reqStart->lt($newEnd) && $reqEnd->gt($newStart)) {
            $endFormatted = $reqStart->toDateString() === $reqEnd->toDateString()
                ? $reqEnd->format('H:i')
                : $reqEnd->format('d/m/Y H:i');
            return $reqStart->format('d/m/Y H:i') . ' - ' . $endFormatted . ' WIB';
        }

        return null;
    }

    public function execute(array $data): Request
    {
        $authUser = auth()->user();
        $isPrivileged = $authUser && $authUser->canBypassRequestLimits();

        // Check daily request quota limit (exempt privileged users: Admin, GA, Coordinator)
        $maxRequests = (int) \App\Models\Setting::getValue('max_requests_per_day', 10);
        $date = date('Y-m-d', strtotime($data['start_time']));
        
        $count = Request::whereDate('start_time', $date)
            ->whereIn('status', [
                RequestStatus::SUBMITTED->value,
                RequestStatus::APPROVED_DEPARTMENT->value,
                RequestStatus::ASSIGNED_BY_GA->value,
                RequestStatus::APPROVED_HRD->value,
                RequestStatus::APPROVED_HRD_GA->value,
                RequestStatus::WAITING_DRIVER->value,
                RequestStatus::DRIVER_ASSIGNED->value,
                RequestStatus::ON_GOING->value,
                RequestStatus::COMPLETED->value,
            ])->count();

        if (!$isPrivileged && $count >= $maxRequests) {
            throw new \Exception("Pengajuan gagal. Kuota maksimal request untuk tanggal {$date} telah penuh ({$maxRequests} request).");
        }

        // Validate passenger time-overlap availability and intra-request duplicates
        if (!empty($data['passengers'])) {
            $passengersInput = is_string($data['passengers'])
                ? (json_decode($data['passengers'], true) ?: [])
                : $data['passengers'];

            if (is_array($passengersInput)) {
                self::validatePassengerConflicts(
                    $passengersInput,
                    $data['start_time'],
                    $data['end_time'] ?? null,
                    null,
                    isset($data['estimated_duration']) ? (int) $data['estimated_duration'] : null
                );
            }
        }

        $createdRequest = DB::transaction(function () use ($data) {
            $user = auth()->user();
            $email = strtolower($user->email ?? '');
            $isGA = $user->hasRoleDirect(['GA', 'ga', 'Admin', 'admin', 'Driver Coordinator', 'driver coordinator', 'coordinator']) 
                || $user->isHrGaHead()
                || str_contains($email, 'gateam')
                || str_contains($email, 'melodi')
                || str_contains($email, 'winaryo');
            
            // Helper to safely resolve department_id to integer ID in departments table
            $resolveDeptId = function ($input) use ($user) {
                if (empty($input)) return $user->department_id;
                if (is_numeric($input)) {
                    $id = (int)$input;
                    if (\App\Models\Department::where('id', $id)->exists()) return $id;
                }
                $mappedName = (string)$input;
                if ($mappedName === 'IT') $mappedName = 'Information and Technology';
                elseif ($mappedName === 'FA') $mappedName = 'Finance and Accounting';
                elseif (in_array($mappedName, ['HRD', 'GA', 'HR&GA', 'HRD&GA', 'GAHRD'])) $mappedName = 'HRD & GA';
                elseif ($mappedName === 'QA') $mappedName = 'Quality Assurance';
                elseif ($mappedName === 'QC') $mappedName = 'Quality Control';
                elseif (in_array(strtoupper($mappedName), ['OUTSOURCE', 'TAMU', 'GUEST', 'EKSTERNAL', 'OUTSOURCE / TAMU', 'OUTSOURCE/TAMU'])) $mappedName = 'Outsource / Tamu';

                $dept = \App\Models\Department::where('name', $mappedName)
                    ->orWhere('name', 'like', '%' . $input . '%')
                    ->first();

                return $dept ? $dept->id : $user->department_id;
            };

            $userDeptId = $user->department_id;
            $deptId = !empty($data['department_id']) ? $resolveDeptId($data['department_id']) : $userDeptId;
            if (!$deptId && $userDeptId) {
                $deptId = $userDeptId;
            }

            $status = RequestStatus::SUBMITTED;
            $driverId = $data['driver_id'] ?? null;
            $vehicleId = $data['vehicle_id'] ?? null;
            $assignedBy = null;
            $assignedAt = null;
            $priority = $data['priority'] ?? 'Normal';
            $isExternal = !empty($data['is_external']);

            if ($isGA) {
                if (empty($data['priority'])) {
                    $priority = !empty($data['is_urgent']) ? 'Urgent' : 'Normal';
                } else {
                    $priority = $data['priority'];
                }

                if ($isExternal) {
                    $status = RequestStatus::DRIVER_ASSIGNED;
                    $assignedBy = $user->id;
                    $assignedAt = now();
                } elseif ($driverId && $vehicleId) {
                    $status = RequestStatus::DRIVER_ASSIGNED;
                    $assignedBy = $user->id;
                    $assignedAt = now();
                } else {
                    $status = RequestStatus::SUBMITTED;
                }
            }

            $qrCodeToken = null;
            if ($status === RequestStatus::DRIVER_ASSIGNED) {
                $qrCodeToken = 'REQ-' . time() . '-' . bin2hex(random_bytes(4));
            }

            $request = Request::create([
                'user_id' => $user->id,
                'department_id' => $deptId,
                'destination_city' => $data['destination_city'],
                'destination_place' => $data['destination_place'],
                'purpose' => $data['purpose'],
                'start_time' => $data['start_time'],
                'end_time' => $data['end_time'] ?? null,
                'passenger_count' => $data['passenger_count'] ?? 1,
                'priority' => $priority,
                'status' => $status,
                'notes' => $data['notes'] ?? null,
                'itinerary_file_path' => $data['itinerary_file_path'] ?? null,
                'qr_code_token' => $qrCodeToken,
                'driver_id' => $isExternal ? null : $driverId,
                'vehicle_id' => $isExternal ? null : $vehicleId,
                'assigned_by' => $assignedBy,
                'assigned_at' => $assignedAt,
                // External fleet columns
                'is_external' => $isExternal,
                'third_party_cost' => $isExternal ? ($data['third_party_cost'] ?? 0) : 0,
                'external_fleet_info' => $isExternal ? ($data['external_fleet_info'] ?? null) : null,
                'external_driver_name' => $isExternal ? ($data['external_driver_name'] ?? null) : null,
                'external_license_plate' => $isExternal ? ($data['external_license_plate'] ?? null) : null,
                'external_trip_type' => $isExternal ? ($data['external_trip_type'] ?? 'round_trip') : 'round_trip',
                'external_departure_cost' => $isExternal ? ($data['external_departure_cost'] ?? 0) : 0,
                'external_return_cost' => $isExternal ? ($data['external_return_cost'] ?? 0) : 0,
            ]);

            // Create assignment and operational trip if driver & vehicle are assigned during creation
            if ($isGA && $driverId && $vehicleId) {
                // 1. Create Assignment
                \App\Models\Assignment::create([
                    'request_id' => $request->id,
                    'driver_id' => $driverId,
                    'assigned_by' => $user->id,
                    'assigned_at' => now(),
                    'status' => 'accepted',
                ]);

                // 2. Create OperationalTrip
                \App\Models\OperationalTrip::create([
                    'request_id' => $request->id,
                    'driver_id' => $driverId,
                    'vehicle_id' => $vehicleId,
                    'start_datetime' => $request->start_time,
                    'end_datetime' => $request->end_time,
                    'status' => 'scheduled',
                ]);
            }

            // Create passengers if provided
            if (!empty($data['passengers'])) {
                if (is_string($data['passengers'])) {
                    $data['passengers'] = json_decode($data['passengers'], true) ?: [];
                }

                $picIdx = -1;
                foreach ($data['passengers'] as $idx => $passengerData) {
                    if (is_array($passengerData) && !empty($passengerData['is_pic']) && filter_var($passengerData['is_pic'], FILTER_VALIDATE_BOOLEAN)) {
                        $picIdx = $idx;
                        break;
                    }
                }
                if ($picIdx === -1) {
                    $picIdx = 0;
                }

                foreach ($data['passengers'] as $idx => $passengerData) {
                    if (!is_array($passengerData) || empty($passengerData['name'])) {
                        continue;
                    }
                    $userId = $passengerData['user_id'] ?? null;
                    $cleanName = trim($passengerData['name']);
                    if (!$userId && strlen($cleanName) >= 3) {
                        $lowerName = strtolower($cleanName);
                        // 1. Exact case-insensitive match on name
                        $resolved = \App\Models\User::where(\Illuminate\Support\Facades\DB::raw('LOWER(name)'), $lowerName)->first();
                        
                        // 2. Unambiguous partial match for internal staff
                        if (!$resolved && strlen($cleanName) >= 4) {
                            $candidates = \App\Models\User::where(\Illuminate\Support\Facades\DB::raw('LOWER(name)'), 'like', "%{$lowerName}%")->get();
                            if ($candidates->count() === 1) {
                                $resolved = $candidates->first();
                            }
                        }

                        if ($resolved) {
                            $userId = $resolved->id;
                        }
                    }

                    Passenger::create([
                        'request_id' => $request->id,
                        'name' => $cleanName,
                        'department_id' => $resolveDeptId($passengerData['department_id'] ?? null),
                        'user_id' => $userId,
                        'is_pic' => ($idx === $picIdx),
                    ]);
                }
            }

            // Create itineraries if provided (multi-day itinerary builder)
            if (!empty($data['itineraries']) && is_array($data['itineraries'])) {
                foreach ($data['itineraries'] as $it) {
                    \App\Models\RequestItinerary::create([
                        'request_id'            => $request->id,
                        'date'                  => $it['date'],
                        'morning_time'          => $it['morning_time'] ?? null,
                        'morning_destination'   => $it['morning_destination'] ?? null,
                        'afternoon_time'        => $it['afternoon_time'] ?? null,
                        'afternoon_destination' => $it['afternoon_destination'] ?? null,
                        'passengers_notes'      => $it['passengers_notes'] ?? null,
                        'status'                => 'pending',
                    ]);
                }
            }

            return $request;
        });

        // Trigger safe email notification
        try {
            \App\Services\EmailNotificationService::sendRequestSubmitted($createdRequest);
        } catch (\Throwable $mailErr) {
            try {
                \Illuminate\Support\Facades\Log::warning('Failed triggering email on request creation: ' . $mailErr->getMessage());
            } catch (\Throwable $logErr) {
                // Ignore log file permission failures
            }
        }

        return $createdRequest;
    }
}
