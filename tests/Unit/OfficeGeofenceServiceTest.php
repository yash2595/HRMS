<?php

namespace Tests\Unit;

use App\Models\Office;
use App\Services\Employees\OfficeGeofenceService;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class OfficeGeofenceServiceTest extends TestCase
{
    public function test_acceptable_accuracy_is_checked_separately_from_the_configured_radius(): void
    {
        $office = new Office;
        $office->forceFill([
            'id' => 7,
            'status' => 'active',
            'latitude' => 28.6146168,
            'longitude' => 77.3668152,
            'geofence_radius_meters' => 100,
        ]);
        $location = [
            'latitude' => 28.6146168,
            'longitude' => 77.3671,
            'accuracy_meters' => 95,
            'captured_at' => now('UTC')->toIso8601String(),
        ];

        $result = app(OfficeGeofenceService::class)->verifyAgainstOffice($office, $location);

        $this->assertSame(7, $result['office_id']);
        $this->assertLessThan(100, $result['distance_meters']);
        $this->assertSame(100, $result['radius_meters']);
    }

    public function test_published_noida_office_pin_is_inside_the_default_geofence(): void
    {
        $office = new Office;
        $office->forceFill([
            'id' => 8,
            'status' => 'active',
            'latitude' => 28.614679,
            'longitude' => 77.366101,
            'geofence_radius_meters' => 100,
        ]);
        $location = [
            'latitude' => 28.614679,
            'longitude' => 77.366101,
            'accuracy_meters' => 97,
            'captured_at' => now('UTC')->toIso8601String(),
        ];

        $result = app(OfficeGeofenceService::class)->verifyAgainstOffice($office, $location);

        $this->assertSame(8, $result['office_id']);
        $this->assertSame(0.0, $result['distance_meters']);
        $this->assertSame(100, $result['radius_meters']);
    }

    public function test_inaccurate_and_outside_radius_locations_are_still_rejected(): void
    {
        $office = new Office;
        $office->forceFill([
            'id' => 7,
            'status' => 'active',
            'latitude' => 28.6146168,
            'longitude' => 77.3668152,
            'geofence_radius_meters' => 100,
        ]);
        $service = app(OfficeGeofenceService::class);
        $validLocation = [
            'latitude' => 28.6146168,
            'longitude' => 77.3668152,
            'accuracy_meters' => 95,
            'captured_at' => now('UTC')->toIso8601String(),
        ];

        try {
            $service->verifyAgainstOffice($office, array_replace($validLocation, ['accuracy_meters' => 101]));
            $this->fail('Location accuracy above the configured maximum must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('location', $exception->errors());
        }

        try {
            $service->verifyAgainstOffice($office, array_replace($validLocation, ['longitude' => 77.369]));
            $this->fail('A location outside the configured office radius must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('location', $exception->errors());
        }
    }
}
