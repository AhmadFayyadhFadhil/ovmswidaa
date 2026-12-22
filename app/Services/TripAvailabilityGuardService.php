<?php

namespace App\Services;

use App\Models\Request as VehicleRequest;
use App\Models\OperationalTrip;
use App\Models\RequestItinerary;
use App\Models\Vehicle;
use App\Models\User;
use App\Enums\RequestStatus;

class TripAvailabilityGuardService
{
    /**
     * Check if a vehicle currently has an unfinished/active trip in another request
     * where start_km/checkout has occurred but end_km/checkin has not finished.
     */
    public static function getUnfinishedTripForVehicle(int $vehicleId, ?int $excludeRequestId = null, ?string $excludePoolGroupId = null): ?array
    {
        // 1. Check in requests table (standard single-day requests)
        $reqQuery = VehicleRequest::where('vehicle_id', $vehicleId)
            ->where('is_external', false)
            ->whereNotIn('status', [
                RequestStatus::COMPLETED->value,
                RequestStatus::REJECTED->value,
                RequestStatus::CANCELLED->value,
            ]);

        if ($excludeRequestId) {
            $reqQuery->where('id', '!=', $excludeRequestId);
        }

        if (!empty($excludePoolGroupId)) {
            $reqQuery->where(function ($q) use ($excludePoolGroupId) {
                $q->whereNull('pool_group_id')
                  ->orWhere('pool_group_id', '!=', $excludePoolGroupId);
            });
        }

        // Active operational criteria:
        // Already started (start_km not null, or started_at not null, or security_checked_out_at not null, or on_going)
        // BUT not yet finished (end_km is null, or (security_checked_out_at is not null and security_checked_in_at is null))
        $activeReq = (clone $reqQuery)
            ->where(function ($q) {
                $q->whereNotNull('start_km')
                  ->orWhereNotNull('started_at')
                  ->orWhereNotNull('security_checked_out_at')
                  ->orWhere('status', RequestStatus::ON_GOING->value);
            })
            ->where(function ($q) {
                $q->whereNull('end_km')
                  ->orWhere(function ($sub) {
                      $sub->whereNotNull('security_checked_out_at')
                          ->whereNull('security_checked_in_at');
                  });
            })
            ->with(['driver', 'vehicle'])
            ->latest('updated_at')
            ->first();

        if ($activeReq) {
            $vName = $activeReq->vehicle?->name ?? 'Kendaraan';
            $plate = $activeReq->vehicle?->plate_number ?? '';
            $dName = $activeReq->driver?->name ?? 'Driver';
            return [
                'request_id'      => $activeReq->id,
                'vehicle_id'      => $vehicleId,
                'vehicle_name'    => $vName,
                'plate_number'    => $plate,
                'driver_id'       => $activeReq->driver_id,
                'driver_name'     => $dName,
                'status'          => $activeReq->status,
                'missing_end_km'  => empty($activeReq->end_km),
                'missing_checkin' => !empty($activeReq->security_checked_out_at) && empty($activeReq->security_checked_in_at),
                'message'         => "Kendaraan {$vName} ({$plate}) masih aktif pada permohonan #REQ-{$activeReq->id} (Driver: {$dName}) dan belum menginput KM Akhir.",
            ];
        }

        // 2. Check in operational_trips table (for multi-car requests)
        $tripQuery = OperationalTrip::where('vehicle_id', $vehicleId)
            ->whereNotIn('status', ['completed', 'cancelled']);

        if ($excludeRequestId) {
            $tripQuery->where('request_id', '!=', $excludeRequestId);
        }

        if (!empty($excludePoolGroupId)) {
            $tripQuery->whereDoesntHave('request', function ($q) use ($excludePoolGroupId) {
                $q->where('pool_group_id', $excludePoolGroupId);
            });
        }

        $activeTrip = (clone $tripQuery)
            ->where(function ($q) {
                $q->whereNotNull('start_km')
                  ->orWhereNotNull('security_checked_out_at')
                  ->orWhere('status', 'on_going');
            })
            ->where(function ($q) {
                $q->whereNull('end_km')
                  ->orWhere(function ($sub) {
                      $sub->whereNotNull('security_checked_out_at')
                          ->whereNull('security_checked_in_at');
                  });
            })
            ->with(['driver', 'vehicle', 'request'])
            ->latest('updated_at')
            ->first();

        if ($activeTrip) {
            $vName = $activeTrip->vehicle?->name ?? 'Kendaraan';
            $plate = $activeTrip->vehicle?->plate_number ?? '';
            $dName = $activeTrip->driver?->name ?? 'Driver';
            return [
                'request_id'      => $activeTrip->request_id,
                'vehicle_id'      => $vehicleId,
                'vehicle_name'    => $vName,
                'plate_number'    => $plate,
                'driver_id'       => $activeTrip->driver_id,
                'driver_name'     => $dName,
                'status'          => $activeTrip->status,
                'missing_end_km'  => empty($activeTrip->end_km),
                'missing_checkin' => !empty($activeTrip->security_checked_out_at) && empty($activeTrip->security_checked_in_at),
                'message'         => "Kendaraan {$vName} ({$plate}) masih aktif pada permohonan #REQ-{$activeTrip->request_id} (Driver: {$dName}) dan belum menginput KM Akhir.",
            ];
        }

        // 3. Check in request_itineraries table (for multi-day requests)
        $itQuery = RequestItinerary::where('vehicle_id', $vehicleId)
            ->whereNotIn('status', ['completed', 'cancelled']);

        if ($excludeRequestId) {
            $itQuery->where('request_id', '!=', $excludeRequestId);
        }

        if (!empty($excludePoolGroupId)) {
            $itQuery->whereDoesntHave('request', function ($q) use ($excludePoolGroupId) {
                $q->where('pool_group_id', $excludePoolGroupId);
            });
        }

        $activeIt = (clone $itQuery)
            ->where(function ($q) {
                $q->whereNotNull('start_km')
                  ->orWhereNotNull('morning_checked_out_at')
                  ->orWhereNotNull('afternoon_checked_out_at')
                  ->orWhere('status', 'on_going')
                  ->orWhere('morning_status', 'on_going')
                  ->orWhere('afternoon_status', 'on_going');
            })
            ->where(function ($q) {
                $q->whereNull('end_km')
                  ->orWhere(function ($sub) {
                      $sub->whereNotNull('morning_checked_out_at')
                          ->whereNull('morning_checked_in_at');
                  })
                  ->orWhere(function ($sub2) {
                      $sub2->whereNotNull('afternoon_checked_out_at')
                           ->whereNull('afternoon_checked_in_at');
                  });
            })
            ->with(['driver', 'vehicle', 'request'])
            ->latest('updated_at')
            ->first();

        if ($activeIt) {
            $vName = $activeIt->vehicle?->name ?? 'Kendaraan';
            $plate = $activeIt->vehicle?->plate_number ?? '';
            $dName = $activeIt->driver?->name ?? 'Driver';
            return [
                'request_id'      => $activeIt->request_id,
                'vehicle_id'      => $vehicleId,
                'vehicle_name'    => $vName,
                'plate_number'    => $plate,
                'driver_id'       => $activeIt->driver_id,
                'driver_name'     => $dName,
                'status'          => $activeIt->status,
                'missing_end_km'  => empty($activeIt->end_km),
                'missing_checkin' => !empty($activeIt->morning_checked_out_at) && empty($activeIt->morning_checked_in_at),
                'message'         => "Kendaraan {$vName} ({$plate}) masih aktif pada permohonan #REQ-{$activeIt->request_id} (Driver: {$dName}) dan belum menginput KM Akhir.",
            ];
        }

        return null;
    }

