<?php

namespace App\Http\Controllers\Api\Customer;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\Customer;
use App\Models\Salon;
use App\Models\SalonReport;
use App\Models\SalonService;
use App\Models\SalonStaff;
use App\Services\BookingService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use OpenApi\Attributes as OA;

class BookingController extends Controller
{
    public function __construct(private BookingService $bookings)
    {
    }

    #[OA\Get(
        path: '/api/customer/salons',
        operationId: 'customerSalons',
        tags: ['Customer Booking'],
        summary: 'Browse salons',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'search', in: 'query', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'city', in: 'query', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'business_type', in: 'query', schema: new OA\Schema(type: 'string', enum: ['unisex', 'men', 'women'])),
            new OA\Parameter(name: 'per_page', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 50)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Salon results'),
            new OA\Response(response: 401, description: 'Unauthenticated or non-customer token'),
        ]
    )]
    public function salons(Request $request)
    {
        $request->validate([
            'search' => 'nullable|string|max:100',
            'city' => 'nullable|string|max:100',
            'business_type' => 'nullable|in:unisex,men,women',
            'per_page' => 'nullable|integer|between:1,50',
        ]);

        $page = Salon::query()
            // ->where('status', 1)
            ->when($request->filled('search'), function ($query) use ($request) {
                $term = '%' . trim($request->search) . '%';
                $query->where(fn ($q) => $q->where('business_name', 'like', $term)
                    ->orWhere('locality', 'like', $term)
                    ->orWhere('city', 'like', $term));
            })
            ->when($request->filled('city'), fn ($q) => $q->where('city', 'like', '%' . trim($request->city) . '%'))
            ->when($request->filled('business_type'), fn ($q) => $q->where('business_type', $request->business_type))
            ->with('coverImages')
            ->orderBy('business_name')
            ->paginate($request->integer('per_page', 20));

        return response()->json([
            'status' => true,
            'data' => $page->getCollection()->map(fn (Salon $salon) => $this->salonArray($salon))->values(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    #[OA\Get(
        path: '/api/customer/search',
        operationId: 'customerSearchServices',
        tags: ['Customer Booking'],
        summary: 'Search customer services and categories',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'search', in: 'query', description: 'Matches service, category, salon name, or location', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'city', in: 'query', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'business_type', in: 'query', schema: new OA\Schema(type: 'string', enum: ['unisex', 'men', 'women'])),
            new OA\Parameter(name: 'sort_by', in: 'query', description: 'nearest_first requires latitude and longitude; top_rated sorts by saved customer ratings', schema: new OA\Schema(type: 'string', enum: ['nearest_first', 'top_rated'])),
            new OA\Parameter(name: 'latitude', in: 'query', schema: new OA\Schema(type: 'number', format: 'float')),
            new OA\Parameter(name: 'longitude', in: 'query', schema: new OA\Schema(type: 'number', format: 'float')),
            new OA\Parameter(name: 'min_rating', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 5)),
            new OA\Parameter(name: 'for_whom', in: 'query', description: 'Comma separated: women,kids,men', schema: new OA\Schema(type: 'string', example: 'women,kids')),
            new OA\Parameter(name: 'min_price', in: 'query', schema: new OA\Schema(type: 'number', minimum: 0)),
            new OA\Parameter(name: 'max_price', in: 'query', schema: new OA\Schema(type: 'number', minimum: 0)),
            new OA\Parameter(name: 'open_now', in: 'query', schema: new OA\Schema(type: 'boolean')),
            new OA\Parameter(name: 'per_page', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 50)),
        ],
        responses: [new OA\Response(response: 200, description: 'Matching categories and services')]
    )]
    public function search(Request $request)
    {
        $request->validate([
            'search' => 'nullable|string|max:100',
            'city' => 'nullable|string|max:100',
            'business_type' => 'nullable|in:unisex,men,women',
            'sort_by' => 'nullable|in:nearest_first,top_rated',
            'latitude' => 'nullable|required_if:sort_by,nearest_first|numeric|between:-90,90',
            'longitude' => 'nullable|required_if:sort_by,nearest_first|numeric|between:-180,180',
            'min_rating' => 'nullable|integer|between:1,5',
            'for_whom' => 'nullable|string|max:100',
            'min_price' => 'nullable|numeric|min:0',
            'max_price' => 'nullable|numeric|min:0|gte:min_price',
            'open_now' => 'nullable|boolean',
            'per_page' => 'nullable|integer|between:1,50',
        ]);

        $term = trim((string) $request->input('search', ''));
        $like = '%' . $term . '%';
        $forWhom = $request->has('for_whom')
            ? $request->input('for_whom', [])
            : ($request->user()->looking_for ?? []);
        if (is_string($forWhom)) {
            $forWhom = array_filter(array_map('trim', explode(',', $forWhom)));
        }
        $forWhom = array_values(array_unique((array) $forWhom));
        if (array_diff($forWhom, ['women', 'kids', 'men', 'everyone'])) {
            throw ValidationException::withMessages(['for_whom' => ['Use women, kids, men, or everyone.']]);
        }
        if (in_array('everyone', $forWhom, true)) {
            $forWhom = [];
        }
        $sortBy = $request->input('sort_by', 'nearest_first');
        $latitude = $request->input('latitude');
        $longitude = $request->input('longitude');
        $today = strtolower(now()->format('l'));
        $currentTime = now()->format('H:i:s');

        $page = SalonService::query()
            ->with(['category', 'salon.coverImages'])
            ->where('is_active', true)
            ->select('salon_services.*')
            ->selectRaw('(SELECT AVG(bi.rating) FROM booking_items bi INNER JOIN bookings b ON b.id = bi.booking_id WHERE b.salon_id = salon_services.salon_id AND bi.rating IS NOT NULL) AS salon_rating')
            ->when($term !== '', fn ($query) => $query->where(function ($query) use ($like) {
                $query->where('name', 'like', $like)
                    ->orWhereHas('category', fn ($category) => $category->where('name', 'like', $like))
                    ->orWhereHas('salon', fn ($salon) => $salon->where('business_name', 'like', $like)
                        ->orWhere('locality', 'like', $like)
                        ->orWhere('city', 'like', $like));
            }))
            ->whereHas('salon', function ($query) use ($request) {
                $query->when($request->filled('city'), fn ($q) => $q->where('city', 'like', '%' . trim($request->city) . '%'))
                    ->when($request->filled('business_type'), fn ($q) => $q->where('business_type', $request->business_type));
            })
            ->when($forWhom, fn ($query) => $query->whereIn('for_whom', array_unique([...$forWhom, 'everyone'])))
            ->when($request->filled('min_price'), fn ($query) => $query->where('price', '>=', $request->input('min_price')))
            ->when($request->filled('max_price'), fn ($query) => $query->where('price', '<=', $request->input('max_price')))
            ->when($request->filled('min_rating'), fn ($query) => $query->havingRaw('salon_rating >= ?', [(int) $request->input('min_rating')]))
            ->when($request->boolean('open_now'), fn ($query) => $query->whereHas('salon.workingHours', fn ($hours) => $hours
                ->where('day', $today)->where('is_open', true)
                ->where('opening_time', '<=', $currentTime)->where('closing_time', '>=', $currentTime)))
            ->when($sortBy === 'top_rated', fn ($query) => $query->orderByRaw('salon_rating IS NULL')->orderByDesc('salon_rating'))
            ->when($sortBy === 'nearest_first' && is_numeric($latitude) && is_numeric($longitude), function ($query) use ($latitude, $longitude) {
                $query->selectRaw('(6371 * ACOS(LEAST(1, COS(RADIANS(?)) * COS(RADIANS((SELECT s.latitude FROM salons s WHERE s.id = salon_services.salon_id))) * COS(RADIANS((SELECT s.longitude FROM salons s WHERE s.id = salon_services.salon_id)) - RADIANS(?)) + SIN(RADIANS(?)) * SIN(RADIANS((SELECT s.latitude FROM salons s WHERE s.id = salon_services.salon_id)))))) AS distance_km', [$latitude, $longitude, $latitude])
                    ->orderBy('distance_km');
            })
            ->orderBy('name')
            ->paginate($request->integer('per_page', 20));

        $services = $page->getCollection();

        return response()->json([
            'status' => true,
            'data' => [
                'categories' => $services->pluck('category')->filter()->unique('id')
                    ->map(fn ($category) => ['id' => $category->id, 'name' => $category->name])->values(),
                'services' => $services->map(fn (SalonService $service) => [
                    'id' => $service->id,
                    'name' => $service->name,
                    'category_id' => $service->salon_category_id,
                    'category' => $service->category?->name,
                    'for_whom' => $service->for_whom,
                    'duration_minutes' => (int) $service->duration_minutes,
                    'price' => (float) $service->price,
                    'salon_rating' => $service->salon_rating === null ? null : round((float) $service->salon_rating, 1),
                    'distance_km' => isset($service->distance_km) ? round((float) $service->distance_km, 2) : null,
                    'cover_image_url' => $service->coverUrl(),
                    'salon' => $service->salon ? $this->salonArray($service->salon) : null,
                ])->values(),
            ],
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    #[OA\Get(
        path: '/api/customer/salons/{salon}',
        operationId: 'customerSalonDetail',
        tags: ['Customer Booking'],
        summary: 'Get salon details and working hours',
        security: [['sanctum' => []]],
        parameters: [new OA\Parameter(name: 'salon', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [new OA\Response(response: 200, description: 'Salon details'), new OA\Response(response: 404, description: 'Salon not found')]
    )]
    public function showSalon(Request $request, int $salon)
    {
        return response()->json(['status' => true, 'data' => $this->salonArray($this->salon($salon, true))]);
    }

    #[OA\Get(
        path: '/api/customer/report-reasons',
        operationId: 'customerSalonReportReasons',
        tags: ['Customer Salon Reports'],
        summary: 'List reasons a customer can report a salon for',
        security: [['sanctum' => []]],
        responses: [new OA\Response(response: 200, description: 'Report reason codes and labels')]
    )]
    public function reportReasons()
    {
        return response()->json([
            'status' => true,
            'data' => collect(SalonReport::REASONS)->map(fn ($label, $code) => [
                'code' => $code,
                'label' => $label,
                'requires_details' => $code === 'other',
            ])->values(),
        ]);
    }

    #[OA\Post(
        path: '/api/customer/salons/{salon}/reports',
        operationId: 'customerSalonReport',
        tags: ['Customer Salon Reports'],
        summary: 'Report a salon',
        security: [['sanctum' => []]],
        parameters: [new OA\Parameter(name: 'salon', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['reason'],
            properties: [
                new OA\Property(property: 'reason', type: 'string', enum: ['service_not_provided', 'professional_arrived_late', 'wrong_service_provided', 'misbehavior', 'unprofessional_behaviour', 'cleanliness_issue', 'booking_marked_completed_without_service', 'other']),
                new OA\Property(property: 'details', type: 'string', maxLength: 1000, description: 'Required when reason is other'),
            ]
        )),
        responses: [
            new OA\Response(response: 201, description: 'Report submitted'),
            new OA\Response(response: 404, description: 'Salon not found'),
            new OA\Response(response: 409, description: 'This customer has already reported this salon'),
            new OA\Response(response: 422, description: 'Invalid reason or missing details for other'),
        ]
    )]
    public function reportSalon(Request $request, int $salon)
    {
        $salon = $this->salon($salon);
        $data = $request->validate([
            'reason' => 'required|in:' . implode(',', array_keys(SalonReport::REASONS)),
            'details' => 'required_if:reason,other|nullable|string|max:1000',
        ]);

        $report = SalonReport::firstOrCreate(
            ['customer_id' => $request->user()->id, 'salon_id' => $salon->id],
            [
                'reason' => $data['reason'],
                'details' => isset($data['details']) ? trim($data['details']) : null,
                'status' => 'pending',
            ]
        );

        if (!$report->wasRecentlyCreated) {
            return response()->json([
                'status' => false,
                'code' => 'ALREADY_REPORTED',
                'message' => 'You have already reported this salon.',
            ], 409);
        }

        return response()->json([
            'status' => true,
            'message' => 'Report submitted successfully.',
            'data' => [
                'id' => $report->id,
                'salon_id' => $report->salon_id,
                'reason' => $report->reason,
                'reason_label' => SalonReport::REASONS[$report->reason],
                'details' => $report->details,
                'status' => $report->status,
                'created_at' => $report->created_at?->toIso8601String(),
            ],
        ], 201);
    }

    #[OA\Get(
        path: '/api/customer/salons/{salon}/services',
        operationId: 'customerSalonServices',
        tags: ['Customer Booking'],
        summary: 'List active salon services grouped by category',
        security: [['sanctum' => []]],
        parameters: [new OA\Parameter(name: 'salon', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [new OA\Response(response: 200, description: 'Service categories and services'), new OA\Response(response: 404, description: 'Salon not found')]
    )]
    public function services(Request $request, int $salon)
    {
        $salon = $this->salon($salon);
        $services = SalonService::with('category')
            ->where('salon_id', $salon->id)
            ->where('is_active', true)
            ->orderBy('name')
            ->get();

        return response()->json([
            'status' => true,
            'data' => [
                'categories' => $services->pluck('category')->filter()->unique('id')
                    ->map(fn ($category) => ['id' => $category->id, 'name' => $category->name])->values(),
                'services' => $services->map(fn (SalonService $service) => [
                    'id' => $service->id,
                    'name' => $service->name,
                    'category_id' => $service->salon_category_id,
                    'category' => $service->category?->name,
                    'for_whom' => $service->for_whom,
                    'duration_minutes' => (int) $service->duration_minutes,
                    'price' => (float) $service->price,
                    'cover_image_url' => $service->coverUrl(),
                ])->values(),
            ],
        ]);
    }

    /** Return start times where every selected service can be staffed. */
    #[OA\Get(
        path: '/api/customer/salons/{salon}/slots',
        operationId: 'customerSalonSlots',
        tags: ['Customer Booking'],
        summary: 'List start times that can fit the selected services',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'salon', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'date', in: 'query', required: true, schema: new OA\Schema(type: 'string', format: 'date', example: '2026-12-10')),
            new OA\Parameter(name: 'service_ids', in: 'query', required: true, description: 'Ordered service IDs; send an array or comma-separated IDs.', schema: new OA\Schema(type: 'string', example: '1,2')),
        ],
        responses: [new OA\Response(response: 200, description: 'Available and unavailable start times'), new OA\Response(response: 422, description: 'Invalid date or service selection')]
    )]
    public function slots(Request $request, int $salon)
    {
        $salon = $this->salon($salon, true);
        $request->merge(['service_ids' => $this->ids($request->input('service_ids'))]);
        $data = $request->validate([
            'date' => 'required|date_format:Y-m-d|after_or_equal:today',
            'service_ids' => 'required|array|min:1|max:15',
            'service_ids.*' => 'required|integer|distinct',
        ]);

        $services = $this->servicesInOrder($salon, $data['service_ids']);
        $date = Carbon::createFromFormat('Y-m-d', $data['date'])->startOfDay();
        $window = $this->bookings->window($salon->workingHours, $date);

        if (!$window) {
            return response()->json(['status' => true, 'data' => ['date' => $data['date'], 'closed' => true, 'slots' => []]]);
        }

        $duration = (int) $services->sum('duration_minutes');
        $step = $this->bookings->slotMinutes();
        $slots = [];
        $staff = SalonStaff::where('salon_id', $salon->id)
            ->with(['workingHours', 'services'])
            ->get();
        $busy = $this->bookings->busy($staff->pluck('id')->all(), $date);

        for ($time = $window[0]->copy(); $time->copy()->addMinutes($duration)->lte($window[1]); $time->addMinutes($step)) {
            $start = $time->copy();
            $end = $start->copy()->addMinutes($duration);
            $available = $start->gt(now());

            if ($available) {
                $schedule = $this->bookings->schedule($start, $services);
                foreach ($services as $service) {
                    [$serviceStart, $serviceEnd] = $schedule[$service->id];
                    $available = $staff->contains(fn (SalonStaff $professional) =>
                        $professional->services->contains('id', $service->id)
                        && $this->bookings->staffReason($professional, $date, $serviceStart, $serviceEnd, $busy) === null
                    );

                    if (!$available) {
                        break;
                    }
                }
            }

            $slots[] = [
                'time' => $start->format('H:i'),
                'label' => $start->format('g:i A'),
                'end_time' => $end->format('H:i'),
                'available' => $available,
            ];
        }

        return response()->json(['status' => true, 'data' => ['date' => $data['date'], 'closed' => false, 'slots' => $slots]]);
    }

    #[OA\Get(
        path: '/api/customer/salons/{salon}/staff-options',
        operationId: 'customerSalonStaffOptions',
        tags: ['Customer Booking'],
        summary: 'List professionals and availability for each selected service',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'salon', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'date', in: 'query', required: true, schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\Parameter(name: 'time', in: 'query', required: true, schema: new OA\Schema(type: 'string', example: '16:00')),
            new OA\Parameter(name: 'service_ids', in: 'query', required: true, description: 'Ordered service IDs; send an array or comma-separated IDs.', schema: new OA\Schema(type: 'string', example: '1,2')),
        ],
        responses: [new OA\Response(response: 200, description: 'Professionals per service with availability'), new OA\Response(response: 422, description: 'Invalid date, time, or service selection')]
    )]
    public function staffOptions(Request $request, int $salon)
    {
        $salon = $this->salon($salon, true);
        $request->merge(['service_ids' => $this->ids($request->input('service_ids'))]);
        $data = $request->validate([
            'date' => 'required|date_format:Y-m-d|after_or_equal:today',
            'time' => 'required|date_format:H:i',
            'service_ids' => 'required|array|min:1|max:15',
            'service_ids.*' => 'required|integer|distinct',
        ]);

        $services = $this->servicesInOrder($salon, $data['service_ids']);
        $start = Carbon::createFromFormat('Y-m-d H:i', $data['date'] . ' ' . $data['time']);
        $window = $this->bookings->window($salon->workingHours, $start);

        if (!$window || $start->lt($window[0]) || $start->copy()->addMinutes($services->sum('duration_minutes'))->gt($window[1])) {
            return response()->json(['status' => true, 'data' => []]);
        }

        return response()->json(['status' => true, 'data' => $this->bookings->staffOptions($salon, $start, $services)]);
    }

    #[OA\Post(
        path: '/api/customer/salons/{salon}/bookings/preview',
        operationId: 'customerBookingPreview',
        tags: ['Customer Booking'],
        summary: 'Validate a booking and return its schedule and price without saving',
        security: [['sanctum' => []]],
        parameters: [new OA\Parameter(name: 'salon', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['date', 'time', 'services'],
            properties: [
                new OA\Property(property: 'date', type: 'string', format: 'date', example: '2026-12-10'),
                new OA\Property(property: 'time', type: 'string', example: '16:00'),
                new OA\Property(property: 'services', type: 'array', items: new OA\Items(type: 'object', required: ['service_id', 'staff_id'], properties: [
                    new OA\Property(property: 'service_id', type: 'integer', example: 1),
                    new OA\Property(property: 'staff_id', type: 'integer', example: 3),
                ])),
            ]
        )),
        responses: [new OA\Response(response: 200, description: 'Salon, service schedule, and price breakdown'), new OA\Response(response: 422, description: 'Validation or availability error')]
    )]
    public function preview(Request $request, int $salon)
    {
        [$salon, $data, $start] = $this->validatedBooking($request, $salon);
        $plan = $this->bookings->plan($salon, $start, $data['services']);

        return response()->json(['status' => true, 'data' => $this->previewArray($salon, $data['date'], $plan)]);
    }

    #[OA\Post(
        path: '/api/customer/salons/{salon}/bookings',
        operationId: 'customerBookingCreate',
        tags: ['Customer Booking'],
        summary: 'Create an online booking request for salon acceptance',
        security: [['sanctum' => []]],
        parameters: [new OA\Parameter(name: 'salon', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['date', 'time', 'services'],
            properties: [
                new OA\Property(property: 'date', type: 'string', format: 'date', example: '2026-12-10'),
                new OA\Property(property: 'time', type: 'string', example: '16:00'),
                new OA\Property(property: 'services', type: 'array', items: new OA\Items(type: 'object', required: ['service_id', 'staff_id'], properties: [
                    new OA\Property(property: 'service_id', type: 'integer', example: 1),
                    new OA\Property(property: 'staff_id', type: 'integer', example: 3),
                ])),
            ]
        )),
        responses: [
            new OA\Response(response: 201, description: 'Online booking request created with pending status'),
            new OA\Response(response: 401, description: 'Unauthenticated or non-customer token'),
            new OA\Response(response: 422, description: 'Validation or availability error'),
            new OA\Response(response: 429, description: 'Too many booking requests'),
        ]
    )]
    public function store(Request $request, int $salon)
    {
        [$salon, $data, $start] = $this->validatedBooking($request, $salon);
        /** @var Customer $customer */
        $customer = $request->user();

        $booking = DB::transaction(function () use ($salon, $customer, $data, $start) {
            // Recheck availability under the same staff-row locks used by manual booking.
            $plan = $this->bookings->plan($salon, $start, $data['services'], null, true);

            $booking = Booking::create([
                'salon_id' => $salon->id,
                'customer_id' => $customer->id,
                'source' => Booking::SOURCE_ONLINE,
                'status' => Booking::STATUS_PENDING,
                'booking_date' => $start->toDateString(),
                'starts_at' => $plan['starts_at'],
                'ends_at' => $plan['ends_at'],
                'subtotal' => $plan['subtotal'],
                'discount' => $plan['discount'],
                'tax' => $plan['tax'],
                'total' => $plan['total'],
            ]);

            $rows = array_map(fn ($item) => [
                'booking_id' => $booking->id,
                'salon_service_id' => $item['salon_service_id'],
                'salon_staff_id' => $item['salon_staff_id'],
                'requested_staff_id' => $item['requested_staff_id'],
                'service_name' => $item['service_name'],
                'for_whom' => $item['for_whom'],
                'duration_minutes' => $item['duration_minutes'],
                'price' => $item['price'],
                'discount' => $item['discount'],
                'offer_id' => $item['offer_id'],
                'offer_label' => $item['offer_label'],
                'starts_at' => $item['starts_at']->toDateTimeString(),
                'ends_at' => $item['ends_at']->toDateTimeString(),
                'created_at' => now(),
                'updated_at' => now(),
            ], $plan['items']);

            DB::table('booking_items')->insert($rows);
            DB::table('customer_salon')->insertOrIgnore([
                'customer_id' => $customer->id,
                'salon_id' => $salon->id,
                'source' => 'online',
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return $booking;
        });

        return response()->json([
            'status' => true,
            'message' => 'Booking request sent to the salon',
            'data' => $this->bookingArray($booking->fresh(['salon.coverImages', 'items.staff'])),
        ], 201);
    }

    #[OA\Get(
        path: '/api/customer/bookings',
        operationId: 'customerBookings',
        tags: ['Customer Booking'],
        summary: 'List the authenticated customer’s bookings',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'tab', in: 'query', description: 'Booking list tab', schema: new OA\Schema(type: 'string', enum: ['all', 'pending', 'upcoming', 'completed', 'cancelled'])),
            new OA\Parameter(name: 'status', in: 'query', schema: new OA\Schema(type: 'string', enum: ['pending', 'confirmed', 'completed', 'cancelled'])),
            new OA\Parameter(name: 'source', in: 'query', schema: new OA\Schema(type: 'string', enum: ['online', 'manual'])),
            new OA\Parameter(name: 'date', in: 'query', description: 'Filter to one date (Y-m-d)', schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\Parameter(name: 'date_from', in: 'query', schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\Parameter(name: 'date_to', in: 'query', schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\Parameter(name: 'per_page', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 50)),
        ],
        responses: [new OA\Response(response: 200, description: 'Customer booking list'), new OA\Response(response: 401, description: 'Unauthenticated')]
    )]
    public function index(Request $request)
    {
        $request->validate([
            'tab' => 'nullable|in:all,pending,upcoming,completed,cancelled',
            'status' => 'nullable|in:pending,confirmed,completed,cancelled',
            'source' => 'nullable|in:online,manual',
            'date' => 'nullable|date_format:Y-m-d',
            'date_from' => 'nullable|date_format:Y-m-d',
            'date_to' => 'nullable|date_format:Y-m-d|after_or_equal:date_from',
            'per_page' => 'nullable|integer|between:1,50',
        ]);

        $page = Booking::with(['salon.coverImages', 'items.staff'])
            ->where('customer_id', $request->user()->id)
            ->when($request->filled('source'), fn ($q) => $q->where('source', $request->source))
            ->when($request->filled('date'), fn ($q) => $q->whereDate('booking_date', $request->date))
            ->when($request->filled('date_from'), fn ($q) => $q->whereDate('booking_date', '>=', $request->date_from))
            ->when($request->filled('date_to'), fn ($q) => $q->whereDate('booking_date', '<=', $request->date_to))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->status))
            ->when(!$request->filled('status') && $request->input('tab') === 'pending', fn ($q) => $q->where('status', Booking::STATUS_PENDING))
            ->when(!$request->filled('status') && $request->input('tab') === 'upcoming', fn ($q) => $q->where('status', Booking::STATUS_CONFIRMED))
            ->when(!$request->filled('status') && in_array($request->input('tab'), ['completed', 'cancelled'], true), fn ($q) => $q->where('status', $request->input('tab')))
            ->orderByDesc('booking_date')->orderByDesc('starts_at')
            ->paginate($request->integer('per_page', 20));

        return response()->json([
            'status' => true,
            'data' => $page->getCollection()->map(fn (Booking $booking) => $this->bookingArray($booking))->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    #[OA\Get(
        path: '/api/customer/bookings/{booking}',
        operationId: 'customerBookingDetail',
        tags: ['Customer Booking'],
        summary: 'Get one of the authenticated customer’s bookings',
        security: [['sanctum' => []]],
        parameters: [new OA\Parameter(name: 'booking', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [new OA\Response(response: 200, description: 'Booking details'), new OA\Response(response: 404, description: 'Booking not found')]
    )]
    public function show(Request $request, int $booking)
    {
        $booking = Booking::with(['salon.coverImages', 'items.staff'])
            ->where('customer_id', $request->user()->id)->find($booking);

        abort_unless($booking, 404, 'Booking not found');

        return response()->json(['status' => true, 'data' => $this->bookingArray($booking)]);
    }

    #[OA\Get(
        path: '/api/customer/bookings/{booking}/rebook',
        operationId: 'customerBookingRebookOptions',
        tags: ['Customer Booking'],
        summary: 'Get the original salon and still-active services to start a rebooking',
        security: [['sanctum' => []]],
        parameters: [new OA\Parameter(name: 'booking', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [
            new OA\Response(response: 200, description: 'Rebooking details and reusable service IDs'),
            new OA\Response(response: 404, description: 'Booking not found'),
            new OA\Response(response: 409, description: 'Booking is not completed or cancelled'),
        ]
    )]
    public function rebook(Request $request, int $booking)
    {
        $booking = Booking::with(['salon.coverImages', 'items.staff', 'items.service.category'])
            ->where('customer_id', $request->user()->id)
            ->find($booking);

        abort_unless($booking, 404, 'Booking not found');

        if (!in_array($booking->status, [Booking::STATUS_COMPLETED, Booking::STATUS_CANCELLED], true)) {
            return response()->json([
                'status' => false,
                'code' => 'BOOKING_NOT_REBOOKABLE',
                'message' => 'Only completed or cancelled bookings can be rebooked.',
            ], 409);
        }

        $available = $booking->items->filter(fn ($item) =>
            $item->service
            && $item->service->is_active
            && (int) $item->service->salon_id === (int) $booking->salon_id
        );
        $unavailable = $booking->items->reject(fn ($item) => $available->contains('id', $item->id));

        return response()->json([
            'status' => true,
            'data' => [
                'original_booking_id' => $booking->id,
                'salon' => $booking->salon ? $this->salonArray($booking->salon) : null,
                'previous_date' => $booking->booking_date->toDateString(),
                'previous_time' => $booking->starts_at->format('H:i'),
                'services' => $available->map(fn ($item) => [
                    'service_id' => $item->service->id,
                    'name' => $item->service->name,
                    'category_id' => $item->service->salon_category_id,
                    'category' => $item->service->category?->name,
                    'for_whom' => $item->service->for_whom,
                    'duration_minutes' => (int) $item->service->duration_minutes,
                    'price' => (float) $item->service->price,
                    'preferred_staff_id' => $item->staff?->id,
                    'preferred_staff_name' => $item->staff?->name,
                ])->values(),
                'unavailable_services' => $unavailable->map(fn ($item) => [
                    'name' => $item->service_name,
                    'reason' => 'This service is no longer available at the salon.',
                ])->values(),
            ],
        ]);
    }

    #[OA\Post(
        path: '/api/customer/bookings/{booking}/cancel',
        operationId: 'customerBookingCancel',
        tags: ['Customer Booking'],
        summary: 'Cancel a pending online booking, or a confirmed one at least 3 hours before its start',
        security: [['sanctum' => []]],
        parameters: [new OA\Parameter(name: 'booking', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['reason'],
            properties: [
                new OA\Property(property: 'reason', type: 'string', enum: ['change_of_plans', 'booked_by_mistake', 'time_not_suitable', 'found_another_salon', 'price_concern', 'other']),
                new OA\Property(property: 'other_reason', type: 'string', maxLength: 500, description: 'Required when reason is other'),
            ]
        )),
        responses: [
            new OA\Response(response: 200, description: 'Booking cancelled'),
            new OA\Response(response: 404, description: 'Booking not found'),
            new OA\Response(response: 409, description: 'Booking cannot be cancelled or the three-hour window has closed'),
            new OA\Response(response: 422, description: 'Cancellation reason is invalid'),
        ]
    )]
    public function cancel(Request $request, int $booking)
    {
        $data = $request->validate([
            'reason' => 'required|in:change_of_plans,booked_by_mistake,time_not_suitable,found_another_salon,price_concern,other',
            'other_reason' => 'required_if:reason,other|nullable|string|max:500',
        ]);
        $booking = Booking::where('customer_id', $request->user()->id)->find($booking);

        abort_unless($booking, 404, 'Booking not found');

        if ($booking->source !== Booking::SOURCE_ONLINE || !in_array($booking->status, [Booking::STATUS_PENDING, Booking::STATUS_CONFIRMED], true)) {
            return response()->json(['status' => false, 'message' => 'This booking can no longer be cancelled.'], 409);
        }

        if ($booking->status === Booking::STATUS_CONFIRMED && $booking->starts_at->lte(now()->addHours(3))) {
            return response()->json([
                'status' => false,
                'code' => 'CANCELLATION_WINDOW_CLOSED',
                'message' => 'Online cancellation is available until 3 hours before your appointment. Please contact the salon for help.',
                'contact' => ['mobile' => $booking->salon?->mobile_number],
            ], 409);
        }

        $reasons = [
            'change_of_plans' => 'Change of plans',
            'booked_by_mistake' => 'Booked by mistake',
            'time_not_suitable' => 'Time not suitable',
            'found_another_salon' => 'Found another salon',
            'price_concern' => 'Price concern',
            'other' => trim($data['other_reason'] ?? ''),
        ];

        $booking->update([
            'status' => Booking::STATUS_CANCELLED,
            'cancelled_by' => 'customer',
            'cancel_reason' => $reasons[$data['reason']],
            'cancelled_at' => now(),
        ]);

        return response()->json([
            'status' => true,
            'message' => 'Booking cancelled',
            'data' => $this->bookingArray($booking->fresh(['salon.coverImages', 'items.staff'])),
        ]);
    }

    #[OA\Post(
        path: '/api/customer/bookings/{booking}/ratings',
        operationId: 'customerBookingRate',
        tags: ['Customer Booking'],
        summary: 'Rate every service in a completed online booking and leave a review',
        security: [['sanctum' => []]],
        parameters: [new OA\Parameter(name: 'booking', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['ratings'],
            properties: [
                new OA\Property(property: 'ratings', type: 'array', description: 'Submit one rating for every service item in the booking.', items: new OA\Items(type: 'object', required: ['item_id', 'rating'], properties: [
                    new OA\Property(property: 'item_id', type: 'integer', example: 12),
                    new OA\Property(property: 'rating', type: 'integer', minimum: 1, maximum: 5, example: 5),
                ])),
                new OA\Property(property: 'review', type: 'string', nullable: true, maxLength: 1000),
            ]
        )),
        responses: [
            new OA\Response(response: 200, description: 'Ratings saved'),
            new OA\Response(response: 404, description: 'Booking not found'),
            new OA\Response(response: 409, description: 'Booking is not eligible for rating or has already been rated'),
            new OA\Response(response: 422, description: 'Every booking service must have one valid rating'),
        ]
    )]
    public function rate(Request $request, int $booking)
    {
        $booking = Booking::with('items')
            ->where('customer_id', $request->user()->id)
            ->find($booking);

        abort_unless($booking, 404, 'Booking not found');

        if ($booking->source !== Booking::SOURCE_ONLINE
            || $booking->status !== Booking::STATUS_COMPLETED
            || $booking->rated_at) {
            return response()->json(['status' => false, 'message' => 'Ratings cannot be added to this booking.'], 409);
        }

        $data = $request->validate([
            'ratings' => 'required|array|min:1',
            'ratings.*.item_id' => 'required|integer|distinct',
            'ratings.*.rating' => 'required|integer|between:1,5',
            'review' => 'nullable|string|max:1000',
        ]);

        $sent = collect($data['ratings'])->pluck('rating', 'item_id');
        $itemIds = $booking->items->pluck('id')->all();

        if ($sent->count() !== count($itemIds) || $sent->keys()->diff($itemIds)->isNotEmpty()) {
            throw ValidationException::withMessages([
                'ratings' => ['Submit one rating for every service in this booking.'],
            ]);
        }

        DB::transaction(function () use ($booking, $sent, $data) {
            foreach ($booking->items as $item) {
                $item->update(['rating' => (int) $sent[$item->id]]);
            }

            $booking->update([
                'review' => isset($data['review']) ? trim($data['review']) : null,
                'rated_at' => now(),
            ]);
        });

        return response()->json([
            'status' => true,
            'message' => 'Thank you for rating your booking',
            'data' => $this->bookingArray($booking->fresh(['salon.coverImages', 'items.staff'])),
        ]);
    }

    private function validatedBooking(Request $request, int $salonId): array
    {
        $salon = $this->salon($salonId, true);
        $data = $request->validate([
            'date' => 'required|date_format:Y-m-d|after_or_equal:today',
            'time' => 'required|date_format:H:i',
            'services' => 'required|array|min:1|max:15',
            'services.*.service_id' => 'required|integer|distinct',
            'services.*.staff_id' => 'required|integer',
        ]);

        $start = Carbon::createFromFormat('Y-m-d H:i', $data['date'] . ' ' . $data['time']);

        return [$salon, $data, $start];
    }

    private function servicesInOrder(Salon $salon, array $ids)
    {
        $services = SalonService::where('salon_id', $salon->id)
            ->where('is_active', true)->whereIn('id', $ids)->get()->keyBy('id');

        if ($services->count() !== count($ids)) {
            throw ValidationException::withMessages(['service_ids' => ['One or more services are unavailable at this salon.']]);
        }

        return collect($ids)->map(fn ($id) => $services->get($id))->values();
    }

    private function ids($value): array
    {
        if (is_string($value)) {
            $value = json_decode($value, true) ?? explode(',', $value);
        }

        return array_values(array_unique(array_map('intval', array_filter((array) $value, fn ($id) => is_numeric($id)))));
    }

    private function salon(int $id, bool $hours = false): Salon
    {
        $query = Salon::with('coverImages');
        if ($hours) {
            $query->with('workingHours');
        }

        return $query->findOrFail($id);
    }

    private function salonArray(Salon $salon): array
    {
        return [
            'id' => $salon->id,
            'name' => $salon->business_name,
            'business_type' => $salon->business_type,
            'city' => $salon->city,
            'locality' => $salon->locality,
            'address' => trim(implode(', ', array_filter([$salon->address_line, $salon->landmark, $salon->locality, $salon->city, $salon->state, $salon->pincode]))),
            'latitude' => $salon->latitude,
            'longitude' => $salon->longitude,
            'mobile' => $salon->mobile_number,
            'cover_images' => $salon->coverImages->map(fn ($image) => Storage::disk('public')->url($image->image_path))->values(),
            'working_hours' => $salon->relationLoaded('workingHours') ? $salon->workingHours->map(fn ($hour) => [
                'day' => $hour->day,
                'is_open' => (bool) $hour->is_open,
                'opening_time' => $hour->opening_time ? substr($hour->opening_time, 0, 5) : null,
                'closing_time' => $hour->closing_time ? substr($hour->closing_time, 0, 5) : null,
            ])->values() : null,
        ];
    }

    private function previewArray(Salon $salon, string $date, array $plan): array
    {
        return [
            'salon' => $this->salonArray($salon),
            'date' => $date,
            'start_time' => $plan['starts_at']->format('H:i'),
            'end_time' => $plan['ends_at']->format('H:i'),
            'items' => array_map(fn ($item) => [
                'service_id' => $item['salon_service_id'],
                'service_name' => $item['service_name'],
                'for_whom' => $item['for_whom'],
                'duration_minutes' => $item['duration_minutes'],
                'price' => $item['price'],
                'discount' => $item['discount'],
                'offer_label' => $item['offer_label'],
                'start_time' => $item['starts_at']->format('H:i'),
                'end_time' => $item['ends_at']->format('H:i'),
                'staff' => $item['staff'],
            ], $plan['items']),
            'subtotal' => $plan['subtotal'],
            'discount' => $plan['discount'],
            'tax' => $plan['tax'],
            'total' => $plan['total'],
        ];
    }

    private function bookingArray(Booking $booking): array
    {
        $booking->loadMissing(['salon.coverImages', 'items.staff']);

        return [
            'id' => $booking->id,
            'source' => $booking->source,
            'status' => $booking->status,
            'salon' => $booking->salon ? $this->salonArray($booking->salon) : null,
            'date' => $booking->booking_date->toDateString(),
            'start_time' => $booking->starts_at->format('H:i'),
            'end_time' => $booking->ends_at->format('H:i'),
            'items' => $booking->items->map(fn ($item) => [
                'id' => $item->id,
                'service_id' => $item->salon_service_id,
                'service_name' => $item->service_name,
                'for_whom' => $item->for_whom,
                'duration_minutes' => (int) $item->duration_minutes,
                'price' => (float) $item->price,
                'discount' => (float) $item->discount,
                'offer_label' => $item->offer_label,
                'rating' => $item->rating === null ? null : (int) $item->rating,
                'start_time' => $item->starts_at->format('H:i'),
                'end_time' => $item->ends_at->format('H:i'),
                'staff' => $item->staff ? [
                    'id' => $item->staff->id,
                    'name' => $item->staff->name,
                    'photo_url' => $this->bookings->url($item->staff->photo),
                ] : null,
            ])->values(),
            'subtotal' => (float) $booking->subtotal,
            'discount' => (float) $booking->discount,
            'tax' => (float) $booking->tax,
            'total' => (float) $booking->total,
            'rating' => $booking->items->whereNotNull('rating')->isNotEmpty()
                ? round($booking->items->whereNotNull('rating')->avg('rating'), 1)
                : null,
            'review' => $booking->review,
            'rated_at' => $booking->rated_at?->toDateTimeString(),
            'actions' => [
                'can_cancel' => $this->canCancel($booking),
                'can_rate' => $booking->source === Booking::SOURCE_ONLINE
                    && $booking->status === Booking::STATUS_COMPLETED
                    && !$booking->rated_at,
            ],
            'cancellation' => $booking->cancelled_at ? [
                'reason' => $booking->cancel_reason,
                'cancelled_at' => $booking->cancelled_at->toDateTimeString(),
            ] : null,
        ];
    }

    private function canCancel(Booking $booking): bool
    {
        if ($booking->source !== Booking::SOURCE_ONLINE) {
            return false;
        }

        if ($booking->status === Booking::STATUS_PENDING) {
            return true;
        }

        return $booking->status === Booking::STATUS_CONFIRMED
            && $booking->starts_at->gt(now()->addHours(3));
    }
}
