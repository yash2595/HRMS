<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Requests\ConsumeDesktopEnrollmentRequest;
use App\Http\Requests\CreateDesktopEnrollmentRequest;
use App\Http\Requests\DesktopHeartbeatRequest;
use App\Models\DesktopDevice;
use App\Services\Desktop\DesktopDeviceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class DesktopDeviceController
{
    public function enroll(CreateDesktopEnrollmentRequest $request, DesktopDeviceService $devices): JsonResponse
    {
        return response()->json(['data' => $devices->createEnrollment($request->user(), $request->validated())], 201)
            ->header('Cache-Control', 'no-store, private');
    }

    public function consume(ConsumeDesktopEnrollmentRequest $request, DesktopDeviceService $devices): JsonResponse
    {
        return response()->json(['data' => $devices->consumeEnrollment(
            $request->validated('pairing_code'),
            $request->validated('client_device_uuid'),
        )], 201)
            ->header('Cache-Control', 'no-store, private');
    }

    public function index(Request $request, DesktopDeviceService $devices): JsonResponse
    {
        return response()->json(['data' => $devices->ownDevices($request->user())]);
    }

    public function revoke(Request $request, string $device, DesktopDeviceService $devices): Response
    {
        $devices->revokeManagedDevice($request->user(), (int) $device);

        return response()->noContent();
    }

    public function status(Request $request): JsonResponse
    {
        /** @var DesktopDevice $device */
        $device = $request->attributes->get('desktop.device');

        return response()->json(['data' => [
            'device_id' => (int) $device->getKey(),
            'status' => $device->status,
            'credential_expires_at_utc' => $device->credential_expires_at_utc?->format('Y-m-d\TH:i:s.u\Z'),
        ]]);
    }

    public function heartbeat(DesktopHeartbeatRequest $request, DesktopDeviceService $devices): JsonResponse
    {
        /** @var DesktopDevice $device */
        $device = $request->attributes->get('desktop.device');

        return response()->json(['data' => $devices->heartbeat(
            $request->user(),
            $device,
            $request->validated(),
            $request->user()->currentAccessToken()?->getKey(),
        )])->header('Cache-Control', 'no-store, private');
    }

    public function rotate(Request $request, DesktopDeviceService $devices): JsonResponse
    {
        /** @var DesktopDevice $device */
        $device = $request->attributes->get('desktop.device');

        return response()->json(['data' => $devices->rotateCurrentCredential(
            $request->user(),
            $device,
            $request->user()->currentAccessToken()?->getKey(),
        )])->header('Cache-Control', 'no-store, private');
    }

    public function revokeCurrent(Request $request, DesktopDeviceService $devices): Response
    {
        /** @var DesktopDevice $device */
        $device = $request->attributes->get('desktop.device');
        $devices->revokeCurrentDevice(
            $request->user(),
            $device,
            $request->user()->currentAccessToken()?->getKey(),
        );

        return response()->noContent();
    }
}
