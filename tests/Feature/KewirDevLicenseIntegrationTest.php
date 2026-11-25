<?php

namespace Tests\Feature;

use App\Models\License;
use App\Services\KewirDevLicenseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class KewirDevLicenseIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private const LICENSE_KEY = 'ABCD1234-EFGH5678-IJKL9012-MNOP3456';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'license.api.base_url' => 'https://kewirdev.com/api/license',
            'license.api.secret' => null,
        ]);
    }

    public function test_activation_uses_remote_details_and_suspends_old_local_license(): void
    {
        License::forceCreate([
            'license_key' => 'OLDKEY00-OLDKEY00-OLDKEY00-OLDKEY00',
            'hotel_name' => 'Old Hotel',
            'device_type' => License::DEVICE_TYPE_ADMIN_PANEL,
            'license_type' => License::LICENSE_TYPE_PREMIUM,
            'status' => License::STATUS_ACTIVE,
            'max_devices' => 3,
        ]);

        $this->fakeKewirDev(
            licenseInfo: [
                'license_type' => 'basic',
                'status' => 'active',
                'hotel_name' => 'Test Hotel',
                'expires_at' => now()->addYear()->toISOString(),
                'is_valid' => true,
                'features' => ['live_tv', 'epg'],
                'device_usage' => ['maximum' => 8],
            ]
        );

        $result = app(KewirDevLicenseService::class)->activate(self::LICENSE_KEY);

        $this->assertTrue($result['success']);
        $this->assertDatabaseHas('licenses', [
            'license_key' => self::LICENSE_KEY,
            'hotel_name' => 'Test Hotel',
            'device_type' => License::DEVICE_TYPE_ADMIN_PANEL,
            'license_type' => 'basic',
            'status' => License::STATUS_ACTIVE,
            'max_devices' => 8,
        ]);
        $this->assertDatabaseHas('licenses', [
            'license_key' => 'OLDKEY00-OLDKEY00-OLDKEY00-OLDKEY00',
            'status' => License::STATUS_SUSPENDED,
        ]);
        Http::assertSent(function (ClientRequest $request): bool {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return str_ends_with((string) parse_url($request->url(), PHP_URL_PATH), '/info')
                && ($query['license_key'] ?? null) === self::LICENSE_KEY;
        });
    }

    public function test_activation_does_not_create_a_local_license_when_remote_details_are_invalid(): void
    {
        $this->fakeKewirDev(licenseInfo: [
            'license_type' => 'enterprise',
            'status' => 'active',
            'is_valid' => true,
            'device_usage' => ['maximum' => 50],
            'expires_at' => null,
        ]);

        $result = app(KewirDevLicenseService::class)->activate(self::LICENSE_KEY);

        $this->assertFalse($result['success']);
        $this->assertDatabaseMissing('licenses', ['license_key' => self::LICENSE_KEY]);
    }

    public function test_license_server_errors_are_not_reported_as_invalid_keys(): void
    {
        Http::fake([
            'kewirdev.com/api/license/validate' => Http::response(['error' => 'Server Error'], 500),
        ]);

        $result = app(KewirDevLicenseService::class)->validateLicense(self::LICENSE_KEY, [
            'device_id' => 'test-host',
            'device_type' => 'admin_panel',
        ]);

        $this->assertFalse($result['success']);
        $this->assertSame(KewirDevLicenseService::STATUS_ERROR, $result['status']);
    }

    public function test_api_validation_returns_service_unavailable_for_remote_server_errors(): void
    {
        Http::fake([
            'kewirdev.com/api/license/validate' => Http::response(['error' => 'Server Error'], 500),
        ]);

        $this->postJson('/api/v1/license/validate', [
            'license_key' => self::LICENSE_KEY,
            'device_id' => 'tv-device-1',
            'device_type' => 'android_tv',
        ])->assertStatus(503)
            ->assertJsonPath('code', 'LICENSE_SERVER_UNAVAILABLE');
    }

    public function test_api_validation_and_refresh_issue_tokens_only_after_online_checks(): void
    {
        $this->fakeKewirDev();

        $response = $this->postJson('/api/v1/license/validate', [
            'license_key' => self::LICENSE_KEY,
            'device_id' => 'tv-device-1',
            'device_type' => 'android_tv',
            'device_name' => 'Test TV',
            'device_model' => 'Model X',
        ]);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonStructure(['token', 'expires_at', 'features']);

        $this->assertDatabaseHas('license_devices', [
            'device_id' => 'tv-device-1',
            'device_type' => 'android_tv',
            'status' => 'active',
        ]);

        $log = DB::table('license_validation_logs')->first();
        $requestData = json_decode($log->request_data, true);
        $responseData = json_decode($log->response_data, true);
        $this->assertSame(hash('sha256', self::LICENSE_KEY), $requestData['license_key_hash']);
        $this->assertArrayNotHasKey('token', $responseData);

        $this->postJson('/api/v1/license/refresh', ['token' => $response->json('token')])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonStructure(['token', 'expires_at']);

        Http::assertSentCount(4);
    }

    public function test_protected_api_routes_revalidate_the_installation_online(): void
    {
        Cache::flush();
        $this->app->instance('env', 'production');

        License::forceCreate([
            'license_key' => self::LICENSE_KEY,
            'hotel_name' => 'Test Hotel',
            'device_id' => 'test-host',
            'device_type' => License::DEVICE_TYPE_ADMIN_PANEL,
            'license_type' => License::LICENSE_TYPE_BASIC,
            'status' => License::STATUS_ACTIVE,
            'max_devices' => 8,
        ]);

        $this->fakeKewirDev();

        $response = $this->getJson('/api/v1/hms/channels');
        $this->assertSame(200, $response->status(), $response->headers->get('Location') ?? $response->getContent());

        Http::assertSentCount(2);
    }

    public function test_unlicensed_product_routes_are_blocked_outside_test_mode(): void
    {
        $this->app->instance('env', 'production');

        $this->getJson('/api/v1/channels')
            ->assertForbidden()
            ->assertJsonPath('code', 'LICENSE_REQUIRED');

        $this->get('/u/p/123.ts')
            ->assertForbidden()
            ->assertJsonPath('code', 'LICENSE_REQUIRED');
    }

    private function fakeKewirDev(?array $licenseInfo = null): void
    {
        $licenseInfo ??= [
            'license_type' => 'basic',
            'status' => 'active',
            'hotel_name' => 'Test Hotel',
            'expires_at' => now()->addYear()->toISOString(),
            'is_valid' => true,
            'features' => ['live_tv'],
            'device_usage' => ['maximum' => 8],
        ];

        Http::fake(function (ClientRequest $request) use ($licenseInfo) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);

            if (str_ends_with($path, '/validate')) {
                return Http::response(['success' => true, 'token' => 'remote-token'], 200);
            }

            if (str_ends_with($path, '/info')) {
                return Http::response(['success' => true, 'data' => $licenseInfo], 200);
            }

            return Http::response([], 404);
        });
    }
}
