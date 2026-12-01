<?php

namespace App\Http\Controllers\Api\Customer;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use OpenApi\Attributes as OA;

class AuthController extends Controller
{
    private const OTP_MINUTES   = 10;
    private const MAX_ATTEMPTS  = 5;
    private const DEVICE_FIELDS = ['device_id', 'device_token', 'device_type', 'app_version'];

    #[OA\Post(
        path: '/api/customer/register',
        operationId: 'customerRegister',
        tags: ['Customer Auth'],
        summary: 'Sign up with name + mobile number (sends a 4-digit code)',
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['name', 'mobile'],
            properties: [
                new OA\Property(property: 'name', type: 'string', example: 'Alexandria'),
                new OA\Property(property: 'country_code', type: 'string', example: '+91'),
                new OA\Property(property: 'mobile', type: 'string', example: '9876543210'),
            ]
        )),
        responses: [
            new OA\Response(response: 200, description: 'Code sent'),
            new OA\Response(response: 409, description: 'ALREADY_REGISTERED: ask the user to log in'),
            new OA\Response(response: 422, description: 'Validation error'),
        ]
    )]
    public function register(Request $request)
    {
        $data = $request->validate([
            'name'         => 'required|string|max:100',
            'country_code' => ['nullable', 'regex:/^\+\d{1,4}$/'],
            'mobile'       => 'required|digits_between:6,15',
        ]);

        $countryCode = $data['country_code'] ?? '+91';

        $existing = $this->find($countryCode, $data['mobile']);

        if ($existing && $existing->mobile_verified_at) {
            return response()->json([
                'status'  => false,
                'code'    => 'ALREADY_REGISTERED',
                'message' => 'This mobile number is already registered. Please log in.',
            ], 409);
        }

        try {
            // never verified before: just refresh the name and send a new code
            $customer = Customer::updateOrCreate(
                ['country_code' => $countryCode, 'mobile' => $data['mobile']],
                ['name' => $data['name']]
            );
        } catch (QueryException $e) {
            // double tap on Sign Up: the unique index caught the second request
            if ((string) $e->getCode() !== '23000') {
                throw $e;
            }

            $customer = $this->find($countryCode, $data['mobile']);
        }

        $this->sendOtp($customer);

        return response()->json(['status' => true, 'message' => 'Verification code sent']);
    }

    #[OA\Post(
        path: '/api/customer/login',
        operationId: 'customerLogin',
        tags: ['Customer Auth'],
        summary: 'Login with mobile number (sends a 4-digit code)',
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['mobile'],
            properties: [
                new OA\Property(property: 'country_code', type: 'string', example: '+91'),
                new OA\Property(property: 'mobile', type: 'string', example: '9876543210'),
            ]
        )),
        responses: [
            new OA\Response(response: 200, description: 'Code sent'),
            new OA\Response(response: 403, description: 'ACCOUNT_DISABLED'),
            new OA\Response(response: 404, description: 'NOT_REGISTERED: ask the user to sign up'),
        ]
    )]
    public function login(Request $request)
    {
        $data = $request->validate([
            'country_code' => ['nullable', 'regex:/^\+\d{1,4}$/'],
            'mobile'       => 'required|digits_between:6,15',
        ]);

        $customer = $this->find($data['country_code'] ?? '+91', $data['mobile']);

        if (!$customer || !$customer->mobile_verified_at) {
            return response()->json([
                'status'  => false,
                'code'    => 'NOT_REGISTERED',
                'message' => 'This mobile number is not registered. Please sign up.',
            ], 404);
        }

        if (!$customer->is_active) {
            return response()->json([
                'status'  => false,
                'code'    => 'ACCOUNT_DISABLED',
                'message' => 'Your account is disabled. Please contact support.',
            ], 403);
        }

        $this->sendOtp($customer);

        return response()->json(['status' => true, 'message' => 'Verification code sent']);
    }

    #[OA\Post(
        path: '/api/customer/verify-otp',
        operationId: 'customerVerifyOtp',
        tags: ['Customer Auth'],
        summary: 'Verify the code (sign up and login), returns the token',
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['mobile', 'otp'],
            properties: [
                new OA\Property(property: 'country_code', type: 'string', example: '+91'),
                new OA\Property(property: 'mobile', type: 'string', example: '9876543210'),
                new OA\Property(property: 'otp', type: 'string', example: '1234'),
                new OA\Property(property: 'device_id', type: 'string'),
                new OA\Property(property: 'device_token', type: 'string'),
                new OA\Property(property: 'device_type', type: 'string', example: 'android'),
                new OA\Property(property: 'app_version', type: 'string', example: '1.0.0'),
            ]
        )),
        responses: [
            new OA\Response(response: 200, description: 'Verified, returns token and customer'),
            new OA\Response(response: 422, description: 'Invalid or expired code'),
            new OA\Response(response: 429, description: 'Too many wrong attempts'),
        ]
    )]
    public function verifyOtp(Request $request)
    {
        $data = $request->validate([
            'country_code' => ['nullable', 'regex:/^\+\d{1,4}$/'],
            'mobile'       => 'required|digits_between:6,15',
            'otp'          => 'required|digits:4',
            'device_id'    => 'nullable|string',
            'device_token' => 'nullable|string',
            'device_type'  => 'nullable|in:android,ios',
            'app_version'  => 'nullable|string|max:20',
        ]);

        $customer = $this->find($data['country_code'] ?? '+91', $data['mobile']);

        if (!$customer || !$customer->otp) {
            return $this->invalidCode();
        }

        if ($customer->otp_attempts >= self::MAX_ATTEMPTS) {
            return response()->json([
                'status'  => false,
                'code'    => 'TOO_MANY_ATTEMPTS',
                'message' => 'Too many wrong attempts. Please request a new code.',
            ], 429);
        }

        if (now()->gt($customer->otp_expires_at) || !Hash::check($data['otp'], $customer->otp)) {
            $customer->increment('otp_attempts');

            return $this->invalidCode();
        }

        if (!$customer->is_active) {
            return response()->json([
                'status'  => false,
                'code'    => 'ACCOUNT_DISABLED',
                'message' => 'Your account is disabled. Please contact support.',
            ], 403);
        }

        $isNew = !$customer->mobile_verified_at;

        $customer->update(array_filter($request->only(self::DEVICE_FIELDS)) + [
            'mobile_verified_at' => $customer->mobile_verified_at ?? now(),
            'otp'                => null,
            'otp_expires_at'     => null,
            'otp_attempts'       => 0,
        ]);

        return response()->json([
            'status'      => true,
            'is_new_user' => $isNew,
            'token'       => $customer->createToken('customer', ['customer'])->plainTextToken,
            'customer'    => $customer->toApiArray(),
        ]);
    }

    #[OA\Post(
        path: '/api/customer/resend-otp',
        operationId: 'customerResendOtp',
        tags: ['Customer Auth'],
        summary: 'Resend the code',
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['mobile'],
            properties: [
                new OA\Property(property: 'country_code', type: 'string', example: '+91'),
                new OA\Property(property: 'mobile', type: 'string', example: '9876543210'),
            ]
        )),
        responses: [new OA\Response(response: 200, description: 'Code sent')]
    )]
    public function resendOtp(Request $request)
    {
        $data = $request->validate([
            'country_code' => ['nullable', 'regex:/^\+\d{1,4}$/'],
            'mobile'       => 'required|digits_between:6,15',
        ]);

        $customer = $this->find($data['country_code'] ?? '+91', $data['mobile']);

        if ($customer && $customer->is_active) {
            $this->sendOtp($customer);
        }

        return response()->json(['status' => true, 'message' => 'If the number is registered, a code was sent']);
    }

    #[OA\Post(
        path: '/api/customer/logout',
        operationId: 'customerLogout',
        tags: ['Customer Auth'],
        summary: 'Logout',
        security: [['sanctum' => []]],
        requestBody: new OA\RequestBody(required: false, content: new OA\JsonContent(
            properties: [new OA\Property(property: 'device_id', type: 'string', description: 'Optional. Clears the push token if it matches this device')]
        )),
        responses: [
            new OA\Response(response: 200, description: 'Logged out'),
            new OA\Response(response: 401, description: 'Unauthenticated'),
        ]
    )]
    public function logout(Request $request)
    {
        $request->validate(['device_id' => 'nullable|string']);

        $customer = $request->user();

        $customer->currentAccessToken()->delete();

        if ($request->filled('device_id') && $customer->device_id === $request->device_id) {
            $customer->update(['device_id' => null, 'device_token' => null]);
        }

        return response()->json(['status' => true, 'message' => 'Logged out']);
    }

    /* ------------------------------------------------------------------
     | Helpers
     * ------------------------------------------------------------------ */

    private function find(string $countryCode, string $mobile): ?Customer
    {
        return Customer::where('country_code', $countryCode)->where('mobile', $mobile)->first();
    }

    private function invalidCode()
    {
        return response()->json(['status' => false, 'message' => 'Invalid or expired code'], 422);
    }

    private function sendOtp(Customer $customer): void
    {
        $code = (string) random_int(1000, 9999);

        $customer->update([
            'otp'            => Hash::make($code),
            'otp_expires_at' => now()->addMinutes(self::OTP_MINUTES),
            'otp_attempts'   => 0,
        ]);

        // Local: no SMS, the code is in storage/logs/laravel.log
        if (app()->environment('local')) {
            \Log::info("Customer OTP for {$customer->country_code}{$customer->mobile}: $code");
            return;
        }

        // TODO: plug in the SMS provider (MSG91 / Twilio ...) here.
        \Log::warning("SMS provider not configured, code not sent to {$customer->country_code}{$customer->mobile}");
    }
}