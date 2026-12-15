<?php

namespace Tests\Feature;

use App\Enums\RequestStatus;
use App\Models\Department;
use App\Models\Request as VehicleRequest;
use App\Models\User;
use App\Models\Vehicle;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SlotAvailabilityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
    }

    public function test_check_availability_detects_full_slots_across_queued_and_assigned_requests(): void
    {
        $dept = Department::first();
        $employee = User::factory()->create(['department_id' => $dept->id, 'is_active' => true]);
        $employee->assignRole('Employee');

        // 2 active internal vehicles + 1 maintenance vehicle (excluded)
        $veh1 = Vehicle::create(['name' => 'Avanza 1', 'plate_number' => 'N 1111 AA', 'type' => 'MPV', 'status' => 'Available', 'capacity' => 6]);
        Vehicle::create(['name' => 'Innova 2', 'plate_number' => 'N 2222 BB', 'type' => 'MPV', 'status' => 'Available', 'capacity' => 6]);
        Vehicle::create(['name' => 'Xenia Servis', 'plate_number' => 'N 3333 CC', 'type' => 'MPV', 'status' => 'Maintenance', 'capacity' => 6]);

        // 1 pure Driver + 1 Driver Coordinator (also drives) + 1 off-duty Driver (excluded)
        $driver1 = User::factory()->create(['is_active' => true, 'availability_status' => 'available', 'sim_expiry_date' => now()->addYear()->toDateString()]);
        $driver1->assignRole('Driver');

        $coordDriver = User::factory()->create(['is_active' => true, 'availability_status' => 'available', 'sim_expiry_date' => now()->addYear()->toDateString()]);
        $coordDriver->assignRole('Driver Coordinator');

        $offDriver = User::factory()->create(['is_active' => true, 'availability_status' => 'unavailable']);
        $offDriver->assignRole('Driver');

        $targetDate = now()->addDays(2)->toDateString();
        $startStr = "{$targetDate} 09:00:00";
        $endStr = "{$targetDate} 11:00:00";

        $this->actingAs($employee);

        // 0 requests -> 2 vehicles, 2 drivers free
        $res0 = $this->postJson('/api/requests/check-availability', [
            'start_time' => $startStr,
            'end_time'   => $endStr,
        ]);
        $res0->assertStatus(200)
            ->assertJsonPath('data.is_full', false)
            ->assertJsonPath('data.total_vehicles', 2)
            ->assertJsonPath('data.available_vehicles', 2)
            ->assertJsonPath('data.total_drivers', 2)
            ->assertJsonPath('data.available_drivers', 2);

        // Request #1 & #2 queued (SUBMITTED, unassigned yet) -> fills all 2 slots
        VehicleRequest::create([
            'user_id' => $employee->id,
            'department_id' => $dept->id,
            'destination_city' => 'Surabaya',
            'destination_place' => 'Gudang A',
            'purpose' => 'Meeting 1',
            'start_time' => $startStr,
            'end_time' => $endStr,
            'passenger_count' => 2,
            'priority' => 'Normal',
            'status' => RequestStatus::SUBMITTED->value,
        ]);
        VehicleRequest::create([
            'user_id' => $employee->id,
            'department_id' => $dept->id,
            'destination_city' => 'Surabaya',
            'destination_place' => 'Gudang B',
            'purpose' => 'Meeting 2',
            'start_time' => "{$targetDate} 09:30:00",
            'end_time' => "{$targetDate} 11:30:00",
            'passenger_count' => 2,
            'priority' => 'Normal',
            'status' => RequestStatus::APPROVED_DEPARTMENT->value,
        ]);

        // Request #3 check at 09:00-11:00 -> FULL
        $res3 = $this->postJson('/api/requests/check-availability', [
            'start_time' => $startStr,
            'end_time'   => $endStr,
        ]);
        $res3->assertStatus(200)
            ->assertJsonPath('data.is_full', true)
            ->assertJsonPath('data.available_vehicles', 0)
            ->assertJsonPath('data.available_drivers', 0);

        // Different non-overlapping time (13:00-15:00) -> NOT FULL
        $resLater = $this->postJson('/api/requests/check-availability', [
            'start_time' => "{$targetDate} 13:00:00",
            'end_time'   => "{$targetDate} 15:00:00",
        ]);
        $resLater->assertStatus(200)
            ->assertJsonPath('data.is_full', false)
            ->assertJsonPath('data.available_vehicles', 2);

        // Pool the two requests onto 1 car & 1 driver + add an external rental -> only 1 internal slot used
        VehicleRequest::query()->update([
            'status' => RequestStatus::DRIVER_ASSIGNED->value,
            'vehicle_id' => $veh1->id,
            'driver_id' => $driver1->id,
            'pool_group_id' => 'POOL-TEST-1',
            'is_pooled' => true,
        ]);
        VehicleRequest::create([
            'user_id' => $employee->id,
            'department_id' => $dept->id,
            'destination_city' => 'Malang',
            'destination_place' => 'Kantor Cabang',
            'purpose' => 'Sewa Eksternal',
            'start_time' => $startStr,
            'end_time' => $endStr,
            'passenger_count' => 4,
            'priority' => 'Urgent',
            'status' => RequestStatus::DRIVER_ASSIGNED->value,
            'is_external' => true,
        ]);

        $resAfterPool = $this->postJson('/api/requests/check-availability', [
            'start_time' => $startStr,
            'end_time'   => $endStr,
        ]);
        $resAfterPool->assertStatus(200)
            ->assertJsonPath('data.is_full', false)
            ->assertJsonPath('data.available_vehicles', 1)
            ->assertJsonPath('data.available_drivers', 1);
    }

    public function test_split_trip_middle_gap_does_not_count_as_busy(): void
    {
        $dept = Department::first();
        $employee = User::factory()->create(['department_id' => $dept->id, 'is_active' => true]);
        $employee->assignRole('Employee');

        $veh1 = Vehicle::create(['name' => 'Avanza 1', 'plate_number' => 'N 1111 AA', 'type' => 'MPV', 'status' => 'Available', 'capacity' => 6]);
        $driver1 = User::factory()->create(['is_active' => true, 'availability_status' => 'available']);
        $driver1->assignRole('Driver');

        $targetDate = now()->addDays(3)->toDateString();

        // Split trip: depart 07:00 (estimated 3h -> 10:00), return pickup 15:00-17:00
        VehicleRequest::create([
            'user_id' => $employee->id,
            'department_id' => $dept->id,
            'destination_city' => 'Pasuruan',
            'destination_place' => 'Site',
            'purpose' => 'Split Trip',
            'start_time' => "{$targetDate} 07:00:00",
            'end_time' => "{$targetDate} 17:00:00",
            'return_departure_time' => "{$targetDate} 15:00:00",
            'trip_mode' => 'split_drop_pickup',
            'vehicle_id' => $veh1->id,
            'driver_id' => $driver1->id,
            'return_vehicle_id' => $veh1->id,
            'return_driver_id' => $driver1->id,
            'passenger_count' => 2,
            'priority' => 'Normal',
            'status' => RequestStatus::DRIVER_ASSIGNED->value,
        ]);

        $this->actingAs($employee);

        // Midday gap 11:00-13:00 should be free
        $resGap = $this->postJson('/api/requests/check-availability', [
            'start_time' => "{$targetDate} 11:00:00",
            'end_time'   => "{$targetDate} 13:00:00",
        ]);
        $resGap->assertStatus(200)
            ->assertJsonPath('data.is_full', false)
            ->assertJsonPath('data.available_vehicles', 1);

        // Return window 15:30-16:30 should be full
        $resReturn = $this->postJson('/api/requests/check-availability', [
            'start_time' => "{$targetDate} 15:30:00",
            'end_time'   => "{$targetDate} 16:30:00",
        ]);
        $resReturn->assertStatus(200)
            ->assertJsonPath('data.is_full', true)
            ->assertJsonPath('data.available_vehicles', 0);
    }
}
