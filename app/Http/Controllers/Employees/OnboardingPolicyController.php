<?php

namespace App\Http\Controllers\Employees;

use App\Http\Controllers\Controller;
use App\Services\Employees\OnboardingPolicyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

class OnboardingPolicyController extends Controller
{
    public function index(Request $request, OnboardingPolicyService $service): JsonResponse
    {
        return response()->json(['data' => $service->current($request->user(), $request)])->header('Cache-Control', 'no-store');
    }

    public function manage(Request $request, OnboardingPolicyService $service): JsonResponse
    {
        return response()->json(['data' => $service->manageList($request->user())])->header('Cache-Control', 'no-store');
    }

    public function manageContent(Request $request, int $policy, OnboardingPolicyService $service)
    {
        return $this->streamPdf($service->manageContent($request->user(), $policy));
    }

    public function content(Request $request, int $policy, OnboardingPolicyService $service)
    {
        $path = $service->content($request->user(), $policy);
        $stream = @fopen($path, 'rb');
        if ($stream === false) {
            throw new ServiceUnavailableHttpException(null, 'Policy document storage is unavailable.');
        }
        try {
            $service->rememberContentOpened($request->user(), $policy, $request);
        } catch (\Throwable $exception) {
            fclose($stream);
            throw $exception;
        }

        return $this->streamOpenHandle($stream);
    }

    private function streamPdf(string $path)
    {
        $stream = @fopen($path, 'rb');
        if ($stream === false) {
            throw new ServiceUnavailableHttpException(null, 'Policy document storage is unavailable.');
        }

        return $this->streamOpenHandle($stream);
    }

    /** @param resource $stream */
    private function streamOpenHandle($stream)
    {
        return response()->stream(static function () use ($stream): void {
            try {
                fpassthru($stream);
            } finally {
                fclose($stream);
            }
        }, 200, [
            'Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="onboarding-policy.pdf"',
            'Cache-Control' => 'private, no-store, max-age=0', 'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
    }

    public function read(Request $request, int $policy, OnboardingPolicyService $service): JsonResponse
    {
        return response()->json(['data' => $service->recordRead($request->user(), $policy, $request->all(), $request)])
            ->header('Cache-Control', 'no-store');
    }

    public function accept(Request $request, int $policy, OnboardingPolicyService $service): JsonResponse
    {
        return response()->json(['data' => $service->accept($request->user(), $policy, $request->all(), $request)])
            ->header('Cache-Control', 'no-store');
    }

    public function upload(Request $request, OnboardingPolicyService $service): JsonResponse
    {
        if (array_diff(array_keys($request->all()), ['policy_type', 'version', 'title', 'mandatory', 'file', '_token']) !== []) {
            throw ValidationException::withMessages(['policy' => 'Provide only the approved policy metadata and PDF.']);
        }
        $request->validate(['file' => ['required', 'file', 'max:5120']]);
        $data = $service->upload($request->user(), $request->only(['policy_type', 'version', 'title', 'mandatory']), $request->file('file'));

        return response()->json(['data' => $data], 201)->header('Cache-Control', 'no-store');
    }

    public function publish(Request $request, int $policy, OnboardingPolicyService $service): JsonResponse
    {
        if ($request->except('_token') !== []) {
            throw ValidationException::withMessages(['policy' => 'Publishing accepts only the policy ID in the route.']);
        }

        return response()->json(['data' => $service->publish($request->user(), $policy)])->header('Cache-Control', 'no-store');
    }

    public function update(Request $request, int $policy, OnboardingPolicyService $service): JsonResponse
    {
        if (array_diff(array_keys($request->all()), ['title', 'mandatory', 'version', 'file', '_token', '_method']) !== []) {
            throw ValidationException::withMessages(['policy' => 'Provide only the approved policy metadata and PDF.']);
        }
        if ($request->hasFile('file')) {
            $request->validate(['file' => ['required', 'file', 'max:5120']]);
        }

        return response()->json([
            'data' => $service->update($request->user(), $policy, $request->only(['title', 'mandatory', 'version']), $request->file('file')),
        ])->header('Cache-Control', 'no-store');
    }
}
