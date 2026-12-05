<?php

namespace App\Http\Controllers\Api\Customer;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\OtpVerification;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use OpenApi\Attributes as OA;

class ProfileController extends Controller
{
    private const OTP_MINUTES = 10;
    private const MAX_ATTEMPTS = 5;

    #[OA\Get(
        path: '/api/customer/profile',
        operationId: 'customerProfile',
        tags: ['Customer Profile'],
        summary: 'Get the authenticated customer profile',
        security: [['sanctum' => []]],
        responses: [new OA\Response(response: 200, description: 'Customer profile'), new OA\Response(response: 401, description: 'Unauthenticated')]
    )]
    public function show(Request $request)
    {
        return response()->json(['status' => true, 'data' => $this->profile($request->user())]);
    }

    #[OA\Patch(
        path: '/api/customer/profile',
        operationId: 'customerProfileUpdate',
        tags: ['Customer Profile'],
        summary: 'Update customer full name and birthday',
        security: [['sanctum' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(properties: [
            new OA\Property(property: 'name', type: 'string', maxLength: 100, example: 'Alexandria'),
            new OA\Property(property: 'birthday', type: 'string', format: 'date', nullable: true, example: '1990-06-20'),
        ])),
        responses: [new OA\Response(response: 200, description: 'Profile updated'), new OA\Response(response: 422, description: 'Invalid profile data')]
    )]
    public function update(Request $request)
    {
        $data = $request->validate([
            'name' => 'sometimes|required|string|max:100',
            'birthday' => 'sometimes|nullable|date_format:Y-m-d|before_or_equal:today',
        ]);

        if (!$data) {
            return response()->json(['status' => false, 'message' => 'Provide name or birthday to update.'], 422);
        }

        $request->user()->update($data);

        return response()->json(['status' => true, 'message' => 'Profile updated successfully.', 'data' => $this->profile($request->user()->fresh())]);
    }

    #[OA\Get(
        path: '/api/customer/profile/looking-for',
        operationId: 'customerLookingForShow',
        tags: ['Customer Profile'],
        summary: 'Get customer service audience preferences',
        security: [['sanctum' => []]],
        responses: [new OA\Response(response: 200, description: 'Selected audience values')]
    )]
    public function lookingFor(Request $request)
    {
        return response()->json(['status' => true, 'data' => ['looking_for' => $request->user()->looking_for ?? []]]);
    }

    #[OA\Put(
        path: '/api/customer/profile/looking-for',
        operationId: 'customerLookingForUpdate',
        tags: ['Customer Profile'],
        summary: 'Save customer service audience preferences',
        security: [['sanctum' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['looking_for'], properties: [
            new OA\Property(property: 'looking_for', type: 'array', minItems: 1, maxItems: 4, items: new OA\Items(type: 'string', enum: ['men', 'women', 'kids', 'everyone']), example: ['women', 'kids']),
        ])),
        responses: [new OA\Response(response: 200, description: 'Preferences saved'), new OA\Response(response: 422, description: 'Invalid or duplicate preferences')]
    )]
    public function updateLookingFor(Request $request)
    {
        $data = $request->validate([
            'looking_for' => 'required|array|min:1|max:4',
            'looking_for.*' => ['required', 'string', 'distinct', Rule::in(['men', 'women', 'kids', 'everyone'])],
        ]);
        $values = array_values(array_unique($data['looking_for']));

        if (in_array('everyone', $values, true) && count($values) > 1) {
            return response()->json(['status' => false, 'message' => 'Choose Everyone by itself, or choose one or more specific groups.'], 422);
        }

        $request->user()->update(['looking_for' => $values]);

        return response()->json(['status' => true, 'message' => 'Preferences saved.', 'data' => ['looking_for' => $values]]);
    }

    #[OA\Post(
        path: '/api/customer/profile/photo',
        operationId: 'customerProfilePhoto',
        tags: ['Customer Profile'],
        summary: 'Upload or replace customer profile photo',
        security: [['sanctum' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\MediaType(mediaType: 'multipart/form-data', schema: new OA\Schema(required: ['photo'], properties: [
            new OA\Property(property: 'photo', type: 'string', format: 'binary', description: 'JPG, PNG, or WebP; maximum 5 MB'),
        ]))),
        responses: [new OA\Response(response: 200, description: 'Photo saved'), new OA\Response(response: 422, description: 'Invalid image')]
    )]
    public function photo(Request $request)
    {
        $request->validate(['photo' => 'required|image|mimes:jpg,jpeg,png,webp|max:5120']);
        $customer = $request->user();
        $oldPhoto = $customer->photo;
        $path = $request->file('photo')->store("customers/{$customer->id}", 'public');
        $customer->update(['photo' => $path]);

        if ($oldPhoto) {
            Storage::disk('public')->delete($oldPhoto);
        }

        return response()->json(['status' => true, 'message' => 'Profile photo updated.', 'data' => $this->profile($customer->fresh())]);
    }

    #[OA\Post(
        path: '/api/customer/profile/email/request-otp',
        operationId: 'customerProfileEmailRequestOtp',
        tags: ['Customer Profile'],
        summary: 'Send a verification code to a new email address',
        security: [['sanctum' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['email'], properties: [new OA\Property(property: 'email', type: 'string', format: 'email', example: 'alex@example.com')])),
        responses: [new OA\Response(response: 200, description: 'Email verification code sent'), new OA\Response(response: 422, description: 'Email is invalid or already used')]
    )]
    public function requestEmailOtp(Request $request)
    {
        $customer = $request->user();
        $data = $request->validate([
            'email' => ['required', 'email:rfc', 'max:191', Rule::unique('customers', 'email')->ignore($customer->id)],
        ]);
        $email = mb_strtolower(trim($data['email']));
        $code = $this->createOtp('email', $email);

        if (app()->environment('local')) {
            Log::info("Customer email OTP for {$email}: {$code}");
        } else {
            Mail::raw("Your Salon email verification code is {$code}. It expires in 10 minutes.", fn ($message) => $message->to($email)->subject('Verify your Salon email'));
        }

        return response()->json(['status' => true, 'message' => 'Verification code sent to the email address.']);
    }

    #[OA\Post(
        path: '/api/customer/profile/email/verify-otp',
        operationId: 'customerProfileEmailVerifyOtp',
        tags: ['Customer Profile'],
        summary: 'Verify and save the customer email address',
        security: [['sanctum' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['email', 'otp'], properties: [
            new OA\Property(property: 'email', type: 'string', format: 'email', example: 'alex@example.com'),
            new OA\Property(property: 'otp', type: 'string', example: '1234'),
        ])),
        responses: [new OA\Response(response: 200, description: 'Email verified and saved'), new OA\Response(response: 422, description: 'Invalid or expired code')]
    )]
    public function verifyEmailOtp(Request $request)
    {
        $data = $request->validate(['email' => 'required|email:rfc|max:191', 'otp' => 'required|digits:4']);
        $email = mb_strtolower(trim($data['email']));
        $customer = $request->user();
        $this->verifyOtpOrFail('email', $email, $data['otp']);

        if (Customer::where('email', $email)->where('id', '<>', $customer->id)->exists()) {
            return response()->json(['status' => false, 'message' => 'This email address is already in use.'], 422);
        }

        $customer->update(['email' => $email]);
        OtpVerification::where('type', 'email')->where('identifier', $email)->delete();

        return response()->json(['status' => true, 'message' => 'Email address verified and saved.', 'data' => $this->profile($customer->fresh())]);
    }

    #[OA\Post(
        path: '/api/customer/profile/mobile/request-otp',
        operationId: 'customerProfileMobileRequestOtp',
        tags: ['Customer Profile'],
        summary: 'Send a code to a new mobile number (change limited to once every 30 days)',
        security: [['sanctum' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['mobile'], properties: [
            new OA\Property(property: 'country_code', type: 'string', example: '+91'),
            new OA\Property(property: 'mobile', type: 'string', example: '9876543210'),
        ])),
        responses: [new OA\Response(response: 200, description: 'Mobile verification code sent'), new OA\Response(response: 409, description: 'Mobile change cooldown is active'), new OA\Response(response: 422, description: 'Mobile number is invalid or already used')]
    )]
    public function requestMobileOtp(Request $request)
    {
        $customer = $request->user();
        if ($this->mobileChangeLocked($customer)) {
            return $this->mobileCooldownResponse($customer);
        }

        $data = $request->validate([
            'country_code' => ['nullable', 'regex:/^\+\d{1,4}$/'],
            'mobile' => 'required|digits_between:6,15',
        ]);
        $countryCode = $data['country_code'] ?? '+91';
        $identifier = $countryCode . $data['mobile'];

        if (Customer::where('country_code', $countryCode)->where('mobile', $data['mobile'])->exists()) {
            return response()->json(['status' => false, 'message' => 'This mobile number is already in use.'], 422);
        }

        $code = $this->createOtp('mobile', $identifier);
        if (app()->environment('local')) {
            Log::info("Customer mobile OTP for {$identifier}: {$code}");
        } else {
            Log::warning("SMS provider is not configured; customer profile OTP for {$identifier} was not delivered.");
        }

        return response()->json(['status' => true, 'message' => 'Verification code sent to the mobile number.']);
    }

    #[OA\Post(
        path: '/api/customer/profile/mobile/verify-otp',
        operationId: 'customerProfileMobileVerifyOtp',
        tags: ['Customer Profile'],
        summary: 'Verify and save a new customer mobile number',
        security: [['sanctum' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['mobile', 'otp'], properties: [
            new OA\Property(property: 'country_code', type: 'string', example: '+91'),
            new OA\Property(property: 'mobile', type: 'string', example: '9876543210'),
            new OA\Property(property: 'otp', type: 'string', example: '1234'),
        ])),
        responses: [new OA\Response(response: 200, description: 'Mobile number changed'), new OA\Response(response: 409, description: 'Mobile change cooldown is active'), new OA\Response(response: 422, description: 'Invalid or expired code')]
    )]
    public function verifyMobileOtp(Request $request)
    {
        $customer = $request->user();
        if ($this->mobileChangeLocked($customer)) {
            return $this->mobileCooldownResponse($customer);
        }

        $data = $request->validate([
            'country_code' => ['nullable', 'regex:/^\+\d{1,4}$/'],
            'mobile' => 'required|digits_between:6,15',
            'otp' => 'required|digits:4',
        ]);
        $countryCode = $data['country_code'] ?? '+91';
        $identifier = $countryCode . $data['mobile'];
        $this->verifyOtpOrFail('mobile', $identifier, $data['otp']);

        if (Customer::where('country_code', $countryCode)->where('mobile', $data['mobile'])->where('id', '<>', $customer->id)->exists()) {
            return response()->json(['status' => false, 'message' => 'This mobile number is already in use.'], 422);
        }

        $customer->update([
            'country_code' => $countryCode,
            'mobile' => $data['mobile'],
            'mobile_verified_at' => now(),
            'mobile_changed_at' => now(),
        ]);
        OtpVerification::where('type', 'mobile')->where('identifier', $identifier)->delete();

        return response()->json(['status' => true, 'message' => 'Mobile number verified and changed.', 'data' => $this->profile($customer->fresh())]);
    }

    private function profile(Customer $customer): array
    {
        return $customer->toApiArray() + [
            'mobile_change_available_at' => $customer->mobile_changed_at?->copy()->addDays(30)->toIso8601String(),
            'can_change_mobile' => !$this->mobileChangeLocked($customer),
        ];
    }

    private function mobileChangeLocked(Customer $customer): bool
    {
        return $customer->mobile_changed_at !== null && $customer->mobile_changed_at->gt(now()->subDays(30));
    }

    private function mobileCooldownResponse(Customer $customer)
    {
        return response()->json([
            'status' => false,
            'code' => 'MOBILE_CHANGE_COOLDOWN',
            'message' => 'Mobile number can only be changed once every 30 days.',
            'available_at' => $customer->mobile_changed_at?->copy()->addDays(30)->toIso8601String(),
        ], 409);
    }

    private function createOtp(string $type, string $identifier): string
    {
        $code = (string) random_int(1000, 9999);
        OtpVerification::updateOrCreate(
            ['type' => $type, 'identifier' => $identifier],
            ['otp' => Hash::make($code), 'attempts' => 0, 'expires_at' => now()->addMinutes(self::OTP_MINUTES)]
        );

        return $code;
    }

    private function verifyOtpOrFail(string $type, string $identifier, string $code): void
    {
        $record = OtpVerification::where('type', $type)->where('identifier', $identifier)->latest('id')->first();

        if (!$record || $record->expires_at->isPast() || $record->attempts >= self::MAX_ATTEMPTS) {
            abort(response()->json(['status' => false, 'message' => 'Invalid or expired verification code.'], 422));
        }

        if (!Hash::check($code, $record->otp)) {
            $record->increment('attempts');
            abort(response()->json(['status' => false, 'message' => 'Invalid or expired verification code.'], 422));
        }
    }
}