    /**
     * Check if a driver currently has an unfinished/active trip in another request.
     */
    public static function getUnfinishedTripForDriver(int $driverId, ?int $excludeRequestId = null, ?string $excludePoolGroupId = null): ?array
    {
        // 1. Check in requests
        $reqQuery = VehicleRequest::where('driver_id', $driverId)
            ->whereNotIn('status', [
                RequestStatus::COMPLETED->value,
                RequestStatus::REJECTED->value,
                RequestStatus::CANCELLED->value,
            ]);

        if ($excludeRequestId) {
            $reqQuery->where('id', '!=', $excludeRequestId);
        }

        if (!empty($excludePoolGroupId)) {
            $reqQuery->where(function ($q) use ($excludePoolGroupId) {
                $q->whereNull('pool_group_id')
                  ->orWhere('pool_group_id', '!=', $excludePoolGroupId);
            });
        }

        $activeReq = (clone $reqQuery)
            ->where(function ($q) {
                $q->whereNotNull('start_km')
                  ->orWhereNotNull('started_at')
                  ->orWhereNotNull('security_checked_out_at')
                  ->orWhere('status', RequestStatus::ON_GOING->value);
            })
            ->where(function ($q) {
                $q->whereNull('end_km')
                  ->orWhere(function ($sub) {
                      $sub->whereNotNull('security_checked_out_at')
                          ->whereNull('security_checked_in_at');
                  });
            })
            ->with(['driver', 'vehicle'])
            ->latest('updated_at')
            ->first();

        if ($activeReq) {
            $vName = $activeReq->vehicle?->name ?? 'Kendaraan Operasional';
            $plate = $activeReq->vehicle?->plate_number ?? '';
            $dName = $activeReq->driver?->name ?? 'Driver';
            return [
                'request_id'   => $activeReq->id,
                'driver_id'    => $driverId,
                'driver_name'  => $dName,
                'vehicle_name' => $vName,
                'plate_number' => $plate,
                'message'      => "Driver {$dName} masih memiliki perjalanan aktif pada permohonan #REQ-{$activeReq->id} yang belum menginput KM Akhir.",
            ];
        }

        // 2. Check operational_trips
        $tripQuery = OperationalTrip::where('driver_id', $driverId)
            ->whereNotIn('status', ['completed', 'cancelled']);

        if ($excludeRequestId) {
            $tripQuery->where('request_id', '!=', $excludeRequestId);
        }

        if (!empty($excludePoolGroupId)) {
            $tripQuery->whereDoesntHave('request', function ($q) use ($excludePoolGroupId) {
                $q->where('pool_group_id', $excludePoolGroupId);
            });
        }

        $activeTrip = (clone $tripQuery)
            ->where(function ($q) {
                $q->whereNotNull('start_km')
                  ->orWhereNotNull('security_checked_out_at')
                  ->orWhere('status', 'on_going');
            })
            ->where(function ($q) {
                $q->whereNull('end_km')
                  ->orWhere(function ($sub) {
                      $sub->whereNotNull('security_checked_out_at')
                          ->whereNull('security_checked_in_at');
                  });
            })
            ->with(['driver', 'vehicle', 'request'])
            ->latest('updated_at')
            ->first();

        if ($activeTrip) {
            $vName = $activeTrip->vehicle?->name ?? 'Kendaraan Operasional';
            $plate = $activeTrip->vehicle?->plate_number ?? '';
            $dName = $activeTrip->driver?->name ?? 'Driver';
            return [
                'request_id'   => $activeTrip->request_id,
                'driver_id'    => $driverId,
                'driver_name'  => $dName,
                'vehicle_name' => $vName,
                'plate_number' => $plate,
                'message'      => "Driver {$dName} masih memiliki perjalanan aktif pada permohonan #REQ-{$activeTrip->request_id} yang belum menginput KM Akhir.",
            ];
        }

        return null;
    }

