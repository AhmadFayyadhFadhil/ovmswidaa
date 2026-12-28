<?php

namespace App\Providers;

use App\Models\Request;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\Assignment;
use App\Observers\RequestObserver;
use App\Observers\VehicleObserver;
use App\Observers\AssignmentObserver;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request as HttpRequest;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Register observers for audit logging
        Request::observe(RequestObserver::class);
        Vehicle::observe(VehicleObserver::class);
        Assignment::observe(AssignmentObserver::class);

        // Register the global 'api' rate limiter (login uses dedicated 'login' limiter)
        RateLimiter::for('api', function (HttpRequest $request) {
            if ($request->is('api/login')) {
                return Limit::none();
            }

            $user = $request->user() ?? $request->user('sanctum');

            if ($user && method_exists($user, 'canBypassLoginThrottle') && $user->canBypassLoginThrottle()) {
                return Limit::none();
            }

            $limit = $user ? 60 : 120;
            $key = $user ? 'api:user:' . $user->id : 'api:ip:' . $request->ip();

            return Limit::perMinute($limit)
                ->by($key)
                ->response(function (HttpRequest $req, array $headers) {
                    return response()->json([
                        'status'  => 'error',
                        'message' => 'Terlalu banyak permintaan ke server. Silakan tunggu 1 menit lalu coba kembali.',
                    ], 429, $headers);
                });
        });

        // Dedicated login rate limiter: unlimited for VIP/Drivers/Kadep, 20/min per NIK+IP for general employees
        RateLimiter::for('login', function (HttpRequest $request) {
            $loginInput = trim((string) $request->input('nik', ''));
            $normalized = strtolower($loginInput);

            if ($loginInput !== '') {
                $user = User::where('nik', $loginInput)
                    ->orWhere('email', $loginInput)
                    ->orWhereRaw('LOWER(nik) = ?', [$normalized])
                    ->orWhereRaw('LOWER(email) = ?', [$normalized])
                    ->when(in_array($normalized, ['satpam', 'security', 'sec001'], true), function ($q) {
                        $q->orWhere('nik', 'satpam')->orWhere('email', 'security@widatra.com');
                    })
                    ->first();

                if ($user && $user->canBypassLoginThrottle()) {
                    return Limit::none();
                }
            }

            $key = $normalized !== '' ? $normalized : 'anonymous';

            return Limit::perMinute(20)
                ->by('login:' . $key . '|' . $request->ip())
                ->response(function (HttpRequest $req, array $headers) {
                    return response()->json([
                        'status'  => 'error',
                        'message' => 'Terlalu banyak percobaan login. Silakan tunggu 1 menit lalu coba kembali.',
                    ], 429, $headers);
                });
        });
    }
}
