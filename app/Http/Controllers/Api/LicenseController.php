<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\LicenseService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LicenseController extends Controller
{
    public function __construct(private LicenseService $licenseService)
    {
    }

    /**
     * Validate license key and get token
     */
    public function validateLicense(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'license_key' => ['required', 'string', 'size:35'],
            'device_type' => ['required', 'string', 'in:android_tv,smart_tv,management_backend,admin_panel'],
            'device_id' => ['required', 'string', 'max:255'],
            'device_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'device_model' => ['sometimes', 'nullable', 'string', 'max:255'],
            'device_os' => ['sometimes', 'nullable', 'string', 'max:100'],
            'device_os_version' => ['sometimes', 'nullable', 'string', 'max:100'],
            'app_version' => ['sometimes', 'nullable', 'string', 'max:50'],
            'metadata' => ['sometimes', 'array'],
        ]);

        $deviceInfo = [
            'device_type' => $validated['device_type'],
            'device_name' => $validated['device_name'] ?? 'Unknown Device',
            'device_model' => $validated['device_model'] ?? '',
            'device_os' => $validated['device_os'] ?? '',
            'device_os_version' => $validated['device_os_version'] ?? '',
            'app_version' => $validated['app_version'] ?? '',
            'device_id' => $validated['device_id'],
            'ip_address' => $request->ip(),
            'mac_address' => '',
            'metadata' => $validated['metadata'] ?? [],
        ];

        $result = $this->licenseService->validateLicense($validated['license_key'], $deviceInfo);

        return response()->json($result, $this->licenseResponseStatus($result));
    }

    /**
     * Validate JWT token (for frontend token verification)
     */
    public function validateToken(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'token' => 'required|string',
        ]);

        $result = $this->licenseService->validateToken($validated['token']);
        if (empty($result['valid'])) {
            return response()->json([
                'success' => false,
                'error' => $result['error'] ?? 'Token is invalid.',
            ], 401);
        }

        return response()->json([
            'success' => true,
            'features' => $result['features'],
            'license' => [
                'id' => $result['license']->id,
                'type' => $result['license']->license_type,
                'expires_at' => $result['license']->expires_at?->toISOString(),
            ],
            'device' => [
                'id' => $result['device']->id,
                'type' => $result['device']->device_type,
                'status' => $result['device']->status,
            ],
        ]);
    }

    /**
     * Refresh JWT token
     */
    public function refreshToken(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'token' => 'required|string',
        ]);

        $tokenValidation = $this->licenseService->validateToken($validated['token']);
        if (empty($tokenValidation['valid'])) {
            return response()->json([
                'success' => false,
                'error' => $tokenValidation['error'] ?? 'Token is invalid.',
            ], 401);
        }

        $device = $tokenValidation['device'];
        $result = $this->licenseService->validateLicense($tokenValidation['license']->license_key, [
            'device_id' => $device->device_id,
            'device_type' => $device->device_type,
            'device_name' => $device->device_name,
            'device_model' => $device->device_model,
            'device_os' => $device->device_os,
            'device_os_version' => $device->device_os_version,
            'app_version' => $device->app_version,
            'ip_address' => $request->ip(),
            'mac_address' => $device->mac_address,
            'metadata' => $device->metadata ?? [],
        ]);

        return response()->json($result, $this->licenseResponseStatus($result));
    }

    /**
     * Get license info by key
     */
    public function info(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'license_key' => 'required|string',
        ]);

        $stats = $this->licenseService->getLicenseStats($validated['license_key']);

        return response()->json($stats);
    }

    /**
     * Sync room count
     */
    public function syncRooms(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'license_key' => 'required|string',
            'device_id' => 'required|string',
            'room_count' => 'required|integer',
        ]);

        $result = $this->licenseService->syncRooms(
            $validated['license_key'],
            $validated['device_id'],
            $validated['room_count']
        );

        return response()->json($result);
    }

    private function licenseResponseStatus(array $result): int
    {
        return match ($result['code'] ?? null) {
            'LICENSE_SERVER_UNAVAILABLE', 'LICENSE_VALIDATION_FAILED', 'LICENSE_CONFIGURATION_ERROR' => 503,
            'DEVICE_LIMIT_REACHED' => 403,
            default => ! empty($result['success']) ? 200 : 422,
        };
    }
}