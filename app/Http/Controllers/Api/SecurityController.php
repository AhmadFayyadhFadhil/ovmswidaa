<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Request as VehicleRequest;
use App\Enums\RequestStatus;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;

class SecurityController extends Controller
{
    public function scan(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'qr_code_token' => 'required|string',
            'security_name' => 'required|string|max:255',
            'type'          => 'required|in:checkout,checkin',
            'notes'         => 'nullable|string|max:1000',
            'trip_id'       => 'nullable|integer',
            'itinerary_id'  => 'nullable|integer',
            'session'       => 'nullable|string|in:morning,afternoon',
            'scanned_at'    => 'nullable|string',
            'start_km'      => 'nullable|numeric|min:0',
            'end_km'        => 'nullable|numeric|min:0',
            'additional_passengers' => 'nullable|string|max:1000',
        ]);

        $vehicleRequest = $this->findRequestByToken($validated['qr_code_token']);

        if (!$vehicleRequest) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Permintaan kendaraan tidak ditemukan. Periksa kembali QR Code atau Kode Request.',
            ], 404);
        }

        $tripId = $request->input('trip_id');
        $targetTrip = null;

        if ($tripId && !$vehicleRequest->is_external) {
            $targetTrip = \App\Models\OperationalTrip::where('request_id', $vehicleRequest->id)->find($tripId);
            if (!$targetTrip) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Detail unit kendaraan (trip) tidak ditemukan untuk request ini.'
                ], 404);
            }
        }

        // Validate status: trip must be driver_assigned, on_going, or completed to scan
        if (!in_array($vehicleRequest->status, [RequestStatus::DRIVER_ASSIGNED, RequestStatus::ON_GOING, RequestStatus::COMPLETED], true)) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Status request saat ini (' . $vehicleRequest->status->value . ') tidak valid untuk dipindai Security.',
            ], 422);
        }

        // Validate checkout / checkin conditions per trip
        if ($targetTrip) {
            if ($validated['type'] === 'checkout') {
                if ($targetTrip->security_checked_out_at !== null) {
                    return response()->json([
                        'status'  => 'error',
                        'message' => 'Unit kendaraan ini sudah melakukan check-out (berangkat) sebelumnya.',
                    ], 422);
                }
            } else { // checkin
                if ($targetTrip->security_checked_in_at !== null) {
                    return response()->json([
                        'status'  => 'error',
                        'message' => 'Unit kendaraan ini sudah melakukan check-in (kembali) sebelumnya.',
                    ], 422);
                }
                if ($targetTrip->security_checked_out_at === null && $targetTrip->status !== 'on_going' && $targetTrip->status !== 'completed') {
                    return response()->json([
                        'status'  => 'error',
                        'message' => 'Unit kendaraan ini belum melakukan check-out / belum dimulai.',
                    ], 422);
                }
            }
        } else {
            $itineraryId = $request->input('itinerary_id');
            $todayItinerary = null;

            if ($itineraryId) {
                $todayItinerary = \App\Models\RequestItinerary::where('request_id', $vehicleRequest->id)->find($itineraryId);
            }

            if (!$todayItinerary) {
                $todayItinerary = \App\Models\RequestItinerary::where('request_id', $vehicleRequest->id)
                    ->where('date', now()->format('Y-m-d'))
                    ->first()
                    ?? \App\Models\RequestItinerary::where('request_id', $vehicleRequest->id)
                        ->whereIn('status', ['pending', 'assigned', 'on_going'])
                        ->orderBy('date', 'asc')
                        ->first();
            }

            if ($todayItinerary) {
                if ($validated['type'] === 'checkout') {
                    // 1. Enforce Previous Day Completion Rule
                    $prevUncompletedIt = \App\Models\RequestItinerary::where('request_id', $vehicleRequest->id)
                        ->where('date', '<', $todayItinerary->date->format('Y-m-d'))
                        ->where('status', '!=', 'completed')
                        ->orderBy('date', 'asc')
                        ->first();

                    if ($prevUncompletedIt) {
                        return response()->json([
                            'status'  => 'error',
                            'message' => 'Perjalanan hari sebelumnya (' . $prevUncompletedIt->date->format('d-m-Y') . ') belum selesai. Selesaikan perjalanan hari sebelumnya terlebih dahulu.',
                        ], 422);
                    }

                    // 2. Enforce Morning Session Completion before Afternoon Session
                    $requestedSession = $validated['session'] ?? null;
                    if ($requestedSession === 'afternoon' && !empty($todayItinerary->morning_destination) && $todayItinerary->morning_status !== 'completed') {
                        return response()->json([
                            'status'  => 'error',
                            'message' => 'Sesi perjalanan harus berurutan. Sesi 1 (Pagi) harus diselesaikan terlebih dahulu sebelum Sesi 2 (Sore) dapat dimulai.',
                        ], 422);
                    }

                    $hasActiveMorning = $todayItinerary->morning_status === 'on_going';
                    $hasActiveAfternoon = $todayItinerary->afternoon_status === 'on_going';

                    if ($hasActiveMorning || $hasActiveAfternoon) {
                        return response()->json([
                            'status'  => 'error',
                            'message' => 'Sesi perjalanan saat ini sedang berjalan (ON GOING) dan belum di-checkin.',
                        ], 422);
                    }

                    $morningDone = $todayItinerary->morning_status === 'completed';
                    $afternoonDone = $todayItinerary->afternoon_status === 'completed';

                    if ($morningDone && ($afternoonDone || empty($todayItinerary->afternoon_destination))) {
                        $nextItinerary = \App\Models\RequestItinerary::where('request_id', $vehicleRequest->id)
                            ->where('date', '>', $todayItinerary->date->format('Y-m-d'))
                            ->whereIn('status', ['pending', 'assigned'])
                            ->orderBy('date', 'asc')
                            ->first();

                        if (!$nextItinerary) {
                            return response()->json([
                                'status'  => 'error',
                                'message' => 'Seluruh sesi perjalanan untuk permohonan ini telah selesai.',
                            ], 422);
                        }
                    }
                } else { // checkin
                    $hasActiveMorning = $todayItinerary->morning_status === 'on_going';
                    $hasActiveAfternoon = $todayItinerary->afternoon_status === 'on_going';

                    if (!$hasActiveMorning && !$hasActiveAfternoon && $todayItinerary->status !== 'on_going' && $vehicleRequest->status !== RequestStatus::ON_GOING) {
                        return response()->json([
                            'status'  => 'error',
                            'message' => 'Tidak ada sesi perjalanan yang sedang berjalan (ON GOING) untuk di-checkin.',
                        ], 422);
                    }
                }
            } else {
                if ($vehicleRequest->trip_mode === 'split_drop_pickup') {
                    if ($validated['type'] === 'checkout') {
                        if ($vehicleRequest->departure_checked_out_at === null) {
                            // Stage 1: Checkout Antar OK
                        } elseif ($vehicleRequest->departure_checked_in_at === null) {
                            return response()->json([
                                'status'  => 'error',
                                'message' => 'Sesi Antar sedang berjalan (ON GOING). Harap lakukan check-in kembali ke pabrik terlebih dahulu.',
                            ], 422);
                        } elseif ($vehicleRequest->return_checked_out_at === null) {
                            // Stage 3: Checkout Jemput OK
                        } else {
                            return response()->json([
                                'status'  => 'error',
                                'message' => 'Sesi Penjemputan sudah melakukan check-out sebelumnya.',
                            ], 422);
                        }
                    } else { // checkin
                        if ($vehicleRequest->departure_checked_out_at === null) {
                            return response()->json([
                                'status'  => 'error',
                                'message' => 'Perjalanan belum melakukan check-out Sesi Antar.',
                            ], 422);
                        } elseif ($vehicleRequest->departure_checked_in_at === null) {
                            // Stage 2: Checkin Balik Pabrik OK
                        } elseif ($vehicleRequest->return_checked_out_at === null) {
                            return response()->json([
                                'status'  => 'error',
                                'message' => 'Sesi Jemput belum melakukan check-out (belum berangkat menjemput).',
                            ], 422);
                        } elseif ($vehicleRequest->return_checked_in_at === null) {
                            // Stage 4: Checkin Selesai OK
                        } else {
                            return response()->json([
                                'status'  => 'error',
                                'message' => 'Seluruh rangkaian perjalanan (Antar & Jemput) sudah selesai.',
                            ], 422);
                        }
                    }
                } else {
                    if ($validated['type'] === 'checkout') {
                        if ($vehicleRequest->security_checked_out_at !== null) {
                            return response()->json([
                                'status'  => 'error',
                                'message' => 'Perjalanan ini sudah melakukan check-out (berangkat) sebelumnya.',
                            ], 422);
                        }
                        if ($vehicleRequest->status === RequestStatus::COMPLETED) {
                            return response()->json([
                                'status'  => 'error',
                                'message' => 'Perjalanan ini sudah selesai (completed) dan tidak bisa di-checkout.',
                            ], 422);
                        }

                        if (!$vehicleRequest->is_external) {
                            $targetVehicleId = $targetTrip?->vehicle_id ?? $vehicleRequest->vehicle_id;
                            if ($targetVehicleId) {
                                $unfinished = \App\Services\TripAvailabilityGuardService::getUnfinishedTripForVehicle((int)$targetVehicleId, (int)$vehicleRequest->id, $vehicleRequest->pool_group_id);
                                if ($unfinished) {
                                    return response()->json([
                                        'status'  => 'error',
                                        'message' => 'Check-out gagal: ' . $unfinished['message']
                                    ], 422);
                                }
                            }
                        }
                    } else { // checkin
                        if ($vehicleRequest->security_checked_in_at !== null) {
                            return response()->json([
                                'status'  => 'error',
                                'message' => 'Perjalanan ini sudah melakukan check-in (kembali) sebelumnya.',
                            ], 422);
                        }
                        if ($vehicleRequest->security_checked_out_at === null && $vehicleRequest->status !== RequestStatus::ON_GOING && $vehicleRequest->status !== RequestStatus::COMPLETED) {
                            return response()->json([
                                'status'  => 'error',
                                'message' => 'Perjalanan ini belum melakukan check-out / belum dimulai.',
                            ], 422);
                        }
                    }
                }
            }
        }



        $customMessage = null;

        try {
        \Illuminate\Support\Facades\DB::transaction(function () use ($vehicleRequest, $validated, $targetTrip, &$customMessage) {
            $scanTime = !empty($validated['scanned_at'])
                ? \Carbon\Carbon::parse($validated['scanned_at'], 'Asia/Jakarta')
                : now('Asia/Jakarta');

            $todayItinerary = \App\Models\RequestItinerary::where('request_id', $vehicleRequest->id)
                ->where('date', $scanTime->format('Y-m-d'))
                ->first()
                ?? \App\Models\RequestItinerary::where('request_id', $vehicleRequest->id)
                    ->whereIn('status', ['pending', 'assigned', 'on_going'])
                    ->orderBy('date', 'asc')
                    ->first();

            $inputStartKm = isset($validated['start_km']) && $validated['start_km'] !== '' ? (int)$validated['start_km'] : null;
            $inputEndKm   = isset($validated['end_km']) && $validated['end_km'] !== '' ? (int)$validated['end_km'] : null;
            $additionalPassengers = !empty($validated['additional_passengers']) ? trim($validated['additional_passengers']) : null;

            if ($validated['type'] === 'checkout') {
                if ($targetTrip) {
                    $targetTripData = [
                        'status' => 'on_going',
                        'start_datetime' => $targetTrip->start_datetime ?? $scanTime,
                        'security_checked_out_at' => $scanTime,
                        'security_checkout_by' => $validated['security_name'],
                        'security_checkout_notes' => $validated['notes'] ?? null,
                    ];
                    if ($inputStartKm !== null) {
                        $targetTripData['start_km'] = $inputStartKm;
                    }
                    if ($additionalPassengers !== null) {
                        $targetTripData['additional_passengers'] = $additionalPassengers;
                    }
                    $targetTrip->update($targetTripData);

                    if ($targetTrip->driver) {
                        $targetTrip->driver->update(['availability_status' => 'on_trip']);
                    }
                    if ($targetTrip->vehicle) {
                        $vData = ['status' => 'In Use'];
                        if ($inputStartKm !== null) {
                            $vData['odometer'] = $inputStartKm;
                        }
                        $targetTrip->vehicle->update($vData);
                    }

                    if ($vehicleRequest->status !== RequestStatus::ON_GOING) {
                        $reqData = [
                            'status' => RequestStatus::ON_GOING,
                            'started_at' => $vehicleRequest->started_at ?? $scanTime,
                            'security_checked_out_at' => $vehicleRequest->security_checked_out_at ?? $scanTime,
                            'security_checkout_by' => $vehicleRequest->security_checkout_by ?? $validated['security_name'],
                            'security_checkout_notes' => $vehicleRequest->security_checkout_notes ?? $validated['notes'] ?? null,
                        ];
                        if ($inputStartKm !== null) {
                            $reqData['start_km'] = $inputStartKm;
                        }
                        if ($additionalPassengers !== null) {
                            $reqData['additional_passengers'] = $additionalPassengers;
                        }
                        $vehicleRequest->update($reqData);
                    }
                } else if ($todayItinerary) {
                    $driver = $todayItinerary->driver ?? $vehicleRequest->driver;
                    $vehicle = $todayItinerary->vehicle ?? $vehicleRequest->vehicle;

                    if ($todayItinerary->morning_status !== 'completed' && $todayItinerary->morning_status !== 'on_going') {
                        // Checkout Sesi 1
                        $itData = [
                            'morning_status' => 'on_going',
                            'morning_checked_out_at' => $scanTime,
                            'morning_checkout_by' => $validated['security_name'],
                            'morning_checkout_notes' => $validated['notes'] ?? null,
                            'status' => 'on_going',
                            'security_checked_out_at' => $todayItinerary->security_checked_out_at ?? $scanTime,
                        ];
                        if ($inputStartKm !== null) {
                            $itData['start_km'] = $inputStartKm;
                        }
                        if ($additionalPassengers !== null) {
                            $itData['additional_passengers'] = $additionalPassengers;
                        }
                        $todayItinerary->update($itData);

                        if ($driver) {
                            $driver->update(['availability_status' => 'on_trip']);
                        }
                        if ($vehicle) {
                            $vData = ['status' => 'In Use'];
                            if ($inputStartKm !== null) {
                                $vData['odometer'] = $inputStartKm;
                            }
                            $vehicle->update($vData);
                        }

                        $reqData = [
                            'status' => RequestStatus::ON_GOING,
                            'started_at' => $vehicleRequest->started_at ?? $scanTime,
                            'security_checked_out_at' => $vehicleRequest->security_checked_out_at ?? $scanTime,
                            'security_checkout_by' => $vehicleRequest->security_checkout_by ?? $validated['security_name'],
                            'security_checkout_notes' => $vehicleRequest->security_checkout_notes ?? $validated['notes'] ?? null,
                        ];
                        if ($inputStartKm !== null) {
                            $reqData['start_km'] = $inputStartKm;
                        }
                        if ($additionalPassengers !== null) {
                            $reqData['additional_passengers'] = $additionalPassengers;
                        }
                        $vehicleRequest->update($reqData);

                        $customMessage = 'Scan Checkout Sesi 1 (' . ($todayItinerary->morning_destination ?? 'Perjalanan Pagi') . ') berhasil. Status Driver & Mobil: ON TRIP.';
                    } else if ($todayItinerary->morning_status === 'completed' && $todayItinerary->afternoon_status !== 'completed') {
                        // Checkout Sesi 2
                        $itData = [
                            'afternoon_status' => 'on_going',
                            'afternoon_checked_out_at' => $scanTime,
                            'afternoon_checkout_by' => $validated['security_name'],
                            'afternoon_checkout_notes' => $validated['notes'] ?? null,
                            'status' => 'on_going',
                        ];
                        if ($inputStartKm !== null) {
                            $itData['start_km'] = $inputStartKm;
                        }
                        if ($additionalPassengers !== null) {
                            $itData['additional_passengers'] = $additionalPassengers;
                        }
                        $todayItinerary->update($itData);

                        if ($driver) {
                            $driver->update(['availability_status' => 'on_trip']);
                        }
                        if ($vehicle) {
                            $vData = ['status' => 'In Use'];
                            if ($inputStartKm !== null) {
                                $vData['odometer'] = $inputStartKm;
                            }
                            $vehicle->update($vData);
                        }

                        $reqData = ['status' => RequestStatus::ON_GOING];
                        if ($inputStartKm !== null) {
                            $reqData['start_km'] = $inputStartKm;
                        }
                        if ($additionalPassengers !== null) {
                            $reqData['additional_passengers'] = $additionalPassengers;
                        }
                        $vehicleRequest->update($reqData);

                        $customMessage = 'Scan Checkout Sesi 2 (' . ($todayItinerary->afternoon_destination ?? 'Perjalanan Sore') . ') berhasil. Status Driver & Mobil: ON TRIP.';
                    }
                } else {
                    if ($vehicleRequest->trip_mode === 'split_drop_pickup') {
                        if ($vehicleRequest->departure_checked_out_at === null) {
                            // STAGE 1: Checkout Sesi Antar
                            $reqData = [
                                'status'                   => RequestStatus::ON_GOING,
                                'started_at'               => $vehicleRequest->started_at ?? $scanTime,
                                'security_checked_out_at'  => $scanTime,
                                'security_checkout_by'     => $validated['security_name'],
                                'security_checkout_notes'  => $validated['notes'] ?? null,
                                'departure_checked_out_at' => $scanTime,
                                'departure_checkout_by'    => $validated['security_name'],
                            ];
                            if ($inputStartKm !== null) {
                                $reqData['departure_start_km'] = $inputStartKm;
                                $reqData['start_km']           = $inputStartKm;
                            }
                            if ($additionalPassengers !== null) {
                                $reqData['additional_passengers'] = $additionalPassengers;
                            }
                            $vehicleRequest->update($reqData);

                            // Update OperationalTrip Sesi Antar
                            $trip1 = \App\Models\OperationalTrip::where('request_id', $vehicleRequest->id)
                                ->where('driver_id', $vehicleRequest->driver_id)
                                ->orderBy('id', 'asc')
                                ->first();
                            if ($trip1) {
                                $t1Data = [
                                    'status'                  => 'on_going',
                                    'security_checked_out_at' => $scanTime,
                                    'security_checkout_by'    => $validated['security_name'],
                                ];
                                if ($inputStartKm !== null) {
                                    $t1Data['start_km'] = $inputStartKm;
                                }
                                $trip1->update($t1Data);
                            }

                            if ($vehicleRequest->driver) {
                                $vehicleRequest->driver->update(['availability_status' => 'on_trip']);
                            }
                            if ($vehicleRequest->vehicle) {
                                $vData = ['status' => 'In Use'];
                                if ($inputStartKm !== null) {
                                    $vData['odometer'] = $inputStartKm;
                                }
                                $vehicleRequest->vehicle->update($vData);
                            }

                            if ($vehicleRequest->pool_group_id) {
                                $otherPooledReqs = VehicleRequest::where('pool_group_id', $vehicleRequest->pool_group_id)
                                    ->where('id', '!=', $vehicleRequest->id)
                                    ->whereNotIn('status', [RequestStatus::COMPLETED, RequestStatus::CANCELLED, RequestStatus::REJECTED])
                                    ->get();

                                foreach ($otherPooledReqs as $otherReq) {
                                    if ($otherReq->driver_id == $vehicleRequest->driver_id) {
                                        $otherReqData = [
                                            'status'                   => RequestStatus::ON_GOING,
                                            'departure_checked_out_at' => $scanTime,
                                            'departure_checkout_by'    => $validated['security_name'],
                                        ];
                                        if ($inputStartKm !== null) {
                                            $otherReqData['departure_start_km'] = $inputStartKm;
                                            $otherReqData['start_km']           = $inputStartKm;
                                        }
                                        $otherReq->update($otherReqData);

                                        $otherTrip1 = \App\Models\OperationalTrip::where('request_id', $otherReq->id)
                                            ->where('driver_id', $vehicleRequest->driver_id)
                                            ->orderBy('id', 'asc')
                                            ->first();
                                        if ($otherTrip1) {
                                            $ot1Data = [
                                                'status'                  => 'on_going',
                                                'security_checked_out_at' => $scanTime,
                                                'security_checkout_by'    => $validated['security_name'],
                                            ];
                                            if ($inputStartKm !== null) {
                                                $ot1Data['start_km'] = $inputStartKm;
                                            }
                                            $otherTrip1->update($ot1Data);
                                        }
                                    }
                                }
                                $customMessage = 'Scan Checkout Rombongan Perjalanan Gabungan (' . ($otherPooledReqs->count() + 1) . ' permohonan) Sesi Antar berhasil. Driver (' . ($vehicleRequest->driver?->name ?? 'Driver') . ') & Kendaraan berangkat.';
                            } else {
                                $customMessage = 'Scan Checkout Sesi Antar berhasil. Driver (' . ($vehicleRequest->driver?->name ?? 'Driver') . ') & Kendaraan berangkat mengantar.';
                            }
                        } else {
                            // STAGE 3: Checkout Sesi Jemput
                            $retDriver = $vehicleRequest->returnDriver ?? $vehicleRequest->driver;
                            $retVehicle = $vehicleRequest->returnVehicle ?? $vehicleRequest->vehicle;

                            $reqData = [
                                'status'                => RequestStatus::ON_GOING,
                                'return_checked_out_at' => $scanTime,
                                'return_checkout_by'    => $validated['security_name'],
                            ];
                            if ($inputStartKm !== null) {
                                $reqData['return_start_km'] = $inputStartKm;
                            }
                            $vehicleRequest->update($reqData);

                            // Update OperationalTrip Sesi Jemput
                            $retDriverId = $vehicleRequest->return_driver_id ?? $vehicleRequest->driver_id;
                            $trip2 = \App\Models\OperationalTrip::where('request_id', $vehicleRequest->id)
                                ->where('driver_id', $retDriverId)
                                ->orderBy('id', 'desc')
                                ->first();
                            if ($trip2) {
                                $t2Data = [
                                    'status'                  => 'on_going',
                                    'security_checked_out_at' => $scanTime,
                                    'security_checkout_by'    => $validated['security_name'],
                                ];
                                if ($inputStartKm !== null) {
                                    $t2Data['start_km'] = $inputStartKm;
                                }
                                $trip2->update($t2Data);
                            }

                            if ($retDriver) {
                                $retDriver->update(['availability_status' => 'on_trip']);
                            }
                            if ($retVehicle) {
                                $vData = ['status' => 'In Use'];
                                if ($inputStartKm !== null) {
                                    $vData['odometer'] = $inputStartKm;
                                }
                                $retVehicle->update($vData);
                            }

                            if ($vehicleRequest->pool_group_id) {
                                $otherPooledReqs = VehicleRequest::where('pool_group_id', $vehicleRequest->pool_group_id)
                                    ->where('id', '!=', $vehicleRequest->id)
                                    ->whereNotIn('status', [RequestStatus::COMPLETED, RequestStatus::CANCELLED, RequestStatus::REJECTED])
                                    ->get();

                                foreach ($otherPooledReqs as $otherReq) {
                                    $otherRetDriverId = $otherReq->return_driver_id ?? $otherReq->driver_id;
                                    if ($otherRetDriverId == $retDriverId) {
                                        $otherReqData = [
                                            'status'                => RequestStatus::ON_GOING,
                                            'return_checked_out_at' => $scanTime,
                                            'return_checkout_by'    => $validated['security_name'],
                                        ];
                                        if ($inputStartKm !== null) {
                                            $otherReqData['return_start_km'] = $inputStartKm;
                                        }
                                        $otherReq->update($otherReqData);

                                        $otherTrip2 = \App\Models\OperationalTrip::where('request_id', $otherReq->id)
                                            ->where('driver_id', $otherRetDriverId)
                                            ->orderBy('id', 'desc')
                                            ->first();
                                        if ($otherTrip2) {
                                            $ot2Data = [
                                                'status'                  => 'on_going',
                                                'security_checked_out_at' => $scanTime,
                                                'security_checkout_by'    => $validated['security_name'],
                                            ];
                                            if ($inputStartKm !== null) {
                                                $ot2Data['start_km'] = $inputStartKm;
                                            }
                                            $otherTrip2->update($ot2Data);
                                        }
                                    }
                                }
                                $customMessage = 'Scan Checkout Rombongan Perjalanan Gabungan Sesi Jemput berhasil. Driver (' . ($retDriver?->name ?? 'Driver') . ') berangkat menjemput.';
                            } else {
                                $customMessage = 'Scan Checkout Sesi Jemput berhasil. Driver (' . ($retDriver?->name ?? 'Driver') . ') berangkat menjemput.';
                            }
                        }
                    } else {
                        $reqData = [
                            'status'                  => RequestStatus::ON_GOING,
                            'started_at'              => $vehicleRequest->started_at ?? $scanTime,
                            'security_checked_out_at' => $scanTime,
                            'security_checkout_by'    => $validated['security_name'],
                            'security_checkout_notes' => $validated['notes'] ?? null,
                        ];
                        if ($inputStartKm !== null) {
                            $reqData['start_km'] = $inputStartKm;
                        }
                        if ($additionalPassengers !== null) {
                            $reqData['additional_passengers'] = $additionalPassengers;
                        }
                        $vehicleRequest->update($reqData);

                        if (!$vehicleRequest->is_external) {
                            $trips = \App\Models\OperationalTrip::where('request_id', $vehicleRequest->id)->with(['driver', 'vehicle'])->get();
                            foreach ($trips as $trip) {
                                $tData = [
                                    'status' => 'on_going',
                                    'start_datetime' => $trip->start_datetime ?? $scanTime,
                                    'security_checked_out_at' => $scanTime,
                                    'security_checkout_by' => $validated['security_name'],
                                    'security_checkout_notes' => $validated['notes'] ?? null,
                                ];
                                if ($inputStartKm !== null) {
                                    $tData['start_km'] = $inputStartKm;
                                }
                                if ($additionalPassengers !== null) {
                                    $tData['additional_passengers'] = $additionalPassengers;
                                }
                                $trip->update($tData);

                                if ($trip->driver) {
                                    $trip->driver->update(['availability_status' => 'on_trip']);
                                }
                                if ($trip->vehicle) {
                                    $vData = ['status' => 'In Use'];
                                    if ($inputStartKm !== null) {
                                        $vData['odometer'] = $inputStartKm;
                                    }
                                    $trip->vehicle->update($vData);
                                }
                            }
                        }

                        if ($vehicleRequest->pool_group_id) {
                            $otherPooledReqs = VehicleRequest::where('pool_group_id', $vehicleRequest->pool_group_id)
                                ->where('id', '!=', $vehicleRequest->id)
                                ->whereNotIn('status', [RequestStatus::COMPLETED, RequestStatus::CANCELLED, RequestStatus::REJECTED])
                                ->get();

                            foreach ($otherPooledReqs as $otherReq) {
                                $otherReqData = [
                                    'status'                  => RequestStatus::ON_GOING,
                                    'started_at'              => $otherReq->started_at ?? $scanTime,
                                    'security_checked_out_at' => $scanTime,
                                    'security_checkout_by'    => $validated['security_name'],
                                    'security_checkout_notes' => $validated['notes'] ?? null,
                                ];
                                if ($inputStartKm !== null) {
                                    $otherReqData['start_km'] = $inputStartKm;
                                }
                                $otherReq->update($otherReqData);

                                if (!$otherReq->is_external) {
                                    $otherTripData = [
                                        'status'                  => 'on_going',
                                        'security_checked_out_at' => $scanTime,
                                        'security_checkout_by'    => $validated['security_name'],
                                        'security_checkout_notes' => $validated['notes'] ?? null,
                                    ];
                                    if ($inputStartKm !== null) {
                                        $otherTripData['start_km'] = $inputStartKm;
                                    }
                                    \App\Models\OperationalTrip::where('request_id', $otherReq->id)
                                        ->whereNotIn('status', ['completed', 'cancelled'])
                                        ->update($otherTripData);
                                }
                            }
                            $customMessage = 'Scan Checkout Rombongan Perjalanan Gabungan (' . ($otherPooledReqs->count() + 1) . ' permohonan) berhasil. Driver (' . ($vehicleRequest->driver?->name ?? 'Driver') . ') & Kendaraan berangkat.';
                        }
                    }
                }
            } else { // Check-IN
                if ($targetTrip) {
                    $effectiveEndKm = $inputEndKm ?? $targetTrip->end_km ?? $vehicleRequest->end_km;
                    $stKm = $targetTrip->start_km ?? $vehicleRequest->start_km ?? 0;
                    $totKm = ($effectiveEndKm !== null) ? max(0, $effectiveEndKm - $stKm) : null;

                    $targetTripData = [
                        'security_checked_in_at' => $scanTime,
                        'security_checkin_by'    => $validated['security_name'],
                        'security_checkin_notes' => $validated['notes'] ?? null,
                    ];
                    if ($effectiveEndKm !== null) {
                        $targetTripData['status'] = 'completed';
                        $targetTripData['end_datetime'] = $targetTrip->end_datetime ?? $scanTime;
                        $targetTripData['end_km'] = $effectiveEndKm;
                        $targetTripData['total_km'] = $totKm;
                    }
                    $targetTrip->update($targetTripData);

                    if ($effectiveEndKm !== null) {
                        if ($targetTrip->driver_id) {
                            \App\Services\DriverTaskQueueService::restorePendingDriverDuty($targetTrip->driver_id);
                        }
                        if ($targetTrip->vehicle) {
                            $targetTrip->vehicle->update([
                                'status'   => 'Available',
                                'odometer' => $effectiveEndKm,
                            ]);
                        }
                    }

                    $allTripsCount = \App\Models\OperationalTrip::where('request_id', $vehicleRequest->id)->count();
                    $completedTripsCount = \App\Models\OperationalTrip::where('request_id', $vehicleRequest->id)->where('status', 'completed')->count();

                    $reqData = [
                        'security_checked_in_at' => $scanTime,
                        'security_checkin_by'    => $validated['security_name'],
                        'security_checkin_notes' => $validated['notes'] ?? null,
                    ];
                    if ($effectiveEndKm !== null && $completedTripsCount >= $allTripsCount) {
                        $reqData['status'] = RequestStatus::COMPLETED;
                        $reqData['completed_at'] = $vehicleRequest->completed_at ?? $scanTime;
                        $stKmReq = $vehicleRequest->start_km ?? $stKm ?? 0;
                        $reqData['end_km'] = $effectiveEndKm;
                        $reqData['total_km'] = max(0, $effectiveEndKm - $stKmReq);
                    }
                    $vehicleRequest->update($reqData);
                } else if ($todayItinerary) {
                    $driver = $todayItinerary->driver ?? $vehicleRequest->driver;
                    $vehicle = $todayItinerary->vehicle ?? $vehicleRequest->vehicle;

                    $effectiveEndKm = $inputEndKm ?? $todayItinerary->end_km ?? $vehicleRequest->end_km;
                    $stKm = $todayItinerary->start_km ?? $vehicleRequest->start_km ?? 0;
                    $totKm = ($effectiveEndKm !== null) ? max(0, $effectiveEndKm - $stKm) : null;

                    if ($todayItinerary->morning_status === 'on_going') {
                        $itData = [
                            'morning_checked_in_at' => $scanTime,
                            'morning_checkin_by'    => $validated['security_name'],
                            'morning_checkin_notes' => $validated['notes'] ?? null,
                        ];
                        if ($effectiveEndKm !== null || $vehicleRequest->is_external) {
                            $itData['morning_status'] = 'completed';
                            if ($effectiveEndKm !== null) {
                                $itData['end_km'] = $effectiveEndKm;
                                $itData['total_km'] = $totKm;
                            }
                        }
                        $todayItinerary->update($itData);

                        if ($effectiveEndKm !== null) {
                            if ($driver) {
                                \App\Services\DriverTaskQueueService::restorePendingDriverDuty($driver->id);
                            }
                            if ($vehicle) {
                                $vehicle->update([
                                    'status'   => 'Available',
                                    'odometer' => $effectiveEndKm,
                                ]);
                            }
                        }

                        if (empty($todayItinerary->afternoon_destination)) {
                            $upd = ['security_checked_in_at' => $scanTime];
                            if ($effectiveEndKm !== null || $vehicleRequest->is_external) {
                                $upd['status'] = 'completed';
                            }
                            $todayItinerary->update($upd);
                        }

                        $allCount = \App\Models\RequestItinerary::where('request_id', $vehicleRequest->id)->count();
                        $doneCount = \App\Models\RequestItinerary::where('request_id', $vehicleRequest->id)->where('status', 'completed')->count();
                        if (($effectiveEndKm !== null || $vehicleRequest->is_external) && $doneCount >= $allCount) {
                            $stKmReq = $vehicleRequest->start_km ?? $stKm ?? 0;
                            $vehicleRequest->update([
                                'status'                 => RequestStatus::COMPLETED,
                                'completed_at'           => $vehicleRequest->completed_at ?? $scanTime,
                                'security_checked_in_at' => $scanTime,
                                'security_checkin_by'    => $validated['security_name'],
                                'security_checkin_notes' => $validated['notes'] ?? null,
                                'end_km'                 => $effectiveEndKm,
                                'total_km'               => $effectiveEndKm !== null ? max(0, $effectiveEndKm - $stKmReq) : null,
                            ]);
                        } else {
                            $vehicleRequest->update([
                                'security_checked_in_at' => $scanTime,
                                'security_checkin_by'    => $validated['security_name'],
                                'security_checkin_notes' => $validated['notes'] ?? null,
                            ]);
                        }

                        $customMessage = ($effectiveEndKm !== null || $vehicleRequest->is_external)
                            ? 'Scan Checkin Sesi 1 berhasil. Status perjalanan telah diperbarui.' 
                            : 'Scan Checkin Sesi 1 berhasil. Menunggu driver menginput KM Akhir spidometer.';
                    } else if ($todayItinerary->afternoon_status === 'on_going') {
                        $itData = [
                            'afternoon_checked_in_at' => $scanTime,
                            'afternoon_checkin_by'    => $validated['security_name'],
                            'afternoon_checkin_notes' => $validated['notes'] ?? null,
                            'security_checked_in_at'  => $scanTime,
                        ];
                        if ($effectiveEndKm !== null || $vehicleRequest->is_external) {
                            $itData['afternoon_status'] = 'completed';
                            $itData['status'] = 'completed';
                            if ($effectiveEndKm !== null) {
                                $itData['end_km'] = $effectiveEndKm;
                                $itData['total_km'] = $totKm;
                            }
                        }
                        $todayItinerary->update($itData);

                        if ($effectiveEndKm !== null) {
                            if ($driver) {
                                \App\Services\DriverTaskQueueService::restorePendingDriverDuty($driver->id);
                            }
                            if ($vehicle) {
                                $vehicle->update([
                                    'status'   => 'Available',
                                    'odometer' => $effectiveEndKm,
                                ]);
                            }
                        }

                        $allCount = \App\Models\RequestItinerary::where('request_id', $vehicleRequest->id)->count();
                        $doneCount = \App\Models\RequestItinerary::where('request_id', $vehicleRequest->id)->where('status', 'completed')->count();
                        if (($effectiveEndKm !== null || $vehicleRequest->is_external) && $doneCount >= $allCount) {
                            $stKmReq = $vehicleRequest->start_km ?? $stKm ?? 0;
                            $vehicleRequest->update([
                                'status'                 => RequestStatus::COMPLETED,
                                'completed_at'           => $vehicleRequest->completed_at ?? $scanTime,
                                'security_checked_in_at' => $scanTime,
                                'security_checkin_by'    => $validated['security_name'],
                                'security_checkin_notes' => $validated['notes'] ?? null,
                                'end_km'                 => $effectiveEndKm,
                                'total_km'               => $effectiveEndKm !== null ? max(0, $effectiveEndKm - $stKmReq) : null,
                            ]);
                        } else {
                            $vehicleRequest->update([
                                'security_checked_in_at' => $scanTime,
                                'security_checkin_by'    => $validated['security_name'],
                                'security_checkin_notes' => $validated['notes'] ?? null,
                            ]);
                        }

                        $customMessage = ($effectiveEndKm !== null || $vehicleRequest->is_external)
                            ? 'Scan Checkin Sesi 2 berhasil. Seluruh sesi perjalanan telah selesai.' 
                            : 'Scan Checkin Sesi 2 berhasil. Menunggu driver menginput KM Akhir spidometer.';
                    }
                } else {
                    if ($vehicleRequest->trip_mode === 'split_drop_pickup') {
                        if ($vehicleRequest->departure_checked_in_at === null) {
                            // STAGE 2: Checkin Balik Pabrik (Sesi Antar Selesai)
                            $depStartKm = $vehicleRequest->departure_start_km ?? $vehicleRequest->start_km ?? 0;
                            if ($inputEndKm !== null && $depStartKm > 0 && $inputEndKm < $depStartKm) {
                                return response()->json([
                                    'status'  => 'error',
                                    'message' => 'KM Akhir Sesi Antar (' . number_format($inputEndKm, 0, ',', '.') . ' KM) tidak boleh lebih kecil dari KM Awal (' . number_format($depStartKm, 0, ',', '.') . ' KM).'
                                ], 422);
                            }

                            $depEffectiveEndKm = $inputEndKm ?? $depStartKm;
                            $depTotKm = ($inputEndKm !== null) ? max(0, $depEffectiveEndKm - $depStartKm) : null;

                            $reqData = [
                                'status'                  => RequestStatus::DRIVER_ASSIGNED,
                                'departure_checked_in_at' => $scanTime,
                                'departure_checkin_by'    => $validated['security_name'],
                            ];
                            if ($inputEndKm !== null) {
                                $reqData['departure_end_km']   = $depEffectiveEndKm;
                                $reqData['departure_total_km'] = $depTotKm;
                            }
                            $vehicleRequest->update($reqData);

                            // Update OperationalTrip Sesi Antar
                            $trip1 = \App\Models\OperationalTrip::where('request_id', $vehicleRequest->id)
                                ->where('driver_id', $vehicleRequest->driver_id)
                                ->orderBy('id', 'asc')
                                ->first();
                            if ($trip1) {
                                $t1Data = [
                                    'status'                 => 'completed',
                                    'security_checked_in_at' => $scanTime,
                                    'security_checkin_by'    => $validated['security_name'],
                                ];
                                if ($inputEndKm !== null) {
                                    $t1Data['end_km'] = $depEffectiveEndKm;
                                    $t1Data['total_km'] = $depTotKm;
                                }
                                $trip1->update($t1Data);
                            }

                            // Bebaskan Driver 1 & Mobil 1 kembali ke pool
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

                            if ($vehicleRequest->pool_group_id) {
                                $otherPooledReqs = VehicleRequest::where('pool_group_id', $vehicleRequest->pool_group_id)
                                    ->where('id', '!=', $vehicleRequest->id)
                                    ->whereNotIn('status', [RequestStatus::COMPLETED, RequestStatus::CANCELLED, RequestStatus::REJECTED])
                                    ->get();

                                foreach ($otherPooledReqs as $otherReq) {
                                    if ($otherReq->driver_id == $vehicleRequest->driver_id) {
                                        $otherReqData = [
                                            'status'                  => RequestStatus::DRIVER_ASSIGNED,
                                            'departure_checked_in_at' => $scanTime,
                                            'departure_checkin_by'    => $validated['security_name'],
                                        ];
                                        if ($inputEndKm !== null) {
                                            $otherReqData['departure_end_km']   = $depEffectiveEndKm;
                                            $otherReqData['departure_total_km'] = $depTotKm;
                                        }
                                        $otherReq->update($otherReqData);

                                        $otherTrip1 = \App\Models\OperationalTrip::where('request_id', $otherReq->id)
                                            ->where('driver_id', $vehicleRequest->driver_id)
                                            ->orderBy('id', 'asc')
                                            ->first();
                                        if ($otherTrip1) {
                                            $ot1Data = [
                                                'status'                 => 'completed',
                                                'security_checked_in_at' => $scanTime,
                                                'security_checkin_by'    => $validated['security_name'],
                                            ];
                                            if ($inputEndKm !== null) {
                                                $ot1Data['end_km'] = $depEffectiveEndKm;
                                                $ot1Data['total_km'] = $depTotKm;
                                            }
                                            $otherTrip1->update($ot1Data);
                                        }
                                    }
                                }
                                $customMessage = 'Scan Checkin Rombongan Perjalanan Gabungan (' . ($otherPooledReqs->count() + 1) . ' permohonan) Sesi Antar berhasil. Driver (' . ($vehicleRequest->driver?->name ?? 'Driver') . ') & Kendaraan telah kembali ke pabrik.';
                            } else {
                                $customMessage = 'Scan Checkin Sesi Antar berhasil. Driver (' . ($vehicleRequest->driver?->name ?? 'Driver') . ') & Kendaraan telah kembali ke pabrik dan siap untuk tugas lain.';
                            }
                        } else {
                            // STAGE 4: Checkin Selesai (Sesi Jemput Selesai)
                            $retStartKm = $vehicleRequest->return_start_km ?? 0;
                            if ($inputEndKm !== null && $retStartKm > 0 && $inputEndKm < $retStartKm) {
                                return response()->json([
                                    'status'  => 'error',
                                    'message' => 'KM Akhir Sesi Jemput (' . number_format($inputEndKm, 0, ',', '.') . ' KM) tidak boleh lebih kecil dari KM Awal (' . number_format($retStartKm, 0, ',', '.') . ' KM).'
                                ], 422);
                            }

                            $retEffectiveEndKm = $inputEndKm ?? $retStartKm;
                            $retTotKm = ($inputEndKm !== null) ? max(0, $retEffectiveEndKm - $retStartKm) : null;
                            $totalKmCombined = ($vehicleRequest->departure_total_km ?? 0) + ($retTotKm ?? 0);

                            $reqData = [
                                'status'                 => RequestStatus::COMPLETED,
                                'completed_at'           => $scanTime,
                                'security_checked_in_at' => $scanTime,
                                'security_checkin_by'    => $validated['security_name'],
                                'security_checkin_notes' => $validated['notes'] ?? null,
                                'return_checked_in_at'   => $scanTime,
                                'return_checkin_by'      => $validated['security_name'],
                            ];
                            if ($inputEndKm !== null) {
                                $reqData['return_end_km']   = $retEffectiveEndKm;
                                $reqData['return_total_km'] = $retTotKm;
                                $reqData['end_km']          = $retEffectiveEndKm;
                                $reqData['total_km']        = $totalKmCombined;
                            }
                            $vehicleRequest->update($reqData);

                            $retDriver = $vehicleRequest->returnDriver ?? $vehicleRequest->driver;
                            $retVehicle = $vehicleRequest->returnVehicle ?? $vehicleRequest->vehicle;

                            // Update OperationalTrip Sesi Jemput
                            $retDriverId = $vehicleRequest->return_driver_id ?? $vehicleRequest->driver_id;
                            $trip2 = \App\Models\OperationalTrip::where('request_id', $vehicleRequest->id)
                                ->where('driver_id', $retDriverId)
                                ->orderBy('id', 'desc')
                                ->first();
                            if ($trip2) {
                                $t2Data = [
                                    'status'                 => 'completed',
                                    'security_checked_in_at' => $scanTime,
                                    'security_checkin_by'    => $validated['security_name'],
                                ];
                                if ($inputEndKm !== null) {
                                    $t2Data['end_km'] = $retEffectiveEndKm;
                                    $t2Data['total_km'] = $retTotKm;
                                }
                                $trip2->update($t2Data);
                            }

                            if ($retDriver) {
                                \App\Services\DriverTaskQueueService::restorePendingDriverDuty($retDriver->id);
                            }
                            if ($retVehicle) {
                                $vData = ['status' => 'Available'];
                                if ($inputEndKm !== null) {
                                    $vData['odometer'] = $retEffectiveEndKm;
                                }
                                $retVehicle->update($vData);
                            }

                            if ($vehicleRequest->pool_group_id) {
                                $otherPooledReqs = VehicleRequest::where('pool_group_id', $vehicleRequest->pool_group_id)
                                    ->where('id', '!=', $vehicleRequest->id)
                                    ->whereNotIn('status', [RequestStatus::CANCELLED, RequestStatus::REJECTED])
                                    ->get();

                                foreach ($otherPooledReqs as $otherReq) {
                                    $otherRetDriverId = $otherReq->return_driver_id ?? $otherReq->driver_id;
                                    if ($otherRetDriverId == $retDriverId) {
                                        $otherTotKmCombined = ($otherReq->departure_total_km ?? 0) + ($retTotKm ?? 0);
                                        $otherReqData = [
                                            'status'                 => RequestStatus::COMPLETED,
                                            'completed_at'           => $scanTime,
                                            'security_checked_in_at' => $scanTime,
                                            'security_checkin_by'    => $validated['security_name'],
                                            'security_checkin_notes' => $validated['notes'] ?? null,
                                            'return_checked_in_at'   => $scanTime,
                                            'return_checkin_by'      => $validated['security_name'],
                                        ];
                                        if ($inputEndKm !== null) {
                                            $otherReqData['return_end_km']   = $retEffectiveEndKm;
                                            $otherReqData['return_total_km'] = $retTotKm;
                                            $otherReqData['end_km']          = $retEffectiveEndKm;
                                            $otherReqData['total_km']        = $otherTotKmCombined;
                                        }
                                        $otherReq->update($otherReqData);

                                        $otherTrip2 = \App\Models\OperationalTrip::where('request_id', $otherReq->id)
                                            ->where('driver_id', $otherRetDriverId)
                                            ->orderBy('id', 'desc')
                                            ->first();
                                        if ($otherTrip2) {
                                            $ot2Data = [
                                                'status'                 => 'completed',
                                                'security_checked_in_at' => $scanTime,
                                                'security_checkin_by'    => $validated['security_name'],
                                            ];
                                            if ($inputEndKm !== null) {
                                                $ot2Data['end_km'] = $retEffectiveEndKm;
                                                $ot2Data['total_km'] = $retTotKm;
                                            }
                                            $otherTrip2->update($ot2Data);
                                        }
                                    }
                                }
                                $customMessage = 'Scan Checkin Rombongan Perjalanan Gabungan Sesi Jemput berhasil. Seluruh rangkaian perjalanan telah SELESAI (Completed). Total KM: ' . $totalKmCombined . ' KM.';
                            } else {
                                $customMessage = 'Scan Checkin Sesi Jemput berhasil. Seluruh rangkaian perjalanan telah SELESAI (Completed). Total KM: ' . $totalKmCombined . ' KM.';
                            }
                        }
                    } else {
                        $stKmReq = $vehicleRequest->start_km ?? 0;
                        $effectiveEndKm = $inputEndKm ?? $vehicleRequest->end_km;

                        $reqData = [
                            'security_checked_in_at' => $scanTime,
                            'security_checkin_by'    => $validated['security_name'],
                            'security_checkin_notes' => $validated['notes'] ?? null,
                        ];
                        if ($effectiveEndKm !== null || $vehicleRequest->is_external) {
                            $reqData['status'] = RequestStatus::COMPLETED;
                            $reqData['completed_at'] = $vehicleRequest->completed_at ?? $scanTime;
                            if ($effectiveEndKm !== null) {
                                $reqData['end_km'] = $effectiveEndKm;
                                $reqData['total_km'] = max(0, $effectiveEndKm - $stKmReq);
                            }
                        }
                        $vehicleRequest->update($reqData);

                        if (!$vehicleRequest->is_external) {
                            $trips = \App\Models\OperationalTrip::where('request_id', $vehicleRequest->id)->with(['driver', 'vehicle'])->get();
                            foreach ($trips as $trip) {
                                $stTripKm = $trip->start_km ?? $stKmReq;
                                $tripEffectiveEndKm = $effectiveEndKm ?? $trip->end_km;
                                $tData = [
                                    'security_checked_in_at' => $scanTime,
                                    'security_checkin_by'    => $validated['security_name'],
                                    'security_checkin_notes' => $validated['notes'] ?? null,
                                ];
                                if ($tripEffectiveEndKm !== null) {
                                    $tData['status'] = 'completed';
                                    $tData['end_datetime'] = $trip->end_datetime ?? $scanTime;
                                    $tData['end_km'] = $tripEffectiveEndKm;
                                    $tData['total_km'] = max(0, $tripEffectiveEndKm - $stTripKm);
                                }
                                $trip->update($tData);

                                if ($tripEffectiveEndKm !== null) {
                                    if ($trip->driver_id) {
                                        \App\Services\DriverTaskQueueService::restorePendingDriverDuty($trip->driver_id);
                                    }
                                    if ($trip->vehicle) {
                                        $trip->vehicle->update([
                                            'status'   => 'Available',
                                            'odometer' => $tripEffectiveEndKm,
                                        ]);
                                    }
                                }
                            }
                        }

                        if ($vehicleRequest->pool_group_id) {
                            $otherPooledReqs = VehicleRequest::where('pool_group_id', $vehicleRequest->pool_group_id)
                                ->where('id', '!=', $vehicleRequest->id)
                                ->whereNotIn('status', [RequestStatus::CANCELLED, RequestStatus::REJECTED])
                                ->get();

                            foreach ($otherPooledReqs as $otherReq) {
                                if ($otherReq->driver_id == $vehicleRequest->driver_id) {
                                    $otherStKmReq = $otherReq->start_km ?? 0;
                                    $otherReqData = [
                                        'security_checked_in_at' => $scanTime,
                                        'security_checkin_by'    => $validated['security_name'],
                                        'security_checkin_notes' => $validated['notes'] ?? null,
                                    ];
                                    if ($effectiveEndKm !== null || $otherReq->is_external) {
                                        $otherReqData['status'] = RequestStatus::COMPLETED;
                                        $otherReqData['completed_at'] = $otherReq->completed_at ?? $scanTime;
                                        if ($effectiveEndKm !== null) {
                                            $otherReqData['end_km'] = $effectiveEndKm;
                                            $otherReqData['total_km'] = max(0, $effectiveEndKm - $otherStKmReq);
                                        }
                                    }
                                    $otherReq->update($otherReqData);

                                    if (!$otherReq->is_external) {
                                        $oTrips = \App\Models\OperationalTrip::where('request_id', $otherReq->id)->get();
                                        foreach ($oTrips as $oTrip) {
                                            $oStTripKm = $oTrip->start_km ?? $otherStKmReq;
                                            $oTripEffectiveEndKm = $effectiveEndKm ?? $oTrip->end_km;
                                            $otData = [
                                                'security_checked_in_at' => $scanTime,
                                                'security_checkin_by'    => $validated['security_name'],
                                                'security_checkin_notes' => $validated['notes'] ?? null,
                                            ];
                                            if ($oTripEffectiveEndKm !== null) {
                                                $otData['status'] = 'completed';
                                                $otData['end_datetime'] = $oTrip->end_datetime ?? $scanTime;
                                                $otData['end_km'] = $oTripEffectiveEndKm;
                                                $otData['total_km'] = max(0, $oTripEffectiveEndKm - $oStTripKm);
                                            }
                                            $oTrip->update($otData);
                                        }
                                    }
                                }
                            }
                            $customMessage = 'Scan Checkin Rombongan Perjalanan Gabungan (' . ($otherPooledReqs->count() + 1) . ' permohonan) berhasil. Perjalanan dinas telah SELESAI.';
                        }
                    }
                }
            }
        });
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('Security scan error: ' . $e->getMessage(), [
                'request_id' => $vehicleRequest->id,
                'type' => $validated['type'],
                'trace' => $e->getTraceAsString(),
            ]);
            return response()->json([
                'status' => 'error',
                'message' => 'Terjadi kesalahan saat memproses scan: ' . $e->getMessage(),
            ], 500);
        }

        if ($validated['type'] === 'checkout') {
            return response()->json([
                'status'  => 'success',
                'message' => $customMessage ?? ($targetTrip ? 'Checkout unit armada berhasil dikonfirmasi.' : 'Scan Berangkat (Checkout) berhasil dikonfirmasi.'),
                'data'    => $vehicleRequest->load(['user', 'driver', 'vehicle', 'returnDriver', 'returnVehicle', 'operationalTrip.vehicle', 'operationalTrip.driver', 'passengers', 'itineraries.driver', 'itineraries.vehicle']),
            ], 200);
        } else {
            // Trigger trip completed email notification if checkin finalized the request
            try {
                if ($vehicleRequest->fresh()->status === RequestStatus::COMPLETED) {
                    \App\Services\EmailNotificationService::sendTripCompleted($vehicleRequest);
                }
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning("Failed to send trip completed email on security checkin for Request #{$vehicleRequest->id}: " . $e->getMessage());
            }

            return response()->json([
                'status'  => 'success',
                'message' => $customMessage ?? ($targetTrip ? 'Checkin unit armada berhasil dikonfirmasi.' : 'Scan Kembali (Checkin) berhasil dikonfirmasi.'),
                'data'    => $vehicleRequest->load(['user', 'driver', 'vehicle', 'returnDriver', 'returnVehicle', 'operationalTrip.vehicle', 'operationalTrip.driver', 'passengers', 'itineraries.driver', 'itineraries.vehicle']),
            ], 200);
        }
    }

    public function lookup(Request $request): JsonResponse
    {
        $token = $request->query('qr_code_token') ?? $request->query('token');
        if (!empty($token) && (filter_var($token, FILTER_VALIDATE_URL) || str_contains($token, '?token='))) {
            $parts = parse_url($token);
            if (isset($parts['query'])) {
                parse_str($parts['query'], $queryParts);
                if (isset($queryParts['token'])) {
                    $token = $queryParts['token'];
                }
            } else {
                preg_match('/[?&]token=([^&]+)/', $token, $matches);
                if (isset($matches[1])) {
                    $token = $matches[1];
                }
            }
        }

        if (empty($token)) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Token QR Code wajib disertakan.',
            ], 422);
        }

        $vehicleRequest = $this->findRequestByToken($token);

        if (!$vehicleRequest) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Permintaan kendaraan tidak ditemukan. Periksa kembali format kode atau ID Request.',
            ], 404);
        }



        // Auto-heal/sync itinerary statuses if request is already COMPLETED
        if ($vehicleRequest->status === RequestStatus::COMPLETED) {
            foreach ($vehicleRequest->itineraries as $it) {
                if ($it->status !== 'completed' || $it->morning_status === 'on_going' || $it->afternoon_status === 'on_going') {
                    $it->update([
                        'status' => 'completed',
                        'morning_status' => $it->morning_destination ? 'completed' : $it->morning_status,
                        'afternoon_status' => $it->afternoon_destination ? 'completed' : $it->afternoon_status,
                    ]);
                    if ($it->driver) {
                        $it->driver->update(['availability_status' => 'available']);
                    }
                    if ($it->vehicle) {
                        $it->vehicle->update(['status' => 'Available']);
                    }
                }
            }
            $vehicleRequest->load('itineraries');
        }

        return response()->json([
            'status' => 'success',
            'data'   => new \App\Http\Resources\RequestResource($vehicleRequest->load(['user', 'driver', 'vehicle', 'returnDriver', 'returnVehicle', 'operationalTrip.vehicle', 'operationalTrip.driver', 'passengers', 'itineraries.driver', 'itineraries.vehicle', 'operationalTrips.driver', 'operationalTrips.vehicle', 'assignments.driver', 'assignments.vehicle'])),
        ], 200);
    }

    private function findRequestByToken(string $token): ?VehicleRequest
    {
        $token = trim($token);
        if (empty($token)) return null;

        if (filter_var($token, FILTER_VALIDATE_URL) || str_contains($token, '?token=')) {
            $parts = parse_url($token);
            if (isset($parts['query'])) {
                parse_str($parts['query'], $queryParts);
                if (isset($queryParts['token'])) {
                    $token = trim($queryParts['token']);
                }
            } else {
                preg_match('/[?&]token=([^&]+)/', $token, $matches);
                if (isset($matches[1])) {
                    $token = trim($matches[1]);
                }
            }
        }

        // 1. Exact match by qr_code_token
        $req = VehicleRequest::where('qr_code_token', $token)->first();
        if ($req) return $req;

        // 1b. Exact match by master_pool_qr
        $req = VehicleRequest::where('master_pool_qr', $token)->first();
        if ($req) return $req;

        // 1c. Exact match by pool_group_id
        $req = VehicleRequest::where('pool_group_id', $token)->first();
        if ($req) return $req;

        // 2. Partial match by qr_code_token
        $req = VehicleRequest::where('qr_code_token', 'like', '%' . $token . '%')->first();
        if ($req) return $req;

        // 3. Match REQ-{ID} pattern (e.g. "REQ-17", "REQ-1786023277-86442c74")
        if (preg_match('/REQ-(\d+)/i', $token, $m)) {
            $id = (int)$m[1];
            $req = VehicleRequest::find($id);
            if ($req) return $req;
        }

        // 4. Match numeric ID (e.g. "17", "#17", "18")
        if (preg_match('/^\s*#?\s*(\d+)\s*$/', $token, $m)) {
            $id = (int)$m[1];
            $req = VehicleRequest::find($id);
            if ($req) return $req;
        }

        // 5. Fallback: first numeric sequence
        if (preg_match('/(\d+)/', $token, $m)) {
            $id = (int)$m[1];
            $req = VehicleRequest::find($id);
            if ($req) return $req;
        }

        return null;
    }
}