    /**
     * Check if a specific Request is currently locked from starting/recording KM awal
     * due to its vehicle or driver being occupied in an unfinished previous trip.
     */
    public static function getLockForRequest(VehicleRequest $request, ?int $currentUserId = null): ?array
    {
        try {
            if ($request->is_external) {
                return null; // External rentals do not have internal odometer locks
            }

            // If this request itself is already completed or cancelled, no lock needed
            if (in_array($request->status, [RequestStatus::COMPLETED, RequestStatus::REJECTED, RequestStatus::CANCELLED])) {
                return null;
            }

            // Determine specific vehicle and driver for this user / trip
            $trips = $request->relationLoaded('operationalTrips') ? $request->operationalTrips : $request->operationalTrips()->get();
            $myTrip = $currentUserId ? ($trips->firstWhere('driver_id', $currentUserId) ?? $trips->first()) : $trips->first();

            $vehicleId = null;
            if ($request->trip_mode === 'split_drop_pickup' && $currentUserId && (int)$currentUserId === (int)$request->return_driver_id) {
                $vehicleId = $request->return_vehicle_id ?? $myTrip?->vehicle_id ?? $request->vehicle_id;
            } else {
                $vehicleId = $myTrip?->vehicle_id ?? $request->vehicle_id;
            }

            $driverId = $currentUserId 
                ?? $myTrip?->driver_id 
                ?? $request->driver_id;

            // Check vehicle lock
            if ($vehicleId) {
                $vLock = self::getUnfinishedTripForVehicle((int)$vehicleId, (int)$request->id, $request->pool_group_id);
                if ($vLock) {
                    return [
                        'is_locked'         => true,
                        'lock_type'         => 'vehicle',
                        'vehicle_name'      => $vLock['vehicle_name'],
                        'plate_number'      => $vLock['plate_number'],
                        'other_request_id'  => $vLock['request_id'],
                        'other_driver_name' => $vLock['driver_name'],
                        'message'           => $vLock['message'],
                    ];
                }
            }

            // Check driver lock
            if ($driverId) {
                // Check if driver SIM has expired
                $driverUser = \App\Models\User::find($driverId);
                if ($driverUser && $driverUser->sim_expiry_date) {
                    $todayStr = now()->toDateString();
                    $simExpiryDate = \Carbon\Carbon::parse($driverUser->sim_expiry_date)->toDateString();
                    if ($simExpiryDate < $todayStr) {
                        $simExpiryFormatted = \Carbon\Carbon::parse($driverUser->sim_expiry_date)->format('d/m/Y');
                        return [
                            'is_locked'         => true,
                            'lock_type'         => 'driver_sim_expired',
                            'vehicle_name'      => null,
                            'plate_number'      => null,
                            'other_request_id'  => null,
                            'other_driver_name' => $driverUser->name,
                            'message'           => "Masa berlaku SIM Driver {$driverUser->name} telah kedaluwarsa ({$simExpiryFormatted}). Driver tidak diizinkan memulai perjalanan sampai SIM diperpanjang.",
                        ];
                    }
                }

                $dLock = self::getUnfinishedTripForDriver((int)$driverId, (int)$request->id, $request->pool_group_id);
                if ($dLock) {
                    return [
                        'is_locked'         => true,
                        'lock_type'         => 'driver',
                        'vehicle_name'      => $dLock['vehicle_name'],
                        'plate_number'      => $dLock['plate_number'],
                        'other_request_id'  => $dLock['request_id'],
                        'other_driver_name' => $dLock['driver_name'],
                        'message'           => $dLock['message'],
                    ];
                }
            }

            return null;
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning("TripAvailabilityGuardService getLockForRequest error on #{$request->id}: " . $e->getMessage());
            return null;
        }
    }

