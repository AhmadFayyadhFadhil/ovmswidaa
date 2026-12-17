<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class LoginThrottleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
    }

    public function test_drivers_vip_and_department_heads_have_unlimited_login_attempts(): void
    {
        $dept = Department::first();

        $winaryo = User::factory()->create([
            'nik'           => '0394',
            'name'          => 'Winaryo',
            'email'         => 'winaryo@widatra.com',
            'password'      => Hash::make('secret123'),
            'department_id' => $dept?->id,
            'is_active'     => true,
        ]);
        $winaryo->assignRole('Driver Coordinator');

        $arif = User::factory()->create([
            'nik'           => '73333',
            'name'          => 'Muhammad Arif Rizzal Abdul Rohim',
            'email'         => 'resepsionis@widatra.com',
            'password'      => Hash::make('secret123'),
            'department_id' => $dept?->id,
            'is_active'     => true,
        ]);
        $arif->assignRole('Driver');

        $denny = User::factory()->create([
            'nik'           => '0879',
            'name'          => 'Denny Herlambang',
            'email'         => 'denny@widatra.com',
            'password'      => Hash::make('secret123'),
            'department_id' => $dept?->id,
            'is_active'     => true,
        ]);
        $denny->assignRole('Employee');

        $gateam = User::factory()->create([
            'nik'           => 'GATEAM',
            'name'          => 'GA Team (Backup Account)',
            'email'         => 'gateam@widatra.com',
            'password'      => Hash::make('secret123'),
            'department_id' => $dept?->id,
            'is_active'     => true,
        ]);
        $gateam->assignRole('GA');

        $melodi = User::factory()->create([
            'nik'                => '1430',
            'name'               => 'Melodi Bella Astria',
            'email'              => 'melody@widatra.com',
            'password'           => Hash::make('secret123'),
            'department_id'      => $dept?->id,
            'is_department_head' => true,
            'is_active'          => true,
        ]);
        $melodi->assignRole(['Approver', 'GA']);

        $kadep = User::factory()->create([
            'nik'                => '9901',
            'name'               => 'Kadep Test',
            'email'              => 'kadep.test@widatra.com',
            'password'           => Hash::make('secret123'),
            'department_id'      => $dept?->id,
            'is_department_head' => true,
            'is_active'          => true,
        ]);
        $kadep->assignRole('Approver');

        $satpam = User::updateOrCreate(
            ['nik' => 'satpam'],
            [
                'name'          => 'Pos Keamanan Gerbang',
                'email'         => 'security@widatra.com',
                'password'      => Hash::make('secret123'),
                'department_id' => $dept?->id,
                'is_active'     => true,
            ]
        );
        $satpam->syncRoles(['Security']);

        // Verify each exempted account can exceed the old 5/min and general 20/min thresholds cleanly
        foreach (['0394', '73333', '0879', 'GATEAM', 'gateam@widatra.com', '1430', '9901', 'satpam', 'security', 'sec001', 'security@widatra.com'] as $loginId) {
            for ($i = 0; $i < 25; $i++) {
                $res = $this->postJson('/api/login', [
                    'nik'      => $loginId,
                    'password' => 'wrongpass',
                ]);
                $this->assertEquals(401, $res->status(), "Account {$loginId} unexpectedly throttled on attempt {$i}");
            }

            $ok = $this->postJson('/api/login', [
                'nik'      => $loginId,
                'password' => 'secret123',
            ]);
            $ok->assertStatus(200);
        }
    }

    public function test_regular_employees_do_not_collide_by_ip_and_throttle_at_20_per_nik(): void
    {
        $dept = Department::first();

        $emp1 = User::factory()->create([
            'nik'           => '8001',
            'email'         => 'emp8001@widatra.com',
            'password'      => Hash::make('secret123'),
            'department_id' => $dept?->id,
            'is_active'     => true,
        ]);
        $emp1->assignRole('Employee');

        $emp2 = User::factory()->create([
            'nik'           => '8002',
            'email'         => 'emp8002@widatra.com',
            'password'      => Hash::make('secret123'),
            'department_id' => $dept?->id,
            'is_active'     => true,
        ]);
        $emp2->assignRole('Employee');

        // Emp1 tries 20 wrong attempts (previously locked at attempt #6)
        for ($i = 0; $i < 20; $i++) {
            $res = $this->postJson('/api/login', [
                'nik'      => '8001',
                'password' => 'wrongpass',
            ]);
            $this->assertEquals(401, $res->status());
        }

        // Attempt #21 for Emp1 returns friendly Indonesian 429
        $throttled = $this->postJson('/api/login', [
            'nik'      => '8001',
            'password' => 'secret123',
        ]);
        $throttled->assertStatus(429)
            ->assertJsonPath('status', 'error')
            ->assertJsonFragment([
                'message' => 'Terlalu banyak percobaan login. Silakan tunggu 1 menit lalu coba kembali.',
            ]);

        // Emp2 on the exact same IP is completely unaffected
        $emp2Ok = $this->postJson('/api/login', [
            'nik'      => '8002',
            'password' => 'secret123',
        ]);
        $emp2Ok->assertStatus(200);
    }
}
