<?php

namespace App\Http\Controllers\Api\Partner;

use App\Http\Controllers\Api\Partner\Concerns\ResolvesSalon;
use App\Http\Controllers\Controller;
use App\Models\Salon;
use App\Models\SalonStaff;
use App\Models\SalonStaffRole;
use App\Models\StaffInactiveReason;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use OpenApi\Attributes as OA;
use Illuminate\Validation\ValidationException;


class StaffController extends Controller
{
    use ResolvesSalon;

  #[OA\Get(
        path: '/api/partner/salons/{salon}/staff-roles',
        operationId: 'partnerStaffRoles',
        tags: ['Partner Staff'],
        summary: 'Staff roles for this salon: common roles + roles added by this salon (Others is always last)',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'salon', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Staff roles'),
            new OA\Response(response: 404, description: 'Salon not found'),
        ]
    )]
    public function roles(Request $request, int $salon)
    {
        $salon = $this->ownedSalon($request, $salon);

        $roles = SalonStaffRole::where('is_active', true)
            ->where(function ($q) use ($salon) {
                $q->whereNull('salon_id')            // common roles
                  ->orWhere('salon_id', $salon->id); // this salon's own roles
            })
            ->orderByRaw("CASE WHEN name = 'Others' THEN 1 ELSE 0 END") // Others last
            ->orderByRaw('salon_id IS NULL DESC')                      // common first, then this salon's
            ->orderBy('id')
            ->get()
            ->unique(fn ($r) => mb_strtolower($r->name)) // hides old per-salon copies of the defaults
            ->map(fn ($r) => [
                'id'     => $r->id,
                'label'     => $r->name,
                'is_custom' => $r->salon_id !== null && mb_strtolower($r->name) !== 'others',
                'is_other'  => mb_strtolower($r->name) === 'others',
            ])
            ->values();

        return response()->json([
            'status' => true,
            'data'   => ['roles' => $roles],
        ]);
    }

    #[OA\Get(
        path: '/api/partner/salons/{salon}/staff',
        operationId: 'partnerStaffList',
        tags: ['Partner Staff'],
        summary: 'Staff list (search, Active / Inactive filter)',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'salon', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'search', in: 'query', description: 'Name or role', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'status', in: 'query', schema: new OA\Schema(type: 'string', enum: ['all', 'active', 'inactive'])),
            new OA\Parameter(name: 'per_page', in: 'query', schema: new OA\Schema(type: 'integer', example: 20)),
        ],
        responses: [new OA\Response(response: 200, description: 'Paginated staff'), new OA\Response(response: 404, description: 'Salon not found')]
    )]
    public function index(Request $request, int $salon)
    {
        $salon = $this->ownedSalon($request, $salon);

        $request->validate([
            'search'   => 'nullable|string|max:100',
            'status'   => 'nullable|in:all,active,inactive',
            'per_page' => 'nullable|integer|min:1|max:50',
        ]);

        $like = '%' . addcslashes((string) $request->search, '%_\\') . '%';

        $staff = $salon->staff()
            ->when($request->filled('search'), fn ($q) => $q->where(fn ($w) => $w->where('name', 'like', $like)->orWhere('role', 'like', $like)))
            ->when($request->status === 'active', fn ($q) => $q->where('is_active', true))
            ->when($request->status === 'inactive', fn ($q) => $q->where('is_active', false))
            ->orderBy('name')
            ->paginate($request->integer('per_page', 20));

        return response()->json([
            'status' => true,
            'data'   => $staff->getCollection()->map->toApiArray()->all(),
            'meta'   => [
                'current_page' => $staff->currentPage(),
                'last_page'    => $staff->lastPage(),
                'total'        => $staff->total(),
            ],
        ]);
    }

    #[OA\Get(
        path: '/api/partner/salons/{salon}/staff/{staff}',
        operationId: 'partnerStaffShow',
        tags: ['Partner Staff'],
        summary: 'Staff details (basic info, working hours, assigned services)',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'salon', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'staff', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [new OA\Response(response: 200, description: 'Staff'), new OA\Response(response: 404, description: 'Not found')]
    )]
    public function show(Request $request, int $salon, int $staff)
    {
        $staff = $this->ownedSalon($request, $salon)->staff()
            ->with(['services.category', 'workingHours'])
            ->findOrFail($staff);

        return response()->json(['status' => true, 'data' => $staff->toApiArray(true)]);
    }
    #[OA\Post(
        path: '/api/partner/salons/{salon}/staff',
        operationId: 'partnerStaffCreate',
        tags: ['Partner Staff'],
        summary: 'Create staff (all 4 steps in one call)',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'salon', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType(
                mediaType: 'multipart/form-data',
                schema: new OA\Schema(
                    required: ['name', 'role', 'gender', 'service_ids', 'working_hours'],
                    properties: [
                        new OA\Property(property: 'name', type: 'string', example: 'Jasmine Rose'),
                        new OA\Property(
                            property: 'role',
                            type: 'integer',
                            description: 'Role ID from GET staff-roles (common role, this salon\'s own role, or the Others role)',
                            example: 2
                        ),
                        new OA\Property(
                            property: 'other_role',
                            type: 'string',
                            nullable: true,
                            description: 'Required only when the selected role is Others. It is saved as a new role for THIS salon only and shows up in GET staff-roles next time.',
                            example: 'Senior Colorist'
                        ),
                        new OA\Property(property: 'gender', type: 'string', enum: ['men', 'women'], example: 'women'),
                        new OA\Property(property: 'phone', type: 'string', nullable: true, example: '9988776655'),
                        new OA\Property(property: 'email', type: 'string', nullable: true, example: 'jasmine@gmail.com'),
                        new OA\Property(property: 'photo', type: 'string', format: 'binary'),
                        new OA\Property(
                            property: 'service_ids',
                            type: 'string',
                            description: 'JSON string. Real app sends service_ids[]=1&service_ids[]=2',
                            example: '[1,2,3]'
                        ),
                        new OA\Property(
                            property: 'working_hours',
                            type: 'string',
                            description: 'JSON string containing 7 days. Must fit inside salon timings.',
                            example: '[{"day":"monday","is_open":1,"opening_time":"09:00","closing_time":"22:00"},{"day":"tuesday","is_open":1,"opening_time":"09:00","closing_time":"22:00"},{"day":"wednesday","is_open":1,"opening_time":"09:00","closing_time":"22:00"},{"day":"thursday","is_open":1,"opening_time":"09:00","closing_time":"22:00"},{"day":"friday","is_open":1,"opening_time":"09:00","closing_time":"22:00"},{"day":"saturday","is_open":0},{"day":"sunday","is_open":0}]'
                        ),
                    ]
                )
            )
        ),
        responses: [
            new OA\Response(response: 201, description: 'Staff added'),
            new OA\Response(response: 404, description: 'Salon not found'),
            new OA\Response(response: 422, description: 'Validation error / role or timing mismatch'),
        ]
    )]
    public function store(Request $request, int $salon)
    {
        $salon = $this->ownedSalon($request, $salon);

        // Validate request, services and working hours
        $data = $this->validated($request, $salon);

        // The role must be a common role or one of this salon's own roles
        $selectedRole = SalonStaffRole::where('id', $data['role'])
            ->where('is_active', true)
            ->where(function ($q) use ($salon) {
                $q->whereNull('salon_id')->orWhere('salon_id', $salon->id);
            })
            ->first();

        if (!$selectedRole) {
            throw ValidationException::withMessages([
                'role' => ['Invalid or inactive staff role.'],
            ]);
        }

        // "Others": the typed role becomes a new role of this salon
        $isOthers   = mb_strtolower($selectedRole->name) === 'others';
        $customName = null;

        if ($isOthers) {
            $customName = trim(preg_replace('/\s+/', ' ', $data['other_role'] ?? ''));

            if ($customName === '') {
                throw ValidationException::withMessages([
                    'other_role' => ['Please enter the other staff role.'],
                ]);
            }

            if (mb_strlen($customName) > 100) {
                throw ValidationException::withMessages([
                    'other_role' => ['Other role must not exceed 100 characters.'],
                ]);
            }

            if (mb_strtolower($customName) === 'others') {
                throw ValidationException::withMessages([
                    'other_role' => ['Please enter a specific role name.'],
                ]);
            }
        } elseif (!empty($data['other_role'])) {
            throw ValidationException::withMessages([
                'other_role' => ['Other role is only allowed when role is Others.'],
            ]);
        }

        $stored = null;

        try {
            $staff = DB::transaction(function () use ($request, $salon, $data, $selectedRole, $isOthers, $customName, &$stored) {

                // Custom role is created inside the transaction, so it is rolled back if the staff fails
                $role = $isOthers
                    ? $this->findOrCreateSalonRole($salon, $customName)
                    : $selectedRole;

                $attrs = [
                    'name'       => trim($data['name']),
                    'role_id'    => $role->id,
                    'other_role' => '', // the role name now lives in salon_staff_roles
                    'gender'     => $data['gender'],
                    'phone'      => $data['phone'] ?? '',
                    'email'      => $data['email'] ?? '',
                    'is_active'  => true,
                ];

                // Upload staff photo
                if ($request->hasFile('photo')) {
                    $stored = $request->file('photo')->store("salons/{$salon->id}/staff", 'public');

                    if (!$stored) {
                        throw new \RuntimeException('Staff photo upload failed.');
                    }

                    $attrs['photo'] = $stored;
                }

                // Create staff
                $staff = $salon->staff()->create($attrs);

                // Assign services
                $staff->services()->sync($data['service_ids']);

                // Save staff working hours
                $staff->workingHours()->createMany($this->hoursRows($data['working_hours']));

                return $staff;
            });
        } catch (\Throwable $e) {
            // Remove uploaded photo if database transaction fails
            if ($stored) {
                Storage::disk('public')->delete($stored);
            }

            throw $e;
        }

        return response()->json([
            'status'  => true,
            'message' => 'Staff added successfully',
            'data'    => $staff->load(['staffRole', 'services.category', 'workingHours'])->toApiArray(true),
        ], 201);
    }

    /**
     * Reuses a common role or this salon's role with the same name (case-insensitive),
     * otherwise creates a role for THIS salon only.
     * Use the same method in update() when the staff's role is changed to Others.
     */
    private function findOrCreateSalonRole(Salon $salon, string $name): SalonStaffRole
    {
        $existing = SalonStaffRole::where(function ($q) use ($salon) {
                $q->whereNull('salon_id')->orWhere('salon_id', $salon->id);
            })
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
            ->orderByRaw('salon_id IS NULL DESC')
            ->first();

        if ($existing) {
            if (!$existing->is_active && $existing->salon_id === $salon->id) {
                $existing->update(['is_active' => true]);
            }

            return $existing;
        }

        return SalonStaffRole::create([
            'salon_id'  => $salon->id,
            'name'      => $name,
            'is_active' => true,
        ]);
    }
     #[OA\Post(
        path: '/api/partner/salons/{salon}/staff/{staff}',
        operationId: 'partnerStaffUpdate',
        tags: ['Partner Staff'],
        summary: 'Edit staff (send only the fields that changed; services and working hours are replaced when sent)',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(
                name: 'salon',
                in: 'path',
                required: true,
                schema: new OA\Schema(type: 'integer')
            ),
            new OA\Parameter(
                name: 'staff',
                in: 'path',
                required: true,
                schema: new OA\Schema(type: 'integer')
            ),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType(
                mediaType: 'multipart/form-data',
                schema: new OA\Schema(
                    properties: [
                        new OA\Property(property: 'name', type: 'string', example: 'Jasmine Rose'),
                        new OA\Property(
                            property: 'role',
                            type: 'integer',
                            description: 'Salon staff role ID from salon_staff_roles',
                            example: 2
                        ),
                        new OA\Property(
                            property: 'other_role',
                            type: 'string',
                            nullable: true,
                            description: 'Required only when selected role is Others',
                            example: 'Senior Colorist'
                        ),
                        new OA\Property(
                            property: 'gender',
                            type: 'string',
                            enum: ['men', 'women']
                        ),
                        new OA\Property(property: 'phone', type: 'string', nullable: true),
                        new OA\Property(property: 'email', type: 'string', nullable: true),
                        new OA\Property(property: 'photo', type: 'string', format: 'binary'),
                        new OA\Property(
                            property: 'service_ids',
                            type: 'string',
                            description: 'JSON array of service IDs'
                        ),
                        new OA\Property(
                            property: 'working_hours',
                            type: 'string',
                            description: 'JSON array containing 7 days'
                        ),
                    ]
                )
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Changes saved'),
            new OA\Response(response: 404, description: 'Staff or salon not found'),
            new OA\Response(response: 422, description: 'Validation error')
        ]
    )]
    public function update(Request $request, int $salon, int $staff)
    {
        $salon = $this->ownedSalon($request, $salon);

        $staff = $salon->staff()->findOrFail($staff);

        $data = $this->validated($request, $salon, $staff->id);

        $oldPhoto = $staff->photo;
        $newPhoto = null;

        // Preserve existing role if role is not submitted
        $selectedRole = null;

        if (array_key_exists('role', $data)) {

            $selectedRole = SalonStaffRole::where('id', $data['role'])
                ->where('salon_id', $salon->id)
                ->where('is_active', true)
                ->first();

            if (!$selectedRole) {
                throw ValidationException::withMessages([
                    'role' => ['Invalid or inactive staff role.'],
                ]);
            }
        }

        // Handle Others role
        $otherRole = null;

        if ($selectedRole) {

            if ($selectedRole->name === 'Others') {

                // If role is Others, require other_role
                $otherRole = trim($data['other_role'] ?? '');

                if ($otherRole === '') {
                    throw ValidationException::withMessages([
                        'other_role' => ['Please enter the other staff role.'],
                    ]);
                }

            } elseif (!empty($data['other_role'])) {

                throw ValidationException::withMessages([
                    'other_role' => ['Other role is only allowed when role is Others.'],
                ]);
            }
        }

        try {

            DB::transaction(function () use (
                $request,
                $salon,
                $staff,
                $data,
                $selectedRole,
                $otherRole,
                &$newPhoto
            ) {

                // Basic fields
                $attrs = Arr::only($data, [
                    'name',
                    'gender',
                    'phone',
                    'email',
                ]);

                // Update role only when submitted
                if ($selectedRole) {
                    $attrs['role_id'] = $selectedRole->id;
                    $attrs['other_role'] = $otherRole;
                }

                // Photo upload
                if ($request->hasFile('photo')) {

                    $newPhoto = $request->file('photo')->store(
                        "salons/{$salon->id}/staff",
                        'public'
                    );

                    if (!$newPhoto) {
                        throw new \RuntimeException('Staff photo upload failed.');
                    }

                    $attrs['photo'] = $newPhoto;
                }

                // Update staff
                $staff->update($attrs);

                // Replace services when sent
                if (array_key_exists('service_ids', $data)) {
                    $staff->services()->sync($data['service_ids']);
                }

                // Replace working hours when sent
                if (array_key_exists('working_hours', $data)) {

                    $staff->workingHours()->delete();

                    $staff->workingHours()->createMany(
                        $this->hoursRows($data['working_hours'])
                    );
                }
            });

        } catch (\Throwable $e) {

            // Delete newly uploaded photo if transaction fails
            if ($newPhoto) {
                Storage::disk('public')->delete($newPhoto);
            }

            throw $e;
        }

        // Delete old photo after successful database update
        if ($oldPhoto && $newPhoto && $oldPhoto !== $newPhoto) {
            Storage::disk('public')->delete($oldPhoto);
        }

        return response()->json([
            'status'  => true,
            'message' => 'Changes saved',
            'data'    => $staff->fresh([
                'staffRole',
                'services.category',
                'workingHours'
            ])->toApiArray(true),
        ]);
    }

    #[OA\Patch(
        path: '/api/partner/salons/{salon}/staff/{staff}/status',
        operationId: 'partnerStaffStatus',
        tags: ['Partner Staff'],
        summary: 'Activate / Deactivate staff with reason and leave dates',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(
                name: 'salon',
                in: 'path',
                required: true,
                schema: new OA\Schema(type: 'integer')
            ),
            new OA\Parameter(
                name: 'staff',
                in: 'path',
                required: true,
                schema: new OA\Schema(type: 'integer')
            ),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['is_active'],
                properties: [
                    new OA\Property(
                        property: 'is_active',
                        type: 'integer',
                        enum: [0, 1],
                        description: '1 = Active, 0 = Inactive',
                        example: 0
                    ),
                    new OA\Property(
                        property: 'reason_id',
                        type: 'integer',
                        description: 'Required when inactive. ID from staff_inactive_reasons',
                        example: 7
                    ),
                    new OA\Property(
                        property: 'other_reason',
                        type: 'string',
                        nullable: true,
                        description: 'Required only when selected reason is Other',
                        example: 'Staff relocating to another city'
                    ),
                    new OA\Property(
                        property: 'leave_start_date',
                        type: 'string',
                        format: 'date',
                        description: 'Required when reason requires dates (Y-m-d)',
                        example: '2026-12-01'
                    ),
                    new OA\Property(
                        property: 'leave_end_date',
                        type: 'string',
                        format: 'date',
                        description: 'Required when reason requires dates (Y-m-d)',
                        example: '2026-12-05'
                    ),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Updated'),
            new OA\Response(response: 404, description: 'Salon or staff not found'),
            new OA\Response(response: 409, description: 'Staff has upcoming bookings'),
            new OA\Response(response: 422, description: 'Validation error'),
        ]
    )]

   
    public function status(Request $request, int $salon, int $staff)
    {
        $salon = $this->ownedSalon($request, $salon);

        $staff = $salon->staff()->findOrFail($staff);

        // Validate active status: 1 = Active, 0 = Inactive
        $request->validate([
            'is_active' => 'required|integer|in:0,1',
        ]);

        /* =====================================================
        | ACTIVE
        ===================================================== */

        if ((int) $request->is_active === 1) {

            DB::transaction(function () use ($staff) {

                $today = today()->toDateString();

                // Expired leaves: keep as completed history
                $staff->leaves()
                    ->where('status', 'active')
                    ->whereNotNull('end_date')
                    ->whereDate('end_date', '<', $today)
                    ->update([
                        'status' => 'completed',
                    ]);

                // Future / currently running leaves: cancel, don't delete
                // Also cancel active non-date reasons (NULL end_date)
                $staff->leaves()
                    ->where('status', 'active')
                    ->where(function ($query) use ($today) {
                        $query->whereNull('end_date')
                            ->orWhereDate('end_date', '>=', $today);
                    })
                    ->update([
                        'status' => 'cancelled',
                    ]);

                // Activate staff
                $staff->update([
                    'is_active' => true,
                    'inactive_reason_id' => null,
                ]);
            });

            return response()->json([
                'status'  => true,
                'message' => 'Staff marked as active',
                'data'    => $staff->fresh()
                    ->load([
                        'staffRole',
                        'inactiveReason',
                        'latestLeave.reason',
                        'services.category',
                        'workingHours',
                    ])
                    ->toApiArray(true),
            ]);
        }

        /* =====================================================
        | INACTIVE
        ===================================================== */

        // Check whether selected reason requires dates
        $needsDates = fn () => StaffInactiveReason::whereKey(
            $request->input('reason_id')
        )
            ->where('is_active', true)
            ->where('requires_dates', true)
            ->exists();

        // Validate inactive request
        $data = $request->validate([

            'reason_id' => [
                'required',
                'integer',
                Rule::exists('staff_inactive_reasons', 'id')
                    ->where('is_active', true),
            ],

            'other_reason' => [
                'nullable',
                'string',
                'max:255',
            ],

            'leave_start_date' => [
                Rule::requiredIf($needsDates),
                'nullable',
                'date_format:Y-m-d',
                'after_or_equal:today',
            ],

            'leave_end_date' => [
                Rule::requiredIf($needsDates),
                'nullable',
                'date_format:Y-m-d',
                'after_or_equal:leave_start_date',
            ],

        ], [

            'reason_id.required' => 'Please select a reason.',
            'reason_id.exists' => 'Invalid inactive reason.',

            'leave_start_date.required' => 'Select the leave start date.',
            'leave_end_date.required' => 'Select the leave end date.',

            'leave_end_date.after_or_equal' =>
                'Leave end date must be on or after the start date.',

        ]);

        // Get selected reason
        $reason = StaffInactiveReason::whereKey($data['reason_id'])
            ->where('is_active', true)
            ->firstOrFail();

        $isLeave = (bool) $reason->requires_dates;

        // Other reason handling
        $otherReason = null;

        if (strtolower(trim($reason->name)) === 'other') {

            $otherReason = trim($data['other_reason'] ?? '');

            if ($otherReason === '') {
                throw ValidationException::withMessages([
                    'other_reason' => ['Please enter the reason.'],
                ]);
            }

        } elseif (!empty($data['other_reason'])) {

            throw ValidationException::withMessages([
                'other_reason' => [
                    'Other reason is only allowed when reason is Other.'
                ],
            ]);
        }

        // Leave dates
        $start = $isLeave ? $data['leave_start_date'] : null;
        $end   = $isLeave ? $data['leave_end_date'] : null;

        /* =====================================================
        | UPCOMING BOOKINGS CHECK
        ===================================================== */

        if ($staff->hasUpcomingBookings($start, $end)) {

            return response()->json([
                'status'  => false,
                'code'    => 'HAS_UPCOMING_BOOKINGS',
                'message' => "Can't mark this staff as inactive. They have upcoming bookings. Complete or reassign them first.",
            ], 409);
        }

        /* =====================================================
        | DUPLICATE LEAVE CHECK
        ===================================================== */

        if ($isLeave) {

            $existingLeave = $staff->leaves()
                ->where('status', 'active')
                ->whereNotNull('start_date')
                ->whereNotNull('end_date')
                ->whereDate('start_date', '<=', $end)
                ->whereDate('end_date', '>=', $start)
                ->exists();

            if ($existingLeave) {

                throw ValidationException::withMessages([
                    'leave_start_date' =>
                        'A leave already exists for these dates.',
                ]);
            }
        }

        /* =====================================================
        | SAVE INACTIVE + LEAVE HISTORY
        ===================================================== */

        DB::transaction(function () use (
            $staff,
            $reason,
            $isLeave,
            $start,
            $end,
            $otherReason
        ) {

            $today = today()->toDateString();

            // Mark previous expired leaves as completed
            $staff->leaves()
                ->where('status', 'active')
                ->whereNotNull('end_date')
                ->whereDate('end_date', '<', $today)
                ->update([
                    'status' => 'completed',
                ]);

            // Cancel previous active records without deleting history
            $staff->leaves()
                ->where('status', 'active')
                ->update([
                    'status' => 'cancelled',
                ]);

            // Update staff status
            $staff->update([
                'is_active' => false,
                'inactive_reason_id' => $reason->id,
            ]);

            // Save every inactive reason in salon_staff_leaves
            $staff->leaves()->create([

                'reason_id'   => $reason->id,

                'other_reason' => $otherReason,

                'start_date'  => $start,

                'end_date'    => $end,

                'status'      => 'active',

            ]);
        });

        /* =====================================================
        | RESPONSE
        ===================================================== */

        return response()->json([
            'status'  => true,
            'message' => 'Staff marked as inactive',
            'data'    => $staff->fresh()
                ->load([
                    'staffRole',
                    'inactiveReason',
                    'latestLeave.reason',
                    'services.category',
                    'workingHours',
                ])
                ->toApiArray(true),
        ]);
    }


    #[OA\Delete(
        path: '/api/partner/salons/{salon}/staff/{staff}',
        operationId: 'partnerStaffDelete',
        tags: ['Partner Staff'],
        summary: 'Delete staff permanently',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'salon', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'staff', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [new OA\Response(response: 200, description: 'Deleted'), new OA\Response(response: 409, description: 'Has upcoming bookings')]
    )]
    public function destroy(Request $request, int $salon, int $staff)
    {
        $staff = $this->ownedSalon($request, $salon)->staff()->findOrFail($staff);

        if ($staff->hasUpcomingBookings()) {
            return response()->json([
                'status'  => false,
                'code'    => 'HAS_UPCOMING_BOOKINGS',
                'message' => "Can't delete this staff member. They have upcoming bookings.",
            ], 409);
        }

        $photo = $staff->photo;
        $staff->delete();

        if ($photo) {
            Storage::disk('public')->delete($photo);
        }

        return response()->json(['status' => true, 'message' => 'Staff deleted']);
    }

    /* ------------------------------------------------------------------
     | Helpers
     * ------------------------------------------------------------------ */

    /** Swagger sends JSON strings, the real app sends arrays: accept both. */
    private function normalize(Request $request): array
    {
        $data = $request->all();

        if ($request->has('service_ids')) {
            $ids = $this->decodeList($request->input('service_ids'));
            if ($ids !== null) {
                $data['service_ids'] = array_values(array_filter($ids, 'is_numeric'));
            }
        }

        if ($request->has('working_hours')) {
            $wh = $this->decodeList($request->input('working_hours'));
            if ($wh !== null) {
                if (isset($wh['day'])) {
                    $wh = [$wh];
                }
                $wh = array_map(fn ($row) => is_string($row) ? json_decode($row, true) : $row, $wh);
                $data['working_hours'] = array_values($wh);
            }
        }

        return $data;
    }

    /** Accepts array, "[4]", "\"[4]\"", "4", "1,2,3" or a JSON object. Returns null if it can't be read. */