    /**
     * Check internal vehicle & driver slot availability for a requested time window.
     * Used as a pre-submit soft warning when internal fleet/drivers are fully booked or queued.
     */
    public static function checkSlotAvailability(string $startTimeStr, ?string $endTimeStr = null, array $itineraries = []): array
    {
        $start = \Carbon\Carbon::parse($startTimeStr);
        $end = !empty($endTimeStr) ? \Carbon\Carbon::parse($endTimeStr) : $start->copy()->addHours(3);
        if ($end->lte($start)) {
            $end = $start->copy()->addHours(3);
        }

        // Build target windows: for multi-day itineraries check each day's session windows; otherwise primary [start, end]
        $windows = [];
        if (!empty($itineraries)) {
            foreach ($itineraries as $it) {
                if (!is_array($it) || empty($it['date'])) {
                    continue;
                }
                $dateStr = \Carbon\Carbon::parse($it['date'])->toDateString();
                $mTime = !empty($it['morning_time']) ? substr((string) $it['morning_time'], 0, 5) : '08:00';
                $aTime = !empty($it['afternoon_time']) ? substr((string) $it['afternoon_time'], 0, 5) : null;

                $mStart = \Carbon\Carbon::parse("{$dateStr} {$mTime}:00");
                $windows[] = [
                    'start' => $mStart,
                    'end'   => $mStart->copy()->addHours(3),
                    'label' => $mStart->format('d/m/Y H:i'),
                ];

                if ($aTime) {
                    $aStart = \Carbon\Carbon::parse("{$dateStr} {$aTime}:00");
                    $windows[] = [
                        'start' => $aStart,
                        'end'   => $aStart->copy()->addHours(3),
                        'label' => $aStart->format('d/m/Y H:i'),
                    ];
                }
            }
        }

        if (empty($windows)) {
            $windows[] = [
                'start' => $start,
                'end'   => $end,
                'label' => $start->format('d/m/Y H:i') . ' - ' . $end->format('H:i'),
            ];
        }

        // 1. Active internal vehicle capacity (exclude Maintenance & Retired)
        $inactiveVehicleStatuses = [
            'maintenance', 'servis', 'perbaikan',
            'retired', 'decommissioned', 'inactive', 'tidak aktif',
        ];
        $activeVehicleIds = Vehicle::all(['id', 'status'])
            ->filter(fn ($v) => !in_array(strtolower(trim((string) $v->status)), $inactiveVehicleStatuses, true))
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->toArray();
        $totalVehicles = count($activeVehicleIds);

        // 2. Active driver capacity (includes Driver & Driver Coordinator, active, not unavailable, valid SIM)
        $minDate = collect($windows)->min(fn ($w) => $w['start']->toDateString());
        $activeDriverIds = User::where('is_active', true)
            ->whereHas('roles', function ($q) {
                $q->whereIn(\Illuminate\Support\Facades\DB::raw('LOWER(name)'), ['driver', 'driver coordinator']);
            })
            ->where(function ($q) {
                $q->whereNull('availability_status')
                  ->orWhere(\Illuminate\Support\Facades\DB::raw('LOWER(availability_status)'), '!=', 'unavailable');
            })
            ->get(['id', 'sim_expiry_date'])
            ->filter(function ($u) use ($minDate) {
                if (empty($u->sim_expiry_date)) {
                    return true;
                }
                return \Carbon\Carbon::parse($u->sim_expiry_date)->toDateString() >= $minDate;
            })
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->toArray();
        $totalDrivers = count($activeDriverIds);

        // 3. Preload active requests once (internal for capacity, all active for scheduled hours preview)
        $allActiveRequests = VehicleRequest::whereNotIn('status', [
                RequestStatus::REJECTED->value,
                RequestStatus::COMPLETED->value,
                RequestStatus::CANCELLED->value,
            ])
            ->with(['operationalTrips', 'itineraries', 'driver', 'vehicle', 'department', 'returnDriver', 'returnVehicle'])
            ->get();

        $activeRequests = $allActiveRequests->filter(
            fn ($q) => !$q->is_external
        );

        $worstSnapshot = null;

        foreach ($windows as $win) {
            $snapshot = self::evaluateWindowAvailability(
                $win['start'],
                $win['end'],
                $activeRequests,
                $activeVehicleIds,
                $activeDriverIds,
                $totalVehicles,
                $totalDrivers,
                $win['label']
            );

            if ($worstSnapshot === null) {
                $worstSnapshot = $snapshot;
            } elseif ($snapshot['is_full'] && !$worstSnapshot['is_full']) {
                $worstSnapshot = $snapshot;
            } elseif ($snapshot['available_vehicles'] + $snapshot['available_drivers'] < $worstSnapshot['available_vehicles'] + $worstSnapshot['available_drivers']) {
                $worstSnapshot = $snapshot;
            }
        }

        $targetDates = collect($windows)
            ->flatMap(fn ($w) => [$w['start']->toDateString(), $w['end']->toDateString()])
            ->unique()
            ->values()
            ->toArray();

        $worstSnapshot['scheduled_requests'] = self::collectScheduledRequestsForDates($allActiveRequests, $targetDates);

        return $worstSnapshot;
    }

