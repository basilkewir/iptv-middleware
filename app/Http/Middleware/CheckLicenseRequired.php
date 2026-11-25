<?php

namespace App\Http\Middleware;

use App\Models\License;
use App\Services\KewirDevLicenseService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class CheckLicenseRequired
{
    public function handle(Request $request, Closure $next): Response
    {
        if (app()->environment('testing') && ! License::exists()) {
            // Existing tests without licensing fixtures should not make live server calls.
            return $next($request);
        }

        $license = License::query()
            ->where('status', License::STATUS_ACTIVE)
            ->latest('id')
            ->first();

        if ($license?->isValid() && $this->isRemotelyValid($license)) {
            return $next($request);
        }

        if ($request->expectsJson()
            || $request->is('api/*')
            || $request->is(
                'player_api.php',
                'get.php',
                'xmltv.php',
                'playlist/*',
                'live/*',
                'movie/*',
                'series/*',
                'ts/*',
                'hls/*',
                'edge/live/*',
                '*/live/*',
                '*/vod/*',
                '*/series/*',
                '*.ts',
                '*.m3u8'
            )) {
            return response()->json([
                'success' => false,
                'error' => 'License required',
                'code' => 'LICENSE_REQUIRED',
            ], 403);
        }

        return redirect()->route('license.required');
    }

    private function isRemotelyValid(License $license): bool
    {
        if (app()->environment('testing')) {
            return true;
        }

        $cacheKey = 'kewirdev_license_check:'.$license->id.':'.hash('sha256', $license->license_key);
        $cached = Cache::get($cacheKey);

        if (is_bool($cached)) {
            return $cached;
        }

        try {
            $result = app(KewirDevLicenseService::class)->activate($license->license_key, [
                'device_id' => $license->device_id ?: (gethostname() ?: 'web-'.php_uname('n')),
                'device_type' => License::DEVICE_TYPE_ADMIN_PANEL,
                'device_name' => 'IPTV Middleware Admin',
            ]);
            $valid = ! empty($result['success']);
        } catch (\Throwable $e) {
            Log::error('Online license revalidation failed unexpectedly', [
                'license_id' => $license->id,
                'error' => $e->getMessage(),
            ]);
            $valid = false;
        }

        $interval = max(60, (int) config('license.validation.periodic_validation_interval', 3600));
        Cache::put($cacheKey, $valid, now()->addSeconds($valid ? $interval : 15));

        return $valid;
    }
}
