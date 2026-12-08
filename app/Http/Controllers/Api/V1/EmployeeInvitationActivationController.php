<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Employees\EmployeeInvitationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class EmployeeInvitationActivationController extends Controller
{
    public function store(Request $request, EmployeeInvitationService $invitations): JsonResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string', 'max:128'],
            'email' => ['nullable', 'email', 'max:255'],
            'password' => ['required', 'string', 'max:255', 'confirmed'],
        ]);

        try {
            $invitations->accept($data['token'], $data['password'], $data['email'] ?? null);
        } catch (ValidationException $exception) {
            if (array_key_exists('invitation', $exception->errors())) {
                throw ValidationException::withMessages(['invitation' => 'Invalid or expired invitation.']);
            }

            throw $exception;
        }

        return response()->json(['message' => 'Account activated. Please sign in.']);
    }
}