    /**
     * Collect scheduled/active request hour summaries intersecting the given target dates.
     */
    private static function collectScheduledRequestsForDates($requests, array $targetDates): array
    {
        if (empty($targetDates)) {
            return [];
        }

        $items = [];

        foreach ($requests as $req) {
            if (!$req->start_time) {
                continue;
            }

            $statusStr = $req->status instanceof \BackedEnum ? $req->status->value : (string) $req->status;
            $statusLabel = match ($statusStr) {
                RequestStatus::DRIVER_ASSIGNED->value     => 'Terjadwal',
                RequestStatus::ON_GOING->value            => 'Sedang Jalan',
                RequestStatus::ASSIGNED_BY_GA->value      => 'Menunggu ACC GA',
                RequestStatus::APPROVED_DEPARTMENT->value,
                RequestStatus::APPROVED_HRD->value,
                RequestStatus::APPROVED_HRD_GA->value,
                RequestStatus::WAITING_DRIVER->value      => 'Menunggu Alokasi',
                RequestStatus::SUBMITTED->value           => 'Menunggu ACC Kadep',
                default                                   => ucfirst(str_replace('_', ' ', $statusStr)),
            };
            $isScheduled = in_array($statusStr, [
                RequestStatus::DRIVER_ASSIGNED->value,
                RequestStatus::ON_GOING->value,
                RequestStatus::ASSIGNED_BY_GA->value,
            ], true);

            // Multi-day itineraries intersecting targetDates
            if ($req->itineraries && $req->itineraries->isNotEmpty()) {
                foreach ($req->itineraries as $it) {
                    if (!$it->date || $it->status === 'completed') {
                        continue;
                    }
                    $itDate = \Carbon\Carbon::parse($it->date)->toDateString();
                    if (!in_array($itDate, $targetDates, true)) {
                        continue;
                    }

                    $mTime = !empty($it->morning_time) ? substr((string) $it->morning_time, 0, 5) : '08:00';
                    $aTime = !empty($it->afternoon_time) ? substr((string) $it->afternoon_time, 0, 5) : null;
                    $timeRange = $aTime
                        ? "Sesi 1: {$mTime} | Sesi 2: {$aTime} WIB"
                        : "Sesi 1: {$mTime} WIB";

                    $vehicleStr = $it->is_external
                        ? ($it->external_license_plate ? "Sewa ({$it->external_license_plate})" : 'Sewa Eksternal')
                        : ($it->vehicle ? "{$it->vehicle->name} ({$it->vehicle->plate_number})" : ($req->vehicle ? "{$req->vehicle->name} ({$req->vehicle->plate_number})" : 'Belum Dialokasikan'));
                    $driverStr = $it->is_external
                        ? ($it->external_driver_name ?: 'Sewa Eksternal')
                        : ($it->driver?->name ?: ($req->driver?->name ?: 'Belum Dialokasikan'));

                    $items[] = [
                        'id'                    => (int) $req->id,
                        'date'                  => $itDate,
                        'date_label'            => \Carbon\Carbon::parse($itDate)->format('d-m-Y'),
                        'start_time'            => $mTime,
                        'end_time'              => $aTime ?: $mTime,
                        'time_range'            => $timeRange,
                        'trip_mode'             => 'multi_day',
                        'return_departure_time' => null,
                        'destination_city'      => $req->destination_city,
                        'department_name'       => $req->department?->name,
                        'vehicle_name'          => $vehicleStr,
                        'driver_name'           => $driverStr,
                        'is_external'           => (bool) ($it->is_external || $req->is_external),
                        'status'                => $statusStr,
                        'status_label'          => $statusLabel,
                        'is_scheduled'          => $isScheduled,
                        '_sort'                 => "{$itDate} {$mTime}",
                    ];
                }
                continue;
            }

            $reqStart = \Carbon\Carbon::parse($req->start_time);
            $reqEnd = $req->end_time
                ? \Carbon\Carbon::parse($req->end_time)
                : $reqStart->copy()->addHours(max(1, (int) ($req->estimated_duration ?: 3)));
            if ($reqEnd->lte($reqStart)) {
                $reqEnd = $reqStart->copy()->addHours(3);
            }

            $startDateStr = $reqStart->toDateString();
            $endDateStr = $reqEnd->toDateString();
            $touchesTarget = false;
            foreach ($targetDates as $td) {
                if ($td >= $startDateStr && $td <= $endDateStr) {
                    $touchesTarget = true;
                    break;
                }
            }
            if (!$touchesTarget) {
                continue;
            }

            $startHm = $reqStart->format('H:i');
            $endHm = $reqEnd->format('H:i');
            $timeRange = $startDateStr === $endDateStr
                ? "{$startHm} - {$endHm} WIB"
                : $reqStart->format('d/m H:i') . ' - ' . $reqEnd->format('d/m H:i') . ' WIB';

            $vehicleStr = $req->is_external
                ? ($req->external_license_plate ? "Sewa ({$req->external_license_plate})" : 'Sewa Eksternal')
                : ($req->vehicle ? "{$req->vehicle->name} ({$req->vehicle->plate_number})" : 'Belum Dialokasikan');
            $driverStr = $req->is_external
                ? ($req->external_driver_name ?: 'Sewa Eksternal')
                : ($req->driver?->name ?: 'Belum Dialokasikan');

            $items[] = [
                'id'                    => (int) $req->id,
                'date'                  => $startDateStr,
                'date_label'            => $reqStart->format('d-m-Y'),
                'start_time'            => $startHm,
                'end_time'              => $endHm,
                'time_range'            => $timeRange,
                'trip_mode'             => $req->trip_mode ?: 'standby',
                'return_departure_time' => $req->return_departure_time ? \Carbon\Carbon::parse($req->return_departure_time)->format('H:i') : null,
                'destination_city'      => $req->destination_city,
                'department_name'       => $req->department?->name,
                'vehicle_name'          => $vehicleStr,
                'driver_name'           => $driverStr,
                'is_external'           => (bool) $req->is_external,
                'status'                => $statusStr,
                'status_label'          => $statusLabel,
                'is_scheduled'          => $isScheduled,
                '_sort'                 => $reqStart->format('Y-m-d H:i'),
            ];
        }

        usort($items, fn ($a, $b) => strcmp($a['_sort'], $b['_sort']));

        return array_map(function ($item) {
            unset($item['_sort']);
            return $item;
        }, $items);
    }

