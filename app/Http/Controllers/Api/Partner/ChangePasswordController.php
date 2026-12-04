<?php

namespace App\Http\Controllers\Api\Partner;

use App\Http\Controllers\Controller;
use App\Models\Partner;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use OpenApi\Attributes as OA;

/**
 * Settings > Change Password (owner and manager, both are logged in):
 *
 *   1. send-otp    "Enter Email to Verify"      -> 4-digit code to the account's email
 *   2. verify-otp  "Verification"               -> returns a short lived reset_token
 *   3. change      "Change your Password"       -> sets the new password, logs out every device
 */
class ChangePasswordController extends Controller
{
    private const OTP_MINUTES   = 10;
    private const TOKEN_MINUTES = 15;
    private const MAX_ATTEMPTS  = 5;

    #[OA\Post(
        path: '/api/partner/change-password/send-otp',
        operationId: 'partnerChangePasswordSendOtp',
        tags: ['Partner Auth'],
        summary: 'Change password step 1: send a 4-digit code to the account email',
        security: [['bearerAuth' => []], ['sanctum' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['email'],
            properties: [new OA\Property(property: 'email', type: 'string', example: 'naveenkarthick@skyraan.com', description: 'Must be the email of the logged-in account')]
        )),
        responses: [
            new OA\Response(response: 200, description: 'Code sent'),
            new OA\Response(response: 401, description: 'Unauthenticated'),
            new OA\Response(response: 422, description: 'Invalid email / not the email of this account'),
        ]
    )]
    public function sendOtp(Request $request)
    {
        $partner = $this->currentPartner($request);
        $request->validate(['email' => 'required|email'], ['email.email' => 'Enter valid email address']);
        $this->assertOwnEmail($request->email, $partner);

        $code = (string) random_int(1000, 9999);

        $partner->update([
            'otp'            => Hash::make($code),
            'otp_expires_at' => now()->addMinutes(self::OTP_MINUTES),
        ]);

        Cache::forget($this->attemptsKey($partner)); // a new code gives a fresh set of attempts

        // Local: no mail, the code is in storage/logs/laravel.log
        if (app()->environment('local')) {
            \Log::info("Change password OTP for {$partner->email}: $code");
        } else {
            try {
                Mail::raw("Your Salon verification code is $code", function ($m) use ($partner) {
                    $m->to($partner->email)->subject('Salon verification code');
                });
            } catch (\Throwable $e) {
                \Log::warning('Mail failed: ' . $e->getMessage());
            }
        }

        return response()->json(['status' => true, 'message' => 'Verification code sent to email']);
    }

    #[OA\Post(
        path: '/api/partner/change-password/verify-otp',
        operationId: 'partnerChangePasswordVerifyOtp',
        tags: ['Partner Auth'],
        summary: 'Change password step 2: verify the code, returns reset_token',
        security: [['bearerAuth' => []], ['sanctum' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['email', 'otp'],
            properties: [
                new OA\Property(property: 'email', type: 'string', example: 'naveenkarthick@skyraan.com'),
                new OA\Property(property: 'otp', type: 'string', example: '1234'),
            ]
        )),
        responses: [
            new OA\Response(response: 200, description: 'Returns reset_token (valid 15 minutes)'),
            new OA\Response(response: 422, description: 'Please enter a valid OTP'),
            new OA\Response(response: 429, description: 'Too many wrong attempts, request a new code'),
        ]
    )]
    public function verifyOtp(Request $request)
    {
        $partner = $this->currentPartner($request);
        $data    = $request->validate(['email' => 'required|email', 'otp' => 'required|digits:4']);
        $this->assertOwnEmail($data['email'], $partner);

        $key = $this->attemptsKey($partner);

        if ((int) Cache::get($key, 0) >= self::MAX_ATTEMPTS) {
            return response()->json([
                'status'  => false,
                'code'    => 'TOO_MANY_ATTEMPTS',
                'message' => 'Too many wrong attempts. Please request a new code.',
            ], 429);
        }

        if (!$this->secretIsValid($partner, $data['otp'])) {
            Cache::add($key, 0, now()->addMinutes(self::OTP_MINUTES));
            Cache::increment($key);

            return response()->json(['status' => false, 'message' => 'Please enter a valid OTP'], 422);
        }

        Cache::forget($key);

        $resetToken = Str::random(60);

        $partner->update([
            'otp'            => Hash::make($resetToken),
            'otp_expires_at' => now()->addMinutes(self::TOKEN_MINUTES),
        ]);

        return response()->json(['status' => true, 'reset_token' => $resetToken]);
    }

    #[OA\Post(
        path: '/api/partner/change-password',
        operationId: 'partnerChangePassword',
        tags: ['Partner Auth'],
        summary: 'Change password step 3: set the new password (every device is logged out)',
        security: [['bearerAuth' => []], ['sanctum' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['reset_token', 'password', 'password_confirmation'],
            properties: [
                new OA\Property(property: 'reset_token', type: 'string', description: 'Returned by change-password/verify-otp'),
                new OA\Property(property: 'password', type: 'string', example: 'Salon@12345', description: 'New password: 8+ characters, upper, lower, number and special character'),
                new OA\Property(property: 'password_confirmation', type: 'string', example: 'Salon@12345'),
            ]
        )),
        responses: [
            new OA\Response(response: 200, description: 'Password changed. The app must go to the Login screen'),
            new OA\Response(response: 422, description: 'Invalid or expired token / weak password / does not match / same as the current password'),
        ]
    )]
    public function change(Request $request)
    {
        $partner = $this->currentPartner($request);

        $data = $request->validate([
            'reset_token' => 'required|string',
            'password'    => [
                'required', 'string', 'min:8', 'confirmed',
                'regex:/[a-z]/', 'regex:/[A-Z]/', 'regex:/[0-9]/', 'regex:/[^A-Za-z0-9]/',
            ],
        ], [
            'password.min'       => 'Password must be at least 8 characters.',
            'password.regex'     => 'Password must include one uppercase, lowercase, a number and a special character.',
            'password.confirmed' => "Password doesn't match to new password",
        ]);

        if (!$this->secretIsValid($partner, $data['reset_token'])) {
            return response()->json(['status' => false, 'message' => 'Invalid or expired token. Please verify your email again.'], 422);
        }

        if (Hash::check($data['password'], $partner->password)) {
            throw ValidationException::withMessages([
                'password' => 'New password must be different from your current password',
            ]);
        }

        $partner->update([
            'password'       => $data['password'],   // hashed by the model cast
            'otp'            => null,
            'otp_expires_at' => null,
        ]);

        // log out every device, the app goes back to the Login screen (as in the design)
        $partner->tokens()->delete();

        return response()->json(['status' => true, 'message' => 'Password changed successfully']);
    }

    /* ------------------------------------------------------------------
     | Helpers
     * ------------------------------------------------------------------ */

    /** Only a partner account (owner or manager) can use this; a customer token gets 403. */
    private function currentPartner(Request $request): Partner
    {
        $user = $request->user();

        abort_unless($user instanceof Partner, 403, 'Forbidden');

        return $user;
    }

    /** The email typed on the screen must be the email of the logged-in account. */
    private function assertOwnEmail(string $email, Partner $partner): void
    {
        if (Str::lower(trim($email)) !== Str::lower($partner->email)) {
            throw ValidationException::withMessages([
                'email' => 'Enter the email address of your account',
            ]);
        }
    }

    /** Checks the 4-digit code (step 2) or the reset_token (step 3); both are stored hashed in `otp`. */
    private function secretIsValid(Partner $partner, string $value): bool
    {
        return $partner->otp
            && $partner->otp_expires_at
            && now()->lte($partner->otp_expires_at)
            && Hash::check($value, $partner->otp);
    }

    private function attemptsKey(Partner $partner): string
    {
        return 'partner-change-password-attempts:' . $partner->id;
    }
}