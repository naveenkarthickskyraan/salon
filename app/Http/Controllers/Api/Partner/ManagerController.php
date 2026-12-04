<?php

namespace App\Http\Controllers\Api\Partner;

use App\Http\Controllers\Controller;
use App\Models\OtpVerification;
use App\Models\Partner;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use OpenApi\Attributes as OA;

/**
 * Owner creates and manages managers.
 * A manager is a Partner row with role = manager, owner_id = the owner,
 * and managed_salon_id = the branch (main or sub) the manager works for.
 */
class ManagerController extends Controller
{
    /* ------------------------------------------------------------------
     | Helpers
     * ------------------------------------------------------------------ */

    private function denyUnlessOwner(Request $request)
    {
        if ($request->user()->role !== Partner::ROLE_OWNER) {
            return response()->json(['status' => false, 'message' => 'Only owners can manage managers.'], 403);
        }

        return null;
    }

    private function findManager(Partner $owner, $id): ?Partner
    {
        return Partner::with('managedSalon')
            ->where('id', $id)
            ->where('owner_id', $owner->id)
            ->where('role', Partner::ROLE_MANAGER)
            ->first();
    }

    private function notFound()
    {
        return response()->json(['status' => false, 'message' => 'Manager not found.'], 404);
    }

    private function passwordRules(): array
    {
        return ['string', 'min:8', 'regex:/[a-z]/', 'regex:/[A-Z]/', 'regex:/[0-9]/', 'regex:/[^A-Za-z0-9]/'];
    }

    private function messages(): array
    {
        return [
            'email.email'        => 'Enter Valid Email Address',
            'email.unique'       => 'This email address already existed',
            'mobile_number.regex'  => 'Enter a valid 10-digit mobile number.',
            'mobile_number.unique' => 'This mobile number already existed',
            'password.min'       => 'Password must be at least 8 characters.',
            'password.regex'     => 'Password must include one uppercase, lowercase, a number and a special character.',
            'salon_id.exists'    => 'Selected branch does not belong to you.',
        ];
    }

    private function otpIsValid(string $type, string $identifier, ?string $otp): bool
    {
        if (!$otp) {
            return false;
        }

        $record = OtpVerification::where('type', $type)
            ->where('identifier', $identifier)
            ->where('expires_at', '>', now())
            ->latest('id')
            ->first();

        if (!$record || $record->attempts >= 5) {
            return false;
        }

        if (!Hash::check($otp, $record->otp)) {
            $record->increment('attempts');
            return false;
        }

        return true;
    }

    private function ownerSalonRule(Partner $owner)
    {
        return Rule::exists('salons', 'id')->where('partner_id', $owner->id);
    }

    private function format(Partner $m): array
    {
        $salon = $m->managedSalon;

        return [
            'id'            => $m->id,
            'name'          => $m->name,
            'gender'        => $m->gender,
            'status'        => $m->is_active ? 'active' : 'inactive',
            'is_active'     => (bool) $m->is_active,
            'mobile_number' => $m->mobile_number,
            'email'         => $m->email,
            'profile_image' => $m->profile_image ? Storage::disk('public')->url($m->profile_image) : null,
            'branch'        => $salon ? [
                'id'            => $salon->id,
                'business_name' => $salon->business_name,
                'is_main'       => (bool) $salon->is_main,
                'locality'      => $salon->locality,
                'city'          => $salon->city,
            ] : null,
            'created_at'    => $m->created_at?->toDateTimeString(),
        ];
    }

    /* ------------------------------------------------------------------
     | List
     * ------------------------------------------------------------------ */