private function decodeList($value): ?array
{
    if (is_array($value)) {
        return $value;
    }

    if (!is_string($value)) {
        return null;
    }

    $value = trim($value);
    if ($value === '') {
        return null;
    }

    $decoded = json_decode($value, true);

    // double-encoded: "\"[4]\"" decodes to the string "[4]"
    if (is_string($decoded)) {
        $decoded = json_decode($decoded, true);
    }

    if (is_array($decoded)) {
        return $decoded;
    }

    if (is_int($decoded) || is_float($decoded)) {   // "4"
        return [$decoded];
    }

    if (preg_match('/^\d+(\s*,\s*\d+)*$/', $value)) { // "1,2,3"
        return array_map('intval', explode(',', $value));
    }

    return null;
}

    private function validated(Request $request, Salon $salon, ?int $ignoreId = null): array
    {
        $update   = $ignoreId !== null;
        $required = $update ? 'sometimes' : 'required';
        $input = $this->normalize($request);
        $validator = Validator::make($input, [
            'name'        => [$required, 'string', 'max:100'],
          'role' => [
                    'required',
                    'integer',
                    Rule::exists('salon_staff_roles', 'id')
                        ->where('is_active', true)
                        ->where(function ($q) use ($salon) {
                            $q->whereNull('salon_id')->orWhere('salon_id', $salon->id);
                        }),
                ],

            'other_role' => [
                'nullable',
                'string',
                'max:60',
            ],
            'gender'      => [$required, Rule::in(['men', 'women'])],
            'phone'       => ['nullable', 'regex:/^[6-9]\d{9}$/',
                Rule::unique('salon_staff', 'phone')->where('salon_id', $salon->id)->ignore($ignoreId)],
            'email'       => 'nullable|email:rfc|max:150',
            'photo'       => 'nullable|image|mimes:jpg,jpeg,png,webp|max:5120',

            'service_ids'   => [$required, 'array', 'min:1'],
            'service_ids.*' => ['integer', 'distinct',
                Rule::exists('salon_services', 'id')->where('salon_id', $salon->id)],

            'working_hours'                => [$required, 'array', 'size:7'],
            'working_hours.*.day'          => 'required|distinct|in:' . implode(',', SalonStaff::DAYS),
            'working_hours.*.is_open'      => 'required|in:0,1',
            'working_hours.*.opening_time' => 'required_if:working_hours.*.is_open,1|nullable|date_format:H:i',
            'working_hours.*.closing_time' => 'required_if:working_hours.*.is_open,1|nullable|date_format:H:i|after:working_hours.*.opening_time',
        ], [
            'phone.regex'                       => 'Enter a valid 10-digit contact number.',
            'phone.unique'                      => 'This contact number is already used by another staff member.',
            'other_role.required_if'            => 'Enter the role name.',
            'service_ids.required'              => 'Assign at least one service.',
            'service_ids.min'                   => 'Assign at least one service.',
            'service_ids.*.exists'              => 'One of the selected services does not belong to this salon.',
            'working_hours.size'                => 'Working hours must be provided for all 7 days.',
            'working_hours.*.closing_time.after'=> 'Closing time must be after opening time.',
        ]);

        // Staff timing must fit inside the salon timing
        $validator->after(function ($v) use ($salon, $input) {
            if ($v->errors()->isNotEmpty() || empty($input['working_hours'])) {
                return;
            }

            $shop = $salon->workingHours->keyBy('day');

            foreach ($input['working_hours'] as $i => $row) {
                if ((int) $row['is_open'] !== 1) {
                    continue;
                }

                $s = $shop->get(strtolower($row['day']));

                if (!$s || !$s->is_open
                    || $row['opening_time'] < substr($s->opening_time, 0, 5)
                    || $row['closing_time'] > substr($s->closing_time, 0, 5)) {
                    $v->errors()->add("working_hours.$i.opening_time", 'Time not matched to shop timing!');
                }
            }
        });

        return $validator->validate();
    }

    private function roleName(array $data): string
    {
        return $data['role'] === 'Others' ? trim($data['other_role']) : $data['role'];
    }

    private function hoursRows(array $rows): array
    {
        return array_map(function ($r) {
            $open = (int) $r['is_open'] === 1;

            return [
                'day'          => strtolower($r['day']),
                'is_open'      => $open,
                'opening_time' => $open ? $r['opening_time'] : "",
                'closing_time' => $open ? $r['closing_time'] : "",
            ];
        }, $rows);
    }
}