<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class ForgotPasswordSecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_forgot_password_does_not_leak_otp_and_enforces_expiry(): void
    {
        $user = User::factory()->create([
            'nik'       => '5501',
            'email'     => 'reset.user@widatra.com',
            'password'  => Hash::make('oldpass123'),
            'is_active' => true,
        ]);

        // Ensure OTP is not returned in JSON response
        $res = $this->postJson('/api/forgot-password', [
            'email' => $user->email,
        ]);
        $res->assertStatus(200);
        $this->assertArrayNotHasKey('token', $res->json('data') ?? []);

        // Expired token (>15 min) must be rejected and deleted
        DB::table('password_reset_tokens')->where('email', $user->email)->update([
            'token'      => Hash::make('123456'),
            'created_at' => now()->subMinutes(16),
        ]);
        $expRes = $this->postJson('/api/reset-password', [
            'email'                 => $user->email,
            'token'                 => '123456',
            'password'              => 'newpass123',
            'password_confirmation' => 'newpass123',
        ]);
        $expRes->assertStatus(422);
        $this->assertNull(DB::table('password_reset_tokens')->where('email', $user->email)->first());

        // Valid fresh token succeeds and clears old tokens
        $oldToken = $user->createToken('old-device')->plainTextToken;
        $this->assertNotEmpty($oldToken);
        DB::table('password_reset_tokens')->insert([
            'email'      => $user->email,
            'token'      => Hash::make('654321'),
            'created_at' => now(),
        ]);

        $okRes = $this->postJson('/api/reset-password', [
            'email'                 => $user->email,
            'token'                 => '654321',
            'password'              => 'newpass123',
            'password_confirmation' => 'newpass123',
        ]);
        $okRes->assertStatus(200);
        $this->assertTrue(Hash::check('newpass123', $user->fresh()->password));
        $this->assertEquals(0, $user->fresh()->tokens()->count());
    }
}
