<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BypassRequestLimitsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
    }

    public function test_driver_approver_and_security_can_submit_under_24h_while_employee_cannot(): void
    {
        $dept = Department::first() ?? Department::create(['name' => 'HRD & GA']);
        $startStr = now()->addHours(2)->format('Y-m-d H:i:s');
        $endStr = now()->addHours(5)->format('Y-m-d H:i:s');

        $driver = User::factory()->create([
            'nik'           => '73333',
            'email'         => 'resepsionis@widatra.com',
            'department_id' => $dept->id,
            'is_active'     => true,
            'can_request'   => true,
        ]);
        $driver->assignRole('Driver');

        $approver = User::factory()->create([
            'nik'                => '9901',
            'email'              => 'kadep.test@widatra.com',
            'department_id'      => $dept->id,
            'is_department_head' => true,
            'is_active'          => true,
            'can_request'        => true,
        ]);
        $approver->assignRole('Approver');

        $satpam = User::updateOrCreate(
            ['nik' => 'satpam'],
            [
                'name'          => 'Pos Keamanan Gerbang',
                'email'         => 'security@widatra.com',
                'password'      => bcrypt('secret123'),
                'department_id' => $dept->id,
                'is_active'     => true,
                'can_request'   => true,
            ]
        );
        $satpam->syncRoles(['Security']);

        $employee = User::factory()->create([
            'nik'           => '8801',
            'email'         => 'emp8801@widatra.com',
            'department_id' => $dept->id,
            'is_active'     => true,
            'can_request'   => true,
        ]);
        $employee->assignRole('Employee');

        foreach ([$driver, $approver, $satpam] as $idx => $actor) {
            Sanctum::actingAs($actor);
            $res = $this->postJson('/api/requests', [
                'destination_city'  => 'Surabaya',
                'destination_place' => 'Kantor Cabang ' . $idx,
                'purpose'           => 'Operasional Mendadak',
                'start_time'        => $startStr,
                'end_time'          => $endStr,
                'passenger_count'   => 1,
                'priority'          => 'Normal',
                'passengers'        => [
                    ['name' => 'Tanpa Penumpang', 'department_id' => $dept->id],
                ],
            ]);
            $res->assertStatus(201);
        }

        Sanctum::actingAs($employee);
        $empRes = $this->postJson('/api/requests', [
            'destination_city'  => 'Surabaya',
            'destination_place' => 'Kantor Cabang Emp',
            'purpose'           => 'Operasional Biasa',
            'start_time'        => $startStr,
            'end_time'          => $endStr,
            'passenger_count'   => 1,
            'priority'          => 'Normal',
            'passengers'        => [
                ['name' => 'Tanpa Penumpang', 'department_id' => $dept->id],
            ],
        ]);
        $empRes->assertStatus(422);
    }
}