    #[OA\Get(
        path: '/api/partner/managers',
        operationId: 'partnerManagersList',
        tags: ['Partner Managers'],
        summary: 'List managers (all branches, or filter by branch / status)',
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'salon_id', in: 'query', required: false, description: 'Filter by branch (main or sub)', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'status', in: 'query', required: false, schema: new OA\Schema(type: 'string', enum: ['active', 'inactive'])),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Managers list'),
            new OA\Response(response: 401, description: 'Unauthenticated'),
            new OA\Response(response: 403, description: 'Owners only'),
        ]
    )]
    public function index(Request $request)
    {
        if ($deny = $this->denyUnlessOwner($request)) {
            return $deny;
        }

        $owner = $request->user();

        $query = Partner::with('managedSalon')
            ->where('owner_id', $owner->id)
            ->where('role', Partner::ROLE_MANAGER);

        if ($request->filled('salon_id')) {
            $query->where('managed_salon_id', (int) $request->salon_id);
        }
        if (in_array($request->status, ['active', 'inactive'], true)) {
            $query->where('is_active', $request->status === 'active');
        }

        return response()->json([
            'status' => true,
            'data'   => $query->latest('id')->get()->map(fn ($m) => $this->format($m))->values(),
        ]);
    }

    /* ------------------------------------------------------------------
     | Check email / mobile before sending OTP
     * ------------------------------------------------------------------ */

    #[OA\Post(
        path: '/api/partner/managers/check-availability',
        operationId: 'partnerManagerCheck',
        tags: ['Partner Managers'],
        summary: 'Check that a manager email / mobile is free (call this before sending the OTP)',
        security: [['bearerAuth' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'email', type: 'string', example: 'manager@gmail.com', description: 'Send email or mobile_number (or both)'),
                new OA\Property(property: 'mobile_number', type: 'string', example: '9876543210'),
                new OA\Property(property: 'ignore_manager_id', type: 'integer', nullable: true, description: 'When editing, the manager being edited'),
            ]
        )),
        responses: [
            new OA\Response(response: 200, description: 'Available'),
            new OA\Response(response: 422, description: 'Invalid or already taken'),
        ]
    )]
    public function checkAvailability(Request $request)
    {
        if ($deny = $this->denyUnlessOwner($request)) {
            return $deny;
        }

        $ignore = $request->input('ignore_manager_id');

        $validator = Validator::make($request->all(), [
            'email'         => ['required_without:mobile_number', 'nullable', 'email:rfc', 'max:191', Rule::unique('partners', 'email')->ignore($ignore)],
            'mobile_number' => ['required_without:email', 'nullable', 'regex:/^[6-9]\d{9}$/', Rule::unique('partners', 'mobile_number')->ignore($ignore)],
        ], $this->messages());

        if ($validator->fails()) {
            return response()->json([
                'status'  => false,
                'message' => $validator->errors()->first(),
                'errors'  => $validator->errors(),
            ], 422);
        }

        return response()->json(['status' => true, 'message' => 'Available']);
    }

    /* ------------------------------------------------------------------
     | Create
     * ------------------------------------------------------------------ */

    #[OA\Post(
        path: '/api/partner/managers',
        operationId: 'partnerManagerCreate',
        tags: ['Partner Managers'],
        summary: 'Create a manager for a branch (main or sub). Email and mobile OTPs must be verified.',
        security: [['bearerAuth' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\MediaType(
            mediaType: 'multipart/form-data',
            schema: new OA\Schema(
                required: ['salon_id', 'name', 'gender', 'mobile_number', 'mobile_otp', 'email', 'email_otp', 'password'],
                properties: [
                    new OA\Property(property: 'salon_id', type: 'integer', example: 1, description: 'Branch this manager works for (main or sub branch of this owner)'),
                    new OA\Property(property: 'name', type: 'string', example: 'Riley Madison'),
                    new OA\Property(property: 'gender', type: 'string', enum: ['male', 'female'], example: 'male'),
                    new OA\Property(property: 'mobile_number', type: 'string', example: '9876543210'),
                    new OA\Property(property: 'mobile_otp', type: 'string', example: '1234'),
                    new OA\Property(property: 'email', type: 'string', format: 'email', example: 'riley@gmail.com'),
                    new OA\Property(property: 'email_otp', type: 'string', example: '4031'),
                    new OA\Property(property: 'password', type: 'string', example: 'Riley@12345'),
                    new OA\Property(property: 'profile_image', type: 'string', format: 'binary', description: 'Optional (jpg, jpeg, png, webp, max 5 MB)'),
                ]
            )
        )),
        responses: [
            new OA\Response(response: 201, description: 'Manager created'),
            new OA\Response(response: 403, description: 'Owners only'),
            new OA\Response(response: 422, description: 'Validation or OTP failed'),
        ]
    )]
    public function store(Request $request)
    {
        if ($deny = $this->denyUnlessOwner($request)) {
            return $deny;
        }

        $owner = $request->user();

        $validator = Validator::make($request->all(), [
            'salon_id'      => ['required', 'integer', $this->ownerSalonRule($owner)],
            'name'          => 'required|string|max:100',
            'gender'        => 'required|in:male,female',
            'mobile_number' => ['required', 'regex:/^[6-9]\d{9}$/', 'unique:partners,mobile_number'],
            'mobile_otp'    => 'required|digits:4',
            'email'         => ['required', 'email:rfc', 'max:191', 'unique:partners,email'],
            'email_otp'     => 'required|digits:4',
            'password'      => array_merge(['required'], $this->passwordRules()),
            'profile_image' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:5120',
        ], $this->messages());

        if ($validator->fails()) {
            return response()->json(['status' => false, 'message' => 'Validation failed.', 'errors' => $validator->errors()], 422);
        }

        $otpErrors = [];
        if (!$this->otpIsValid('mobile', $request->mobile_number, $request->mobile_otp)) {
            $otpErrors['mobile_otp'] = ['Invalid or expired mobile OTP.'];
        }
        if (!$this->otpIsValid('email', $request->email, $request->email_otp)) {
            $otpErrors['email_otp'] = ['Invalid or expired email OTP.'];
        }
        if ($otpErrors) {
            return response()->json(['status' => false, 'message' => 'OTP verification failed.', 'errors' => $otpErrors], 422);
        }

        $imagePath = null;

        try {
            $manager = DB::transaction(function () use ($request, $owner, &$imagePath) {
                if ($request->hasFile('profile_image')) {
                    $imagePath = $request->file('profile_image')->store("managers/{$owner->id}", 'public');
                }

                $manager = Partner::create([
                    'role'               => Partner::ROLE_MANAGER,
                    'owner_id'           => $owner->id,
                    'managed_salon_id'   => $request->salon_id,
                    'name'               => $request->name,
                    'gender'             => $request->gender,
                    'mobile_number'      => $request->mobile_number,
                    'mobile_verified_at' => now(),
                    'email'              => $request->email,
                    'email_verified_at'  => now(),
                    'password'           => $request->password,
                    'profile_image'      => $imagePath,
                    'is_active'          => true,
                ]);

                OtpVerification::where('type', 'email')->where('identifier', $request->email)->delete();
                OtpVerification::where('type', 'mobile')->where('identifier', $request->mobile_number)->delete();

                return $manager;
            });
        } catch (\Throwable $e) {
            if ($imagePath) {
                Storage::disk('public')->delete($imagePath);
            }
            \Log::error('Manager create failed', ['owner_id' => $owner->id, 'error' => $e->getMessage()]);

            return response()->json(['status' => false, 'message' => 'Something went wrong while creating the manager.'], 500);
        }

        $manager->load('managedSalon');

        return response()->json([
            'status'  => true,
            'message' => 'Manager created successfully.',
            'data'    => $this->format($manager),
        ], 201);
    }

    /* ------------------------------------------------------------------
     | Detail
     * ------------------------------------------------------------------ */

    #[OA\Get(
        path: '/api/partner/managers/{id}',
        operationId: 'partnerManagerShow',
        tags: ['Partner Managers'],
        summary: 'Manager detail (the password is never returned)',
        security: [['bearerAuth' => []]],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [
            new OA\Response(response: 200, description: 'Manager detail'),
            new OA\Response(response: 404, description: 'Manager not found'),
        ]
    )]
    public function show(Request $request, $id)
    {
        if ($deny = $this->denyUnlessOwner($request)) {
            return $deny;
        }

        $manager = $this->findManager($request->user(), $id);

        return $manager
            ? response()->json(['status' => true, 'data' => $this->format($manager)])
            : $this->notFound();
    }

    /* ------------------------------------------------------------------
     | Edit basic details (name, gender, mobile, photo, branch)
     * ------------------------------------------------------------------ */

    #[OA\Post(
        path: '/api/partner/managers/{id}/basic',
        operationId: 'partnerManagerUpdateBasic',
        tags: ['Partner Managers'],
        summary: 'Edit basic details. Send only the fields that changed. A new mobile_number needs mobile_otp.',
        security: [['bearerAuth' => []]],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\MediaType(
            mediaType: 'multipart/form-data',
            schema: new OA\Schema(properties: [
                new OA\Property(property: 'name', type: 'string', example: 'Riley Madison'),
                new OA\Property(property: 'gender', type: 'string', enum: ['male', 'female']),
                new OA\Property(property: 'mobile_number', type: 'string', example: '9876543211', description: 'Must differ from the current number'),
                new OA\Property(property: 'mobile_otp', type: 'string', example: '1234', description: 'Required when mobile_number is sent'),
                new OA\Property(property: 'salon_id', type: 'integer', description: 'Move the manager to another branch'),
                new OA\Property(property: 'profile_image', type: 'string', format: 'binary'),
            ])
        )),
        responses: [
            new OA\Response(response: 200, description: 'Updated'),
            new OA\Response(response: 404, description: 'Manager not found'),
            new OA\Response(response: 422, description: 'Validation or OTP failed'),
        ]
    )]
    public function updateBasic(Request $request, $id)
    {
        if ($deny = $this->denyUnlessOwner($request)) {
            return $deny;
        }

        $owner   = $request->user();
        $manager = $this->findManager($owner, $id);
        if (!$manager) {
            return $this->notFound();
        }

        $validator = Validator::make($request->all(), [
            'name'          => 'sometimes|required|string|max:100',
            'gender'        => 'sometimes|required|in:male,female',
            'mobile_number' => ['sometimes', 'required', 'regex:/^[6-9]\d{9}$/', Rule::unique('partners', 'mobile_number')->ignore($manager->id)],
            'mobile_otp'    => 'required_with:mobile_number|nullable|digits:4',
            'salon_id'      => ['sometimes', 'required', 'integer', $this->ownerSalonRule($owner)],
            'profile_image' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:5120',
        ], $this->messages());

        if ($validator->fails()) {
            return response()->json(['status' => false, 'message' => 'Validation failed.', 'errors' => $validator->errors()], 422);
        }

        $changes = [];

        if ($request->filled('mobile_number')) {
            if ($request->mobile_number === $manager->mobile_number) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Validation failed.',
                    'errors'  => ['mobile_number' => ['New mobile number must be different from the old number.']],
                ], 422);
            }
            if (!$this->otpIsValid('mobile', $request->mobile_number, $request->mobile_otp)) {
                return response()->json([
                    'status'  => false,
                    'message' => 'OTP verification failed.',
                    'errors'  => ['mobile_otp' => ['Invalid or expired mobile OTP.']],
                ], 422);
            }
            $changes['mobile_number']      = $request->mobile_number;
            $changes['mobile_verified_at'] = now();
        }

        foreach (['name', 'gender'] as $field) {
            if ($request->filled($field)) {
                $changes[$field] = $request->input($field);
            }
        }
        if ($request->filled('salon_id')) {
            $changes['managed_salon_id'] = (int) $request->salon_id;
        }

        $oldImage = $manager->profile_image;
        if ($request->hasFile('profile_image')) {
            $changes['profile_image'] = $request->file('profile_image')->store("managers/{$owner->id}", 'public');
        }

        $manager->update($changes);

        if (isset($changes['profile_image']) && $oldImage) {
            Storage::disk('public')->delete($oldImage);
        }
        if (isset($changes['managed_salon_id'])) {
            $manager->tokens()->delete(); // branch changed: force a fresh login
        }

        if ($request->filled('mobile_number')) {
            OtpVerification::where('type', 'mobile')->where('identifier', $request->mobile_number)->delete();
        }

        return response()->json([
            'status'  => true,
            'message' => 'Manager details updated.',
            'data'    => $this->format($manager->fresh('managedSalon')),
        ]);
    }

    /* ------------------------------------------------------------------
     | Edit credentials (email, password)
     * ------------------------------------------------------------------ */

    #[OA\Post(
        path: '/api/partner/managers/{id}/credentials',
        operationId: 'partnerManagerUpdateCredentials',
        tags: ['Partner Managers'],
        summary: 'Edit login credentials. A new email needs email_otp. The manager is logged out after this.',
        security: [['bearerAuth' => []]],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'email', type: 'string', example: 'riley.new@gmail.com', description: 'Must differ from the current email'),
                new OA\Property(property: 'email_otp', type: 'string', example: '4031', description: 'Required when email is sent'),
                new OA\Property(property: 'password', type: 'string', example: 'Riley@54321', description: 'Must differ from the current password'),
            ]
        )),
        responses: [
            new OA\Response(response: 200, description: 'Updated'),
            new OA\Response(response: 404, description: 'Manager not found'),
            new OA\Response(response: 422, description: 'Validation or OTP failed'),
        ]
    )]
    public function updateCredentials(Request $request, $id)
    {
        if ($deny = $this->denyUnlessOwner($request)) {
            return $deny;
        }

        $manager = $this->findManager($request->user(), $id);
        if (!$manager) {
            return $this->notFound();
        }

        $validator = Validator::make($request->all(), [
            'email'     => ['required_without:password', 'nullable', 'email:rfc', 'max:191', Rule::unique('partners', 'email')->ignore($manager->id)],
            'email_otp' => 'required_with:email|nullable|digits:4',
            'password'  => array_merge(['required_without:email', 'nullable'], $this->passwordRules()),
        ], $this->messages());

        if ($validator->fails()) {
            return response()->json(['status' => false, 'message' => 'Validation failed.', 'errors' => $validator->errors()], 422);
        }

        $changes = [];

        if ($request->filled('email')) {
            if (strtolower($request->email) === strtolower($manager->email)) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Validation failed.',
                    'errors'  => ['email' => ['New email address must be different from the old email.']],
                ], 422);
            }
            if (!$this->otpIsValid('email', $request->email, $request->email_otp)) {
                return response()->json([
                    'status'  => false,
                    'message' => 'OTP verification failed.',
                    'errors'  => ['email_otp' => ['Invalid or expired email OTP.']],
                ], 422);
            }
            $changes['email']             = $request->email;
            $changes['email_verified_at'] = now();
        }

        if ($request->filled('password')) {
            if (Hash::check($request->password, $manager->password)) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Validation failed.',
                    'errors'  => ['password' => ['New password must be different from the old password.']],
                ], 422);
            }
            $changes['password'] = $request->password;
        }

        $manager->update($changes);
        $manager->tokens()->delete(); // credentials changed: manager must log in again

        if (isset($changes['email'])) {
            OtpVerification::where('type', 'email')->where('identifier', $changes['email'])->delete();
        }

        return response()->json([
            'status'  => true,
            'message' => 'Manager credentials updated.',
            'data'    => $this->format($manager->fresh('managedSalon')),
        ]);
    }

    /* ------------------------------------------------------------------
     | Deactivate / Reactivate / Delete
     * ------------------------------------------------------------------ */

    #[OA\Post(
        path: '/api/partner/managers/{id}/deactivate',
        operationId: 'partnerManagerDeactivate',
        tags: ['Partner Managers'],
        summary: 'Deactivate a manager (cannot log in, current sessions are logged out)',
        security: [['bearerAuth' => []]],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [
            new OA\Response(response: 200, description: 'Manager credential moved to inactive'),
            new OA\Response(response: 404, description: 'Manager not found'),
        ]
    )]
    public function deactivate(Request $request, $id)
    {
        return $this->setActive($request, $id, false);
    }

    #[OA\Post(
        path: '/api/partner/managers/{id}/reactivate',
        operationId: 'partnerManagerReactivate',
        tags: ['Partner Managers'],
        summary: 'Reactivate a manager',
        security: [['bearerAuth' => []]],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [
            new OA\Response(response: 200, description: 'Manager credential moved to active'),
            new OA\Response(response: 404, description: 'Manager not found'),
        ]
    )]
    public function reactivate(Request $request, $id)
    {
        return $this->setActive($request, $id, true);
    }

    private function setActive(Request $request, $id, bool $active)
    {
        if ($deny = $this->denyUnlessOwner($request)) {
            return $deny;
        }

        $manager = $this->findManager($request->user(), $id);
        if (!$manager) {
            return $this->notFound();
        }

        $manager->update(['is_active' => $active]);

        if (!$active) {
            $manager->tokens()->delete();
            $manager->update(['device_id' => null, 'device_token' => null]);
        }

        return response()->json([
            'status'  => true,
            'message' => $active ? 'Manager credential moved to active!' : 'Manager credential moved to inactive!',
            'data'    => $this->format($manager->fresh('managedSalon')),
        ]);
    }

    #[OA\Delete(
        path: '/api/partner/managers/{id}',
        operationId: 'partnerManagerDelete',
        tags: ['Partner Managers'],
        summary: 'Delete a manager',
        security: [['bearerAuth' => []]],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [
            new OA\Response(response: 200, description: 'Manager deleted'),
            new OA\Response(response: 404, description: 'Manager not found'),
        ]
    )]
    public function destroy(Request $request, $id)
    {
        if ($deny = $this->denyUnlessOwner($request)) {
            return $deny;
        }

        $manager = $this->findManager($request->user(), $id);
        if (!$manager) {
            return $this->notFound();
        }

        $manager->tokens()->delete();

        if ($manager->profile_image) {
            Storage::disk('public')->delete($manager->profile_image);
        }

        $manager->delete();

        return response()->json(['status' => true, 'message' => 'Manager deleted.']);
    }
}