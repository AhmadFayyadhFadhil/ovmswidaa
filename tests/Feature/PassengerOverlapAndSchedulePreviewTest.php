<?php

namespace Tests\Feature;

use App\Enums\RequestStatus;
use App\Models\Department;
use App\Models\Request as VehicleRequest;
use App\Models\User;
use App\Models\Vehicle;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PassengerOverlapAndSchedulePreviewTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
    }

    public function test_same_passengers_allowed_for_non_overlapping_morning_and_afternoon_requests(): void
    {
        $dept = Department::first() ?? Department::create(['name' => 'Plant Management']);
        $requester = User::factory()->create([
            'nik'           => '1001',
            'email'         => 'ga@widatra.com',
            'department_id' => $dept->id,
            'is_active'     => true,
            'can_request'   => true,
        ]);
        $requester->assignRole('GA');

        $driver = User::factory()->create([
            'is_active'           => true,
            'availability_status' => 'available',
            'sim_expiry_date'     => now()->addYear()->toDateString(),
        ]);
        $driver->assignRole('Driver');

        $vehicle = Vehicle::create([
            'name'         => 'Innova Zenix',
            'plate_number' => 'N 1234 WB',
            'type'         => 'MPV',
            'status'       => 'Available',
            'capacity'     => 6,
        ]);

        $targetDate = now()->addDays(2)->toDateString();

        Sanctum::actingAs($requester);

        // 1. Morning trip 08:00 - 11:00
        $morningRes = $this->postJson('/api/requests', [
            'destination_city'  => 'Surabaya',
            'destination_place' => 'Kantor Pusat',
            'purpose'           => 'Meeting Pagi',
            'start_time'        => "{$targetDate} 08:00:00",
            'end_time'          => "{$targetDate} 11:00:00",
            'passenger_count'   => 2,
            'priority'          => 'Normal',
            'passengers'        => [
                ['name' => 'Direktur A', 'department_id' => $dept->id, 'is_pic' => true],
                ['name' => 'Direktur B', 'department_id' => $dept->id],
            ],
        ]);
        $morningRes->assertStatus(201);
        $morningId = $morningRes->json('data.id');

        // Simulate morning trip is already scheduled (driver_assigned)
        VehicleRequest::where('id', $morningId)->update([
            'status'     => RequestStatus::DRIVER_ASSIGNED->value,
            'driver_id'  => $driver->id,
            'vehicle_id' => $vehicle->id,
        ]);

        // 2. Afternoon trip 14:00 - 17:00 with the exact same 2 directors must succeed
        $afternoonRes = $this->postJson('/api/requests', [
            'destination_city'  => 'Malang',
            'destination_place' => 'Hotel Santika',
            'purpose'           => 'Meeting Sore',
            'start_time'        => "{$targetDate} 14:00:00",
            'end_time'          => "{$targetDate} 17:00:00",
            'passenger_count'   => 2,
            'priority'          => 'Normal',
            'passengers'        => [
                ['name' => 'Direktur A', 'department_id' => $dept->id, 'is_pic' => true],
                ['name' => 'Direktur B', 'department_id' => $dept->id],
            ],
        ]);
        $afternoonRes->assertStatus(201);

        // 3. Back-to-back 11:00 - 13:00 also succeeds
        $midRes = $this->postJson('/api/requests', [
            'destination_city'  => 'Pasuruan',
            'destination_place' => 'Client Site',
            'purpose'           => 'Kunjungan Siang',
            'start_time'        => "{$targetDate} 11:00:00",
            'end_time'          => "{$targetDate} 13:00:00",
            'passenger_count'   => 1,
            'priority'          => 'Normal',
            'passengers'        => [
                ['name' => 'Direktur A', 'department_id' => $dept->id, 'is_pic' => true],
            ],
        ]);
        $midRes->assertStatus(201);

        // 4. Overlapping 09:30 - 12:00 must be rejected with overlapping request ID & hours
        $overlapRes = $this->postJson('/api/requests', [
            'destination_city'  => 'Sidoarjo',
            'destination_place' => 'Gudang',
            'purpose'           => 'Inspeksi',
            'start_time'        => "{$targetDate} 09:30:00",
            'end_time'          => "{$targetDate} 12:00:00",
            'passenger_count'   => 1,
            'priority'          => 'Normal',
            'passengers'        => [
                ['name' => 'Direktur A', 'department_id' => $dept->id, 'is_pic' => true],
            ],
        ]);
        $overlapRes->assertStatus(422);
        $this->assertStringContainsString("#REQ-{$morningId}", $overlapRes->json('message'));

        // 5. check-availability returns scheduled_requests with hours for that date
        $availRes = $this->postJson('/api/requests/check-availability', [
            'start_time' => "{$targetDate} 08:00:00",
            'end_time'   => "{$targetDate} 17:00:00",
        ]);
        $availRes->assertStatus(200);
        $scheduled = $availRes->json('data.scheduled_requests');
        $this->assertCount(3, $scheduled);
        $this->assertEquals('08:00 - 11:00 WIB', $scheduled[0]['time_range']);
        $this->assertEquals('Terjadwal', $scheduled[0]['status_label']);
    }
}