    private static function evaluateWindowAvailability(
        \Carbon\Carbon $winStart,
        \Carbon\Carbon $winEnd,
        $activeRequests,
        array $activeVehicleIds,
        array $activeDriverIds,
        int $totalVehicles,
        int $totalDrivers,
        string $windowLabel
    ): array {
        $busyVehicleIds = [];
        $busyDriverIds = [];
        $pendingCount = 0;
        $countedPendingPools = [];
        $conflictingRequests = 0;

        foreach ($activeRequests as $req) {
            if (!$req->start_time) {
                continue;
            }

            $reqStart = \Carbon\Carbon::parse($req->start_time);
            $reqEnd = $req->end_time
                ? \Carbon\Carbon::parse($req->end_time)
                : $reqStart->copy()->addHours((int) ($req->estimated_duration ?: 3));
            if ($reqEnd->lte($reqStart)) {
                $reqEnd = $reqStart->copy()->addHours(3);
            }

            $matchedThisRequest = false;

            // Multi-day request with itineraries: check each itinerary date's session
            if ($req->itineraries && $req->itineraries->isNotEmpty()) {
                foreach ($req->itineraries as $it) {
                    if ($it->is_external || !$it->date) {
                        continue;
                    }
                    $itDate = \Carbon\Carbon::parse($it->date)->toDateString();
                    $mTime = !empty($it->morning_time) ? substr((string) $it->morning_time, 0, 5) : '08:00';
                    $mStart = \Carbon\Carbon::parse("{$itDate} {$mTime}:00");
                    $mEnd = $mStart->copy()->addHours(3);

                    $aOverlaps = false;
                    if (!empty($it->afternoon_time)) {
                        $aTime = substr((string) $it->afternoon_time, 0, 5);
                        $aStart = \Carbon\Carbon::parse("{$itDate} {$aTime}:00");
                        $aEnd = $aStart->copy()->addHours(3);
                        $aOverlaps = $aStart->lt($winEnd) && $aEnd->gt($winStart);
                    }

                    $mOverlaps = $mStart->lt($winEnd) && $mEnd->gt($winStart);
                    if (!$mOverlaps && !$aOverlaps) {
                        continue;
                    }

                    $matchedThisRequest = true;
                    $vId = $it->vehicle_id ?: $req->vehicle_id;
                    $dId = $it->driver_id ?: $req->driver_id;
                    if ($vId) {
                        $busyVehicleIds[(int) $vId] = true;
                    }
                    if ($dId) {
                        $busyDriverIds[(int) $dId] = true;
                    }
                    if (!$vId && !$dId) {
                        $pendingCount++;
                    }
                }

                if ($matchedThisRequest) {
                    $conflictingRequests++;
                }
                continue;
            }

            // Split trip: check departure & return legs separately
            if ($req->trip_mode === 'split_drop_pickup') {
                $depEnd = $req->departure_checked_in_at
                    ? \Carbon\Carbon::parse($req->departure_checked_in_at)
                    : $reqStart->copy()->addHours(3);
                $depOverlaps = $reqStart->lt($winEnd) && $depEnd->gt($winStart);

                if ($depOverlaps) {
                    $matchedThisRequest = true;
                    if ($req->vehicle_id) {
                        $busyVehicleIds[(int) $req->vehicle_id] = true;
                    }
                    if ($req->driver_id) {
                        $busyDriverIds[(int) $req->driver_id] = true;
                    }
                }

                if ($req->return_departure_time) {
                    $retStart = \Carbon\Carbon::parse($req->return_departure_time);
                    $retOverlaps = $retStart->lt($winEnd) && $reqEnd->gt($winStart);
                    if ($retOverlaps) {
                        $matchedThisRequest = true;
                        $retVeh = $req->return_vehicle_id ?: $req->vehicle_id;
                        $retDrv = $req->return_driver_id ?: $req->driver_id;
                        if ($retVeh) {
                            $busyVehicleIds[(int) $retVeh] = true;
                        }
                        if ($retDrv) {
                            $busyDriverIds[(int) $retDrv] = true;
                        }
                    }
                }

                if ($matchedThisRequest) {
                    $conflictingRequests++;
                }
                continue;
            }

            // Standard / pooled / standby request
            if ($reqStart->lt($winEnd) && $reqEnd->gt($winStart)) {
                $conflictingRequests++;
                $hasSpecificAssignment = false;

                if ($req->vehicle_id) {
                    $busyVehicleIds[(int) $req->vehicle_id] = true;
                    $hasSpecificAssignment = true;
                }
                if ($req->driver_id) {
                    $busyDriverIds[(int) $req->driver_id] = true;
                    $hasSpecificAssignment = true;
                }

                if ($req->operationalTrips && $req->operationalTrips->isNotEmpty()) {
                    foreach ($req->operationalTrips as $trip) {
                        if ($trip->status === 'cancelled') {
                            continue;
                        }
                        $tStart = $trip->start_datetime ? \Carbon\Carbon::parse($trip->start_datetime) : $reqStart;
                        $tEnd = $trip->end_datetime ? \Carbon\Carbon::parse($trip->end_datetime) : $reqEnd;
                        if ($tStart->lt($winEnd) && $tEnd->gt($winStart)) {
                            if ($trip->vehicle_id) {
                                $busyVehicleIds[(int) $trip->vehicle_id] = true;
                                $hasSpecificAssignment = true;
                            }
                            if ($trip->driver_id) {
                                $busyDriverIds[(int) $trip->driver_id] = true;
                                $hasSpecificAssignment = true;
                            }
                        }
                    }
                }

                if (!$hasSpecificAssignment) {
                    $poolKey = $req->pool_group_id ?: ('req_' . $req->id);
                    if (!isset($countedPendingPools[$poolKey])) {
                        $countedPendingPools[$poolKey] = true;
                        $pendingCount++;
                    }
                }
            }
        }

        $usedAssignedVehicles = count(array_intersect(array_keys($busyVehicleIds), $activeVehicleIds));
        $usedAssignedDrivers = count(array_intersect(array_keys($busyDriverIds), $activeDriverIds));

        $usedVehicles = min($totalVehicles, $usedAssignedVehicles + $pendingCount);
        $usedDrivers = min($totalDrivers, $usedAssignedDrivers + $pendingCount);

        $availableVehicles = max(0, $totalVehicles - ($usedAssignedVehicles + $pendingCount));
        $availableDrivers = max(0, $totalDrivers - ($usedAssignedDrivers + $pendingCount));

        $vehicleFull = ($totalVehicles === 0) || ($availableVehicles === 0);
        $driverFull = ($totalDrivers === 0) || ($availableDrivers === 0);
        $isFull = $vehicleFull || $driverFull;

        $resourceLabel = match (true) {
            $vehicleFull && $driverFull => 'kendaraan dan driver operasional',
            $vehicleFull                => 'kendaraan operasional',
            $driverFull                 => 'driver operasional',
            default                     => 'armada operasional',
        };

        $message = $isFull
            ? "Maaf, untuk sesi jam yang dipilih {$resourceLabel} sudah penuh atau sudah terbooking pada jadwal tersebut ({$windowLabel}). Apakah Anda tetap ingin melanjutkan submit? (Nanti jadwal akan disesuaikan / diatur kembali oleh Koordinator Driver)."
            : "Armada & driver operasional tersedia untuk jadwal tersebut.";

        return [
            'is_full'                    => $isFull,
            'vehicle_full'               => $vehicleFull,
            'driver_full'                => $driverFull,
            'total_vehicles'             => $totalVehicles,
            'used_vehicles'              => $usedVehicles,
            'available_vehicles'         => $availableVehicles,
            'total_drivers'              => $totalDrivers,
            'used_drivers'               => $usedDrivers,
            'available_drivers'          => $availableDrivers,
            'conflicting_requests_count' => $conflictingRequests,
            'window_label'               => $windowLabel,
            'message'                    => $message,
        ];
    }
}
