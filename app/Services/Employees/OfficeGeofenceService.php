<?php

namespace App\Services\Employees;

use App\Models\Employee;
use App\Models\Office;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OfficeGeofenceService
{
    public function __construct(private readonly EmployeeOfficeAssignmentResolver $assignments) {}

    public function effectiveOffice(Employee $employee, CarbonImmutable $at): Office
    {
        $office = $this->assignments->officeAt($employee, $at);
        if ($office === null) {
            throw ValidationException::withMessages(['location' => 'No active office assignment is effective at this time.']);
        }

        return $office;
    }

    /** @param array{latitude: float, longitude: float, accuracy_meters: float, captured_at: string} $location
     * @return array{office_id: int, distance_meters: float, radius_meters: int}
     */
    public function verify(Employee $employee, array $location, CarbonImmutable $at, ?int $requestedOfficeId = null): array
    {
        $office = $this->effectiveOffice($employee, $at);
        if ($requestedOfficeId !== null && $requestedOfficeId !== (int) $office->getKey()) {
            throw ValidationException::withMessages(['office_id' => 'The selected office is not effective for this employee.']);
        }

        return $this->verifyAgainstOffice($office, $location);
    }

    /** @param array{latitude: float, longitude: float, accuracy_meters: float, captured_at: string} $location
     * @return array{office_id: int, distance_meters: float, radius_meters: int}
     */
    public function verifyAgainstOffice(Office $office, array $location): array
    {
        if ($office->status !== 'active' || $office->trashed()) {
            throw ValidationException::withMessages(['office_id' => 'The selected office is not active.']);
        }
        if ($office->latitude === null || $office->longitude === null || $office->geofence_radius_meters === null) {
            throw ValidationException::withMessages(['location' => 'The assigned office has no approved geofence.']);
        }
        $maximumRadius = (int) config('auth.location.max_office_radius_meters', 5000);
        if ($maximumRadius < 1 || $maximumRadius > 100000
            || (int) $office->geofence_radius_meters < 1 || (int) $office->geofence_radius_meters > $maximumRadius) {
            throw ValidationException::withMessages(['location' => 'The assigned office geofence is not valid.']);
        }

        $maximumAccuracy = (float) config('auth.location.max_accuracy_meters', 100);
        $accuracy = $location['accuracy_meters'] ?? null;
        if (! is_numeric($accuracy) || ! is_finite((float) $accuracy)
            || $maximumAccuracy <= 0 || ! is_finite($maximumAccuracy)
            || (float) $accuracy <= 0 || (float) $accuracy > $maximumAccuracy) {
            throw ValidationException::withMessages(['location' => 'The location accuracy is outside the permitted limit.']);
        }

        $distance = $this->distanceMeters((float) $location['latitude'], (float) $location['longitude'],
            (float) $office->latitude, (float) $office->longitude);
        $radius = (int) $office->geofence_radius_meters;
        // Accuracy is independently capped above. Keep the configured radius as the distance boundary;
        // adding the accuracy estimate here would silently shrink that boundary for ordinary browsers.
        if ($distance > $radius) {
            throw ValidationException::withMessages([
                'location' => sprintf('The location cannot be verified inside the assigned office (measured %d m from %s; allowed radius %d m).', (int) round($distance), $office->name ?: 'office', $radius),
            ]);
        }

        return ['office_id' => (int) $office->getKey(), 'distance_meters' => $distance, 'radius_meters' => $radius];
    }

    public function distanceMeters(float $latitude, float $longitude, float $siteLatitude, float $siteLongitude): float
    {
        $latitudeDelta = deg2rad($siteLatitude - $latitude);
        $longitudeDelta = deg2rad($siteLongitude - $longitude);
        $a = sin($latitudeDelta / 2) ** 2
            + cos(deg2rad($latitude)) * cos(deg2rad($siteLatitude)) * sin($longitudeDelta / 2) ** 2;

        return 6371008.8 * 2 * atan2(sqrt($a), sqrt(max(0, 1 - $a)));
    }

    /** @param array{latitude: float, longitude: float, accuracy_meters: float, captured_at: string} $location */
    public function assertNotReplayed(Employee $employee, array $location): void
    {
        $capturedAt = CarbonImmutable::parse($location['captured_at'])->utc()->startOfSecond();
        if (DB::table('attendance_location_records')->where('employee_id', $employee->getKey())
            ->where('captured_at_utc', '>=', $capturedAt->format('Y-m-d H:i:s'))
            ->where('captured_at_utc', '<', $capturedAt->addSecond()->format('Y-m-d H:i:s'))
            ->where('latitude', $location['latitude'])->where('longitude', $location['longitude'])->exists()) {
            throw ValidationException::withMessages(['location' => 'A fresh independent location reading is required.']);
        }
    }
}
