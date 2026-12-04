<?php

namespace App\Http\Controllers\Api\Partner;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\Partner;
use App\Models\Salon;
use App\Models\SalonService;
use App\Models\SalonStaff;
use App\Services\BookingService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use OpenApi\Attributes as OA;

class BookingController extends Controller
{
    private const CANCEL_REASONS_PENDING = [
        'Customer requested cancellation', 'Staff unavailable', 'Salon closed',
        'Time conflict / overbooking', 'Service not available', 'Other',
    ];

    private const CANCEL_REASONS_ACCEPTED = [
        'Client no show', 'Change of plans', 'Schedule conflict',
        'Staff unavailability', 'Service unavailability', 'Other',
    ];

    public function __construct(private BookingService $svc)
    {
    }

    /* ------------------------------------------------------------------
     | Helpers
     * ------------------------------------------------------------------ */

    /** Owner: own salon. Manager: only the branch assigned to them. */
    private function salon(Request $request, int $id): Salon
    {
        $user  = $request->user();
        $salon = Salon::with('workingHours')->find($id);

        $allowed = $salon && (
            $user->role === Partner::ROLE_MANAGER
                ? ($user->is_active && (int) $user->managed_salon_id === (int) $salon->id)
                : (int) $salon->partner_id === (int) $user->id
        );

        abort_unless($allowed, 404, 'Salon not found');

        return $salon;
    }

    private function find(Salon $salon, int $id): ?Booking
    {
        return Booking::with(['customer', 'items.staff'])->where('salon_id', $salon->id)->find($id);
    }

    private function notFound()
    {
        return response()->json(['status' => false, 'message' => 'Booking not found.'], 404);
    }

    private function day(string $date): Carbon
    {
        return Carbon::createFromFormat('Y-m-d', $date)->startOfDay();
    }

    /** "1,2,3", "[1,2,3]", 4 or an array -> array of ints */
    private function ids($value): array
    {
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            $value   = json_last_error() === JSON_ERROR_NONE ? $decoded : explode(',', $value);
        }

        return array_values(array_unique(array_map('intval', array_filter(
            Arr::wrap($value),
            fn ($v) => $v !== '' && $v !== null && is_numeric($v)
        ))));
    }

    private function clientArray($c): array
    {
        return [
            'id'           => $c?->id,
            'name'         => $c?->name,
            'country_code' => $c?->country_code,
            'mobile'       => $c?->mobile,
            'gender'       => $c?->gender,
            'photo'        => $this->svc->url($c?->photo),
        ];
    }

    private function format(Booking $b, bool $detail = false): array
    {
        $b->loadMissing(['customer', 'items.staff']);

        $pending   = $b->status === Booking::STATUS_PENDING;
        $confirmed = $b->status === Booking::STATUS_CONFIRMED;

        $out = [
            'id'         => $b->id,
            'source'     => $b->source,
            'status'     => $b->status,
            'client'     => $this->clientArray($b->customer),
            'date'       => $b->booking_date->toDateString(),
            'start_time' => $b->starts_at->format('H:i'),
            'end_time'   => $b->ends_at->format('H:i'),
            'time_label' => $b->starts_at->format('g:i A') . ' - ' . $b->ends_at->format('g:i A'),
            'services'   => $b->items->pluck('service_name')->values(),
            'total'      => (float) $b->total,
            'actions'    => [
                'can_accept'   => $pending,
                'can_complete' => $confirmed,
                'can_cancel'   => $pending || $confirmed,
                'can_edit'     => $confirmed, // add / remove service, change professional, salon discount
                'can_delete'   => $b->source === Booking::SOURCE_MANUAL,
                'can_rate'     => $b->source === Booking::SOURCE_MANUAL
                                  && $b->status === Booking::STATUS_COMPLETED
                                  && !$b->rated_at,
            ],
        ];

        if (!$detail) {
            return $out;
        }

        $rated = $b->items->whereNotNull('rating');

        return $out + [
            'items' => $b->items->map(fn ($i) => [
                'id'               => $i->id,
                'service_id'       => $i->salon_service_id,
                'service_name'     => $i->service_name,
                'for_whom'         => $i->for_whom,
                'duration_minutes' => $i->duration_minutes,
                'price'            => (float) $i->price,
                'discount'         => (float) $i->discount,
                'final_price'      => (float) $i->price - (float) $i->discount,
                'start_time'       => $i->starts_at->format('H:i'),
                'end_time'         => $i->ends_at->format('H:i'),
                'offer_label'      => $i->offer_label,
                'selected_by_customer_staff_id' => $i->requested_staff_id,
                'rating'           => $i->rating,
                'staff'            => $i->staff ? [
                    'id'    => $i->staff->id,
                    'name'  => $i->staff->name,
                    'photo' => $this->svc->url($i->staff->photo),
                ] : null,
            ])->values(),
            'subtotal' => (float) $b->subtotal,
            'discount' => (float) $b->discount, // offer discount
            'salon_discount_percent' => (float) $b->salon_discount_percent,
            'salon_discount'         => (float) $b->salon_discount,
            'salon_discount_base'    => round((float) $b->subtotal - (float) $b->discount, 2),
            'tax'      => (float) $b->tax,
            'payment'  => $b->paid_at ? ['method' => $b->payment_method, 'paid_at' => $b->paid_at->toDateTimeString()] : null,
            'cancellation' => $b->status === Booking::STATUS_CANCELLED ? [
                'cancelled_by' => $b->cancelled_by, // salon | customer
                'reason'       => $b->cancel_reason,
                'cancelled_at' => $b->cancelled_at?->toDateTimeString(),
            ] : null,
            'rating' => $rated->isNotEmpty() ? round($rated->avg('rating'), 1) : null,
            'review' => $b->review,
            'cancel_reasons' => $pending ? self::CANCEL_REASONS_PENDING : ($confirmed ? self::CANCEL_REASONS_ACCEPTED : []),
            'created_at' => $b->created_at?->toDateTimeString(),
        ];
    }

    /* ------------------------------------------------------------------
     | Before creating: "Create a Service First!" / "Add Staff First!"
     * ------------------------------------------------------------------ */

    #[OA\Get(
        path: '/api/partner/salons/{salon}/bookings/create-check',
        operationId: 'partnerBookingCreateCheck',
        tags: ['Partner Bookings'],
        summary: 'Call when the + button is tapped. missing = services | staff | null',
        security: [['bearerAuth' => []]],
        parameters: [new OA\Parameter(name: 'salon', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [new OA\Response(response: 200, description: 'can_create, missing')]
    )]
    public function createCheck(Request $request, int $salon)
    {
        $salon = $this->salon($request, $salon);

        $hasServices = SalonService::where('salon_id', $salon->id)->where('is_active', true)->exists();
        $hasStaff    = SalonStaff::where('salon_id', $salon->id)->where('is_active', true)->exists();

        return response()->json([
            'status' => true,
            'data'   => [
                'can_create'   => $hasServices && $hasStaff,
                'has_services' => $hasServices,
                'has_staff'    => $hasStaff,
                'missing'      => !$hasServices ? 'services' : (!$hasStaff ? 'staff' : null),
            ],
        ]);
    }

    /* ------------------------------------------------------------------
     | Step 1: Select a client
     * ------------------------------------------------------------------ */

    #[OA\Get(
        path: '/api/partner/salons/{salon}/bookings/clients',
        operationId: 'partnerBookingClients',
        tags: ['Partner Bookings'],
        summary: 'Step 1: clients of this salon (search + filter by gender / how they were added)',
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'salon', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'search', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'gender', in: 'query', required: false, schema: new OA\Schema(type: 'string', enum: ['women', 'men'])),
            new OA\Parameter(name: 'source', in: 'query', required: false, description: 'By Booking filter: online | manual', schema: new OA\Schema(type: 'string', enum: ['online', 'manual'])),
        ],
        responses: [new OA\Response(response: 200, description: 'Clients')]
    )]
    public function clients(Request $request, int $salon)
    {
        $salon = $this->salon($request, $salon);

        $request->validate([
            'search' => 'nullable|string|max:100',
            'gender' => 'nullable|in:women,men',
            'source' => 'nullable|in:online,manual',
        ]);

        $q = DB::table('customer_salon as cs')
            ->join('customers as c', 'c.id', '=', 'cs.customer_id')
            ->where('cs.salon_id', $salon->id)
            ->where('cs.is_active', 1)
            ->where('c.is_active', 1);

        if ($request->filled('search')) {
            $term = '%' . $request->search . '%';
            $q->where(fn ($w) => $w->where('c.name', 'like', $term)->orWhere('c.mobile', 'like', $term));
        }
        if ($request->filled('gender')) {
            $q->where('c.gender', $request->gender === 'women' ? 'female' : 'male');
        }
        if ($request->filled('source')) {
            $q->where('cs.source', $request->source);
        }

        $page = $q->orderBy('c.name')
            ->select('c.id', 'c.name', 'c.country_code', 'c.mobile', 'c.gender', 'c.photo', 'cs.source')
            ->paginate(30);

        return response()->json([
            'status' => true,
            'data'   => collect($page->items())->map(fn ($c) => [
                'id'           => $c->id,
                'name'         => $c->name,
                'country_code' => $c->country_code,
                'mobile'       => $c->mobile,
                'gender'       => $c->gender,
                'photo'        => $this->svc->url($c->photo),
                'source'       => $c->source, // online | manual  ("By Online" / "By Manual")
            ])->values(),
            'meta'   => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    /* ------------------------------------------------------------------
     | Step 2: Date and time slots
     * ------------------------------------------------------------------ */

    // #[OA\Get(
    //     path: '/api/partner/salons/{salon}/bookings/slots',
    //     operationId: 'partnerBookingSlots',
    //     tags: ['Partner Bookings'],
    //     summary: 'Step 2: time slots of a date (unavailable ones are greyed out in the app)',
    //     security: [['bearerAuth' => []]],
    //     parameters: [
    //         new OA\Parameter(name: 'salon', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
    //         new OA\Parameter(name: 'date', in: 'query', required: true, schema: new OA\Schema(type: 'string', format: 'date', example: '2026-12-10')),
    //     ],
    //     responses: [new OA\Response(response: 200, description: 'closed + slots'), new OA\Response(response: 422, description: 'Validation error')]
    // )]
    // public function slots(Request $request, int $salon)
    // {
    //     $salon = $this->salon($request, $salon);

    //     $data = $request->validate(['date' => 'required|date_format:Y-m-d|after_or_equal:today']);

    //     return response()->json([
    //         'status' => true,
    //         'data'   => ['date' => $data['date']] + $this->svc->slots($salon, $this->day($data['date'])),
    //     ]);
    // }

    /* ------------------------------------------------------------------
     | Step 3: Select services
     * ------------------------------------------------------------------ */

    #[OA\Get(
        path: '/api/partner/salons/{salon}/bookings/services',
        operationId: 'partnerBookingServices',
        tags: ['Partner Bookings'],
        summary: 'Step 3: active services of this salon with categories (managers can use this too)',
        security: [['bearerAuth' => []]],
        parameters: [new OA\Parameter(name: 'salon', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [new OA\Response(response: 200, description: 'categories + services')]
    )]
    public function services(Request $request, int $salon)
    {
        $salon = $this->salon($request, $salon);

        $services = SalonService::with('category')
            ->where('salon_id', $salon->id)
            ->where('is_active', true)
            ->orderBy('name')
            ->get();

        return response()->json([
            'status' => true,
            'data'   => [
                'categories' => $services->pluck('category')->filter()->unique('id')
                    ->map(fn ($c) => ['id' => $c->id, 'name' => $c->name])->values(),
                'services'   => $services->map(fn ($s) => [
                    'id'               => $s->id,
                    'name'             => $s->name,
                    'for_whom'         => $s->for_whom,
                    'duration_minutes' => (int) $s->duration_minutes,
                    'price'            => (float) $s->price,
                    'cover_image'      => $this->svc->url($s->cover_image),
                    'category_id'      => $s->salon_category_id,
                    'category'         => $s->category?->name,
                ])->values(),
            ],
        ]);
    }

    /* ------------------------------------------------------------------
     | Step 4: Select professionals
     * ------------------------------------------------------------------ */

    #[OA\Get(
        path: '/api/partner/salons/{salon}/bookings/staff-options',
        operationId: 'partnerBookingStaffOptions',
        tags: ['Partner Bookings'],
        summary: 'Step 4: professionals for each selected service (services run back to back from the chosen time)',
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'salon', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'date', in: 'query', required: true, schema: new OA\Schema(type: 'string', format: 'date', example: '2026-12-10')),
            new OA\Parameter(name: 'time', in: 'query', required: true, schema: new OA\Schema(type: 'string', example: '16:00')),
            new OA\Parameter(name: 'service_ids', in: 'query', required: true, description: 'Comma separated, in the order they are done. Example: 1,2,3', schema: new OA\Schema(type: 'string', example: '1,2')),
        ],
        responses: [new OA\Response(response: 200, description: 'Per service professionals'), new OA\Response(response: 422, description: 'Validation error')]
    )]
    public function staffOptions(Request $request, int $salon)
    {
        $salon = $this->salon($request, $salon);

        $request->merge(['service_ids' => $this->ids($request->input('service_ids'))]);

        $data = $request->validate([
            'date'          => 'required|date_format:Y-m-d|after_or_equal:today',
            'time'          => 'required|date_format:H:i',
            'service_ids'   => 'required|array|min:1',
            'service_ids.*' => 'integer|distinct',
        ]);

        $services = SalonService::where('salon_id', $salon->id)
            ->where('is_active', true)
            ->whereIn('id', $data['service_ids'])
            ->get()
            ->sortBy(fn ($s) => array_search($s->id, $data['service_ids']))
            ->values();

        if ($services->count() !== count($data['service_ids'])) {
            throw ValidationException::withMessages(['service_ids' => ['One of the services is not available at this salon.']]);
        }

        $start = Carbon::createFromFormat('Y-m-d H:i', $data['date'] . ' ' . $data['time']);

        return response()->json([
            'status' => true,
            'data'   => $this->svc->staffOptions($salon, $start, $services),
        ]);
    }

    /* ------------------------------------------------------------------
     | Step 5: Confirm (preview) and create
     * ------------------------------------------------------------------ */

    private function bookingRules(): array
    {
        return [
            'customer_id'            => 'required|integer',
            'date'                   => 'required|date_format:Y-m-d|after_or_equal:today',
            'time'                   => 'required|date_format:H:i',
            'services'               => 'required|array|min:1|max:15',
            'services.*.service_id'  => 'required|integer|distinct',
            'services.*.staff_id'    => 'required|integer',
        ];
    }

    private function client(Salon $salon, int $customerId)
    {
        $row = DB::table('customer_salon as cs')
            ->join('customers as c', 'c.id', '=', 'cs.customer_id')
            ->where('cs.salon_id', $salon->id)
            ->where('cs.customer_id', $customerId)
            ->where('cs.is_active', 1)
            ->where('c.is_active', 1)
            ->first(['c.id', 'c.name', 'c.country_code', 'c.mobile', 'c.gender', 'c.photo']);

        if (!$row) {
            throw ValidationException::withMessages(['customer_id' => ['Select a valid active client of this salon.']]);
        }

        return $row;
    }

    #[OA\Post(
        path: '/api/partner/salons/{salon}/bookings/preview',
        operationId: 'partnerBookingPreview',
        tags: ['Partner Bookings'],
        summary: 'Step 5: confirm screen. Checks everything and returns the price breakdown, saves nothing',
        security: [['bearerAuth' => []]],
        parameters: [new OA\Parameter(name: 'salon', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['customer_id', 'date', 'time', 'services'],
            properties: [
                new OA\Property(property: 'customer_id', type: 'integer', example: 2),
                new OA\Property(property: 'date', type: 'string', example: '2026-12-10'),
                new OA\Property(property: 'time', type: 'string', example: '16:00'),
                new OA\Property(
                    property: 'services',
                    type: 'array',
                    description: 'In the order they are done. Each service has its own professional.',
                    items: new OA\Items(properties: [
                        new OA\Property(property: 'service_id', type: 'integer', example: 1),
                        new OA\Property(property: 'staff_id', type: 'integer', example: 3),
                    ], type: 'object')
                ),
            ]
        )),
        responses: [new OA\Response(response: 200, description: 'Price breakdown'), new OA\Response(response: 422, description: 'Validation / availability error')]
    )]
    public function preview(Request $request, int $salon)
    {
        $salon = $this->salon($request, $salon);
        $data  = $request->validate($this->bookingRules());

        $client = $this->client($salon, $data['customer_id']);
        $start  = Carbon::createFromFormat('Y-m-d H:i', $data['date'] . ' ' . $data['time']);
        $plan   = $this->svc->plan($salon, $start, $data['services']);

        return response()->json([
            'status' => true,
            'data'   => [
                'client'     => $this->clientArray($client),
                'date'       => $data['date'],
                'start_time' => $plan['starts_at']->format('H:i'),
                'end_time'   => $plan['ends_at']->format('H:i'),
                'items'      => array_map(fn ($i) => [
                    'service_id'       => $i['salon_service_id'],
                    'service_name'     => $i['service_name'],
                    'for_whom'         => $i['for_whom'],
                    'duration_minutes' => $i['duration_minutes'],
                    'price'            => $i['price'],
                    'discount'         => $i['discount'],
                    'offer_label'      => $i['offer_label'],
                    'start_time'       => $i['starts_at']->format('H:i'),
                    'end_time'         => $i['ends_at']->format('H:i'),
                    'staff'            => $i['staff'],
                ], $plan['items']),
                'subtotal'   => $plan['subtotal'],
                'discount'   => $plan['discount'],
                'tax'        => $plan['tax'],
                'total'      => $plan['total'],
            ],
        ]);
    }

    #[OA\Post(
        path: '/api/partner/salons/{salon}/bookings',
        operationId: 'partnerBookingCreate',
        tags: ['Partner Bookings'],
        summary: 'Confirm Booking: creates a manual booking (status = confirmed)',
        security: [['bearerAuth' => []]],
        parameters: [new OA\Parameter(name: 'salon', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['customer_id', 'date', 'time', 'services'],
            properties: [
                new OA\Property(property: 'customer_id', type: 'integer', example: 2),
                new OA\Property(property: 'date', type: 'string', example: '2026-12-10'),
                new OA\Property(property: 'time', type: 'string', example: '16:00'),
                new OA\Property(
                    property: 'services',
                    type: 'array',
                    items: new OA\Items(properties: [
                        new OA\Property(property: 'service_id', type: 'integer', example: 1),
                        new OA\Property(property: 'staff_id', type: 'integer', example: 3),
                    ], type: 'object')
                ),
            ]
        )),
        responses: [
            new OA\Response(response: 201, description: 'Booking confirmed'),
            new OA\Response(response: 422, description: 'Validation / availability error (someone may have taken the slot)'),
        ]
    )]
    public function store(Request $request, int $salon)
    {
        $salon = $this->salon($request, $salon);
        $data  = $request->validate($this->bookingRules());

        $this->client($salon, $data['customer_id']);

        $start = Carbon::createFromFormat('Y-m-d H:i', $data['date'] . ' ' . $data['time']);

        $booking = DB::transaction(function () use ($request, $salon, $data, $start) {
            // re-checks availability with the staff rows locked, so two taps / two phones cannot double book
            $plan = $this->svc->plan($salon, $start, $data['services'], null, true);

            $booking = Booking::create([
                'salon_id'     => $salon->id,
                'customer_id'  => $data['customer_id'],
                'source'       => Booking::SOURCE_MANUAL,
                'status'       => Booking::STATUS_CONFIRMED,
                'booking_date' => $start->toDateString(),
                'starts_at'    => $plan['starts_at'],
                'ends_at'      => $plan['ends_at'],
                'subtotal'     => $plan['subtotal'],
                'discount'     => $plan['discount'],
                'tax'          => $plan['tax'],
                'total'        => $plan['total'],
                'created_by'   => $request->user()->id,
                'accepted_at'  => now(),
            ]);

            $booking->items()->createMany(array_map(
                fn ($i) => Arr::except($i, ['staff']),
                $plan['items']
            ));

            return $booking;
        });

        return response()->json([
            'status'  => true,
            'message' => 'Booking confirmed',
            'data'    => $this->format($booking->fresh(['customer', 'items.staff']), true),
        ], 201);
    }

    /* ------------------------------------------------------------------
     | List and detail
     * ------------------------------------------------------------------ */

    #[OA\Get(
        path: '/api/partner/salons/{salon}/bookings',
        operationId: 'partnerBookingList',
        tags: ['Partner Bookings'],
        summary: 'All Bookings. tab: all | new (pending) | upcoming (confirmed) | completed | cancelled',
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'salon', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'date', in: 'query', required: false, description: 'Selected date from the date strip', schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\Parameter(name: 'tab', in: 'query', required: false, schema: new OA\Schema(type: 'string', enum: ['all', 'new', 'upcoming', 'completed', 'cancelled'])),
            new OA\Parameter(name: 'per_page', in: 'query', required: false, schema: new OA\Schema(type: 'integer', example: 20)),
        ],
        responses: [new OA\Response(response: 200, description: 'Bookings')]
    )]
    public function index(Request $request, int $salon)
    {
        $salon = $this->salon($request, $salon);

        $request->validate([
            'date'     => 'nullable|date_format:Y-m-d',
            'tab'      => 'nullable|in:all,new,upcoming,completed,cancelled',
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);

        $q = Booking::with(['customer', 'items'])->where('salon_id', $salon->id);

        if ($request->filled('date')) {
            $q->whereDate('booking_date', $request->date);
        }

        $status = ['new' => 'pending', 'upcoming' => 'confirmed', 'completed' => 'completed', 'cancelled' => 'cancelled'][$request->input('tab', 'all')] ?? null;
        if ($status) {
            $q->where('status', $status);
        }

        $page = $q->orderBy('starts_at')->paginate((int) $request->input('per_page', 20));

        return response()->json([
            'status' => true,
            'data'   => $page->getCollection()->map(fn ($b) => $this->format($b))->values(),
            'meta'   => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    #[OA\Get(
        path: '/api/partner/salons/{salon}/bookings/{booking}',
        operationId: 'partnerBookingShow',
        tags: ['Partner Bookings'],
        summary: 'Booking detail (items, price breakdown, payment, cancellation, ratings, allowed actions)',
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'salon', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'booking', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [new OA\Response(response: 200, description: 'Booking'), new OA\Response(response: 404, description: 'Not found')]
    )]
    public function show(Request $request, int $salon, int $booking)
    {
        $salon   = $this->salon($request, $salon);
        $booking = $this->find($salon, $booking);

        return $booking
            ? response()->json(['status' => true, 'data' => $this->format($booking, true)])
            : $this->notFound();
    }

    /* ------------------------------------------------------------------
     | Accept / Complete / Cancel / Delete / Rate
     * ------------------------------------------------------------------ */

    #[OA\Post(
        path: '/api/partner/salons/{salon}/bookings/{booking}/accept',
        operationId: 'partnerBookingAccept',
        tags: ['Partner Bookings'],
        summary: 'Accept an online booking request (pending to confirmed)',
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'salon', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'booking', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [new OA\Response(response: 200, description: 'Accepted'), new OA\Response(response: 409, description: 'Not pending')]
    )]
    public function accept(Request $request, int $salon, int $booking)
    {
        $salon   = $this->salon($request, $salon);
        $booking = $this->find($salon, $booking);

        if (!$booking) {
            return $this->notFound();
        }
        if ($booking->status !== Booking::STATUS_PENDING) {
            return response()->json(['status' => false, 'message' => 'Only new booking requests can be accepted.'], 409);
        }

        $booking->update(['status' => Booking::STATUS_CONFIRMED, 'accepted_at' => now()]);

        return response()->json(['status' => true, 'message' => 'Booking accepted', 'data' => $this->format($booking, true)]);
    }

    #[OA\Post(
        path: '/api/partner/salons/{salon}/bookings/{booking}/complete',
        operationId: 'partnerBookingComplete',
        tags: ['Partner Bookings'],
        summary: 'Mark As Complete (upcoming to completed, payment recorded)',
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'salon', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'booking', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['payment_method'],
            properties: [new OA\Property(property: 'payment_method', type: 'string', enum: ['cash', 'upi', 'card', 'online'], example: 'cash')]
        )),
        responses: [new OA\Response(response: 200, description: 'Completed'), new OA\Response(response: 409, description: 'Not upcoming')]
    )]
    public function complete(Request $request, int $salon, int $booking)
    {
        $salon   = $this->salon($request, $salon);
        $booking = $this->find($salon, $booking);

        if (!$booking) {
            return $this->notFound();
        }

        if ($booking->status !== Booking::STATUS_CONFIRMED) {
            return response()->json(['status' => false, 'message' => 'Only upcoming bookings can be marked as complete.'], 409);
        }

        $data = $request->validate(
            ['payment_method' => 'required|in:cash,upi,card,online'],
            ['payment_method.required' => 'Please select Payment method', 'payment_method.in' => 'Please select Payment method']
        );

        if ($booking->items->contains(fn ($i) => !$i->salon_staff_id)) {
            throw ValidationException::withMessages(['items' => ['Please select professional for all services.']]);
        }

        $booking->update([
            'status'         => Booking::STATUS_COMPLETED,
            'completed_at'   => now(),
            'payment_method' => $data['payment_method'],
            'paid_at'        => now(),
        ]);

        return response()->json([
            'status'  => true,
            'message' => 'Booking has been completed',
            'data'    => $this->format($booking->fresh(['customer', 'items.staff']), true),
        ]);
    }

    #[OA\Post(
        path: '/api/partner/salons/{salon}/bookings/{booking}/cancel',
        operationId: 'partnerBookingCancel',
        tags: ['Partner Bookings'],
        summary: 'Cancel a booking. Allowed reasons are in the booking detail (cancel_reasons)',
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'salon', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'booking', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['reason'],
            properties: [
                new OA\Property(property: 'reason', type: 'string', example: 'Staff unavailable'),
                new OA\Property(property: 'other_reason', type: 'string', nullable: true, description: 'Required when reason = Other', example: 'Personal reasons'),
            ]
        )),
        responses: [
            new OA\Response(response: 200, description: 'Cancelled'),
            new OA\Response(response: 409, description: 'Cannot be cancelled'),
            new OA\Response(response: 422, description: 'Invalid reason'),
        ]
    )]
    public function cancel(Request $request, int $salon, int $booking)
    {
        $salon   = $this->salon($request, $salon);
        $booking = $this->find($salon, $booking);

        if (!$booking) {
            return $this->notFound();
        }

        if (!in_array($booking->status, [Booking::STATUS_PENDING, Booking::STATUS_CONFIRMED], true)) {
            return response()->json(['status' => false, 'message' => 'This booking cannot be cancelled.'], 409);
        }

        $allowed = $booking->status === Booking::STATUS_PENDING
            ? self::CANCEL_REASONS_PENDING
            : self::CANCEL_REASONS_ACCEPTED;

        $data = $request->validate([
            'reason'       => ['required', 'string', \Illuminate\Validation\Rule::in($allowed)],
            'other_reason' => 'required_if:reason,Other|nullable|string|max:255',
        ]);

        $booking->update([
            'status'        => Booking::STATUS_CANCELLED,
            'cancelled_by'  => 'salon',
            'cancel_reason' => $data['reason'] === 'Other' ? trim($data['other_reason']) : $data['reason'],
            'cancelled_at'  => now(),
        ]);

        return response()->json(['status' => true, 'message' => 'Booking cancelled successfully', 'data' => $this->format($booking, true)]);
    }

    #[OA\Delete(
        path: '/api/partner/salons/{salon}/bookings/{booking}',
        operationId: 'partnerBookingDelete',
        tags: ['Partner Bookings'],
        summary: 'Delete a MANUAL booking permanently',
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'salon', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'booking', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Booking deleted successfully'),
            new OA\Response(response: 403, description: 'Only manual bookings can be deleted'),
        ]
    )]
    public function destroy(Request $request, int $salon, int $booking)
    {
        $salon   = $this->salon($request, $salon);
        $booking = $this->find($salon, $booking);

        if (!$booking) {
            return $this->notFound();
        }

        if ($booking->source !== Booking::SOURCE_MANUAL) {
            return response()->json(['status' => false, 'message' => 'Only manual bookings can be deleted. Cancel this booking instead.'], 403);
        }

        DB::transaction(function () use ($booking) {
            $booking->items()->delete();
            $booking->delete();
        });

        return response()->json(['status' => true, 'message' => 'Booking deleted successfully']);
    }

    #[OA\Post(
        path: '/api/partner/salons/{salon}/bookings/{booking}/ratings',
        operationId: 'partnerBookingRate',
        tags: ['Partner Bookings'],
        summary: 'Give ratings for a completed MANUAL booking (walk-in client). Every service must be rated',
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'salon', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'booking', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['ratings'],
            properties: [
                new OA\Property(
                    property: 'ratings',
                    type: 'array',
                    items: new OA\Items(properties: [
                        new OA\Property(property: 'item_id', type: 'integer', example: 11),
                        new OA\Property(property: 'rating', type: 'integer', minimum: 1, maximum: 5, example: 5),
                    ], type: 'object')
                ),
                new OA\Property(property: 'review', type: 'string', nullable: true, example: 'Fantastic experience!'),
            ]
        )),
        responses: [
            new OA\Response(response: 200, description: 'Rated'),
            new OA\Response(response: 409, description: 'Not allowed / already rated'),
            new OA\Response(response: 422, description: 'Rating required for all completed services'),
        ]
    )]
    public function rate(Request $request, int $salon, int $booking)
    {
        $salon   = $this->salon($request, $salon);
        $booking = $this->find($salon, $booking);

        if (!$booking) {
            return $this->notFound();
        }

        if ($booking->source !== Booking::SOURCE_MANUAL
            || $booking->status !== Booking::STATUS_COMPLETED
            || $booking->rated_at) {
            return response()->json(['status' => false, 'message' => 'Ratings cannot be added to this booking.'], 409);
        }

        $data = $request->validate([
            'ratings'           => 'required|array|min:1',
            'ratings.*.item_id' => 'required|integer|distinct',
            'ratings.*.rating'  => 'required|integer|between:1,5',
            'review'            => 'nullable|string|max:1000',
        ]);

        $sent = collect($data['ratings'])->pluck('rating', 'item_id');
        $ids  = $booking->items->pluck('id');

        if ($sent->keys()->sort()->values()->all() !== $ids->sort()->values()->all()) {
            throw ValidationException::withMessages(['ratings' => ['Rating required for all completed services.']]);
        }

        DB::transaction(function () use ($booking, $sent, $data) {
            foreach ($booking->items as $item) {
                $item->update(['rating' => (int) $sent[$item->id]]);
            }

            $booking->update([
                'review'   => isset($data['review']) ? trim($data['review']) : null,
                'rated_at' => now(),
            ]);
        });

        return response()->json([
            'status'  => true,
            'message' => 'Thank you for your feedback',
            'data'    => $this->format($booking->fresh(['customer', 'items.staff']), true),
        ]);
    }

    /* ------------------------------------------------------------------
     | Checkout (Mark As Complete): change professional, add / remove service, salon discount
     * ------------------------------------------------------------------ */

    /** Upcoming booking for editing, or an error response. */
    private function editable(Salon $salon, int $id)
    {
        $booking = $this->find($salon, $id);

        if (!$booking) {
            return $this->notFound();
        }

        if ($booking->status !== Booking::STATUS_CONFIRMED) {
            return response()->json(['status' => false, 'message' => 'Only upcoming bookings can be edited.'], 409);
        }

        return $booking;
    }

    private function edited(Booking $booking, string $message)
    {
        return response()->json([
            'status'  => true,
            'message' => $message,
            'data'    => $this->format($booking->fresh(['customer', 'items.staff']), true),
        ]);
    }

    #[OA\Get(
        path: '/api/partner/salons/{salon}/bookings/{booking}/available-services',
        operationId: 'partnerBookingAvailableServices',
        tags: ['Partner Bookings'],
        summary: 'Add Service popup: services that are NOT already in this booking',
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'salon', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'booking', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [new OA\Response(response: 200, description: 'categories + services')]
    )]
    public function availableServices(Request $request, int $salon, int $booking)
    {
        $salon   = $this->salon($request, $salon);
        $booking = $this->find($salon, $booking);

        if (!$booking) {
            return $this->notFound();
        }

        $services = SalonService::with('category')
            ->where('salon_id', $salon->id)
            ->where('is_active', true)
            ->whereNotIn('id', $booking->items->pluck('salon_service_id'))
            ->orderBy('name')
            ->get();

        return response()->json([
            'status' => true,
            'data'   => [
                'categories' => $services->pluck('category')->filter()->unique('id')
                    ->map(fn ($c) => ['id' => $c->id, 'name' => $c->name])->values(),
                'services'   => $services->map(fn ($s) => [
                    'id'               => $s->id,
                    'name'             => $s->name,
                    'for_whom'         => $s->for_whom,
                    'duration_minutes' => (int) $s->duration_minutes,
                    'price'            => (float) $s->price,
                    'cover_image'      => $this->svc->url($s->cover_image),
                    'category_id'      => $s->salon_category_id,
                    'category'         => $s->category?->name,
                ])->values(),
            ],
        ]);
    }

    #[OA\Post(
        path: '/api/partner/salons/{salon}/bookings/{booking}/services',
        operationId: 'partnerBookingAddServices',
        tags: ['Partner Bookings'],
        summary: 'Apply Services: adds services to an upcoming booking.',
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'salon', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'booking', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['service_ids'],
            properties: [new OA\Property(property: 'service_ids', type: 'array', items: new OA\Items(type: 'integer'), example: [4, 5])]
        )),
        responses: [
            new OA\Response(response: 200, description: 'Services added successfully'),
            new OA\Response(response: 409, description: 'Booking is not upcoming'),
            new OA\Response(response: 422, description: 'Service not available / already in the booking'),
        ]
    )]
    public function addServices(Request $request, int $salon, int $booking)
    {
        $salon   = $this->salon($request, $salon);
        $booking = $this->editable($salon, $booking);

        if ($booking instanceof \Illuminate\Http\JsonResponse) {
            return $booking;
        }

        $request->merge(['service_ids' => $this->ids($request->input('service_ids'))]);

        $data = $request->validate([
            'service_ids'   => 'required|array|min:1',
            'service_ids.*' => 'integer|distinct',
        ]);

        $services = SalonService::where('salon_id', $salon->id)
            ->where('is_active', true)
            ->whereIn('id', $data['service_ids'])
            ->get()
            ->sortBy(fn ($s) => array_search($s->id, $data['service_ids']))
            ->values();

        $already = $booking->items->pluck('salon_service_id')->all();

        if ($services->count() !== count($data['service_ids']) || $services->pluck('id')->intersect($already)->isNotEmpty()) {
            throw ValidationException::withMessages([
                'service_ids' => ['One of the services is not available or is already in this booking.'],
            ]);
        }

        $offers = $this->svc->activeOffers($salon, $booking->booking_date->copy()->startOfDay());

        DB::transaction(function () use ($booking, $services, $offers) {
            $cursor = $booking->items->max('ends_at')->copy();

            foreach ($services as $svc) {
                $start = $cursor->copy();
                $end   = $start->copy()->addMinutes((int) $svc->duration_minutes);
                $offer = $this->svc->bestOffer($offers, $svc, (float) $svc->price);

                $booking->items()->create([
                    'salon_service_id' => $svc->id,
                    'salon_staff_id'   => null, // "Please Select Professional" before checkout
                    'service_name'     => $svc->name,
                    'for_whom'         => $svc->for_whom,
                    'duration_minutes' => (int) $svc->duration_minutes,
                    'price'            => (float) $svc->price,
                    'discount'         => $offer['discount'],
                    'offer_id'         => $offer['offer_id'],
                    'offer_label'      => $offer['offer_label'],
                    'starts_at'        => $start,
                    'ends_at'          => $end,
                ]);

                $cursor = $end;
            }

            $this->svc->recalculate($booking);
        });

        return $this->edited($booking, 'Services added successfully');
    }

    #[OA\Delete(
        path: '/api/partner/salons/{salon}/bookings/{booking}/items/{item}',
        operationId: 'partnerBookingRemoveItem',
        tags: ['Partner Bookings'],
        summary: 'Remove a service from an upcoming booking',
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'salon', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'booking', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'item', in: 'path', required: true, description: 'items[].id from the booking detail', schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Services removed successfully'),
            new OA\Response(response: 404, description: 'Service not found in this booking'),
            new OA\Response(response: 422, description: 'Last service cannot be removed'),
        ]
    )]
    public function removeItem(Request $request, int $salon, int $booking, int $item)
    {
        $salon   = $this->salon($request, $salon);
        $booking = $this->editable($salon, $booking);

        if ($booking instanceof \Illuminate\Http\JsonResponse) {
            return $booking;
        }

        $row = $booking->items->firstWhere('id', $item);

        if (!$row) {
            return response()->json(['status' => false, 'message' => 'Service not found in this booking.'], 404);
        }

        if ($booking->items->count() <= 1) {
            return response()->json(['status' => false, 'message' => 'A booking must have at least one service.'], 422);
        }

        DB::transaction(function () use ($row, $booking) {
            $row->delete();
            $this->svc->recalculate($booking);
        });

        return $this->edited($booking, 'Services removed successfully');
    }

    #[OA\Get(
        path: '/api/partner/salons/{salon}/bookings/{booking}/items/{item}/staff-options',
        operationId: 'partnerBookingItemStaffOptions',
        tags: ['Partner Bookings'],
        summary: 'staffs Lists',
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'salon', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'booking', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'item', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [new OA\Response(response: 200, description: 'Professionals')]
    )]
    public function itemStaffOptions(Request $request, int $salon, int $booking, int $item)
    {
        $salon   = $this->salon($request, $salon);
        $booking = $this->find($salon, $booking);

        if (!$booking) {
            return $this->notFound();
        }

        $row = $booking->items->firstWhere('id', $item);

        if (!$row) {
            return response()->json(['status' => false, 'message' => 'Service not found in this booking.'], 404);
        }

        $list = SalonStaff::where('salon_id', $salon->id)
            ->with(['services', 'staffRole'])
            ->get()
            ->filter(fn ($st) => $st->services->contains('id', $row->salon_service_id))
            ->sortBy('name')
            ->map(fn ($st) => [
                'id'                   => $st->id,
                'name'                 => $st->name,
                'role'                 => $st->staffRole?->name,
                'photo'                => $this->svc->url($st->photo),
                'status'               => $st->is_active ? 'active' : 'inactive',
                'is_current'           => (int) $st->id === (int) $row->salon_staff_id,
                'selected_by_customer' => (int) $st->id === (int) $row->requested_staff_id,
            ])
            ->values();

        return response()->json(['status' => true, 'data' => $list]);
    }

    #[OA\Post(
        path: '/api/partner/salons/{salon}/bookings/{booking}/items/{item}/staff',
        operationId: 'partnerBookingChangeStaff',
        tags: ['Partner Bookings'],
        summary: 'changes Staffs',
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'salon', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'booking', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'item', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['staff_id'],
            properties: [new OA\Property(property: 'staff_id', type: 'integer', example: 3)]
        )),
        responses: [
            new OA\Response(response: 200, description: 'Professional changed successfully'),
            new OA\Response(response: 422, description: 'Inactive / does not do this service / already booked'),
        ]
    )]
    public function changeStaff(Request $request, int $salon, int $booking, int $item)
    {
        $salon   = $this->salon($request, $salon);
        $booking = $this->editable($salon, $booking);

        if ($booking instanceof \Illuminate\Http\JsonResponse) {
            return $booking;
        }

        $data = $request->validate(['staff_id' => 'required|integer']);

        $row = $booking->items->firstWhere('id', $item);

        if (!$row) {
            return response()->json(['status' => false, 'message' => 'Service not found in this booking.'], 404);
        }

        $staff = SalonStaff::where('salon_id', $salon->id)->with(['workingHours', 'services'])->find($data['staff_id']);

        if (!$staff) {
            throw ValidationException::withMessages(['staff_id' => ['Professional not found.']]);
        }
        if (!$staff->is_active) {
            throw ValidationException::withMessages(['staff_id' => [$this->svc->reasonText('inactive')]]);
        }
        if (!$staff->services->contains('id', $row->salon_service_id)) {
            throw ValidationException::withMessages(['staff_id' => ["{$staff->name} does not perform {$row->service_name}."]]);
        }

        // for a service that is still in the future, the professional must also be free then
        if ($row->starts_at->isFuture()) {
            $date   = $row->starts_at->copy()->startOfDay();
            $busy   = $this->svc->busy([$staff->id], $date, $booking->id);
            $reason = $this->svc->staffReason($staff, $date, $row->starts_at, $row->ends_at, $busy);

            if ($reason) {
                throw ValidationException::withMessages(['staff_id' => [$this->svc->reasonText($reason)]]);
            }
        }

        $row->update(['salon_staff_id' => $staff->id]);

        return $this->edited($booking, 'Professional changed successfully');
    }

    #[OA\Post(
        path: '/api/partner/salons/{salon}/bookings/{booking}/discount',
        operationId: 'partnerBookingSetDiscount',
        tags: ['Partner Bookings'],
        summary: 'Add or edit the salon discount (percentage). Shown as "Discount From Salon"',
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'salon', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'booking', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['percent'],
            properties: [new OA\Property(property: 'percent', type: 'number', example: 4, description: 'Amount = percent of (subtotal - offer discount). See salon_discount_base in the booking detail')]
        )),
        responses: [
            new OA\Response(response: 200, description: 'Discount added / changed successfully'),
            new OA\Response(response: 422, description: 'Invalid percentage'),
        ]
    )]
    public function setDiscount(Request $request, int $salon, int $booking)
    {
        $salon   = $this->salon($request, $salon);
        $booking = $this->editable($salon, $booking);

        if ($booking instanceof \Illuminate\Http\JsonResponse) {
            return $booking;
        }

        $data = $request->validate(['percent' => 'required|numeric|gt:0|max:100']);

        $had = (float) $booking->salon_discount_percent > 0;

        $booking->update(['salon_discount_percent' => round((float) $data['percent'], 2)]);
        $this->svc->recalculate($booking);

        return $this->edited($booking, $had ? 'Discount changed successfully' : 'Discount added successfully');
    }

    #[OA\Delete(
        path: '/api/partner/salons/{salon}/bookings/{booking}/discount',
        operationId: 'partnerBookingRemoveDiscount',
        tags: ['Partner Bookings'],
        summary: 'Remove the salon discount',
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'salon', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'booking', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [new OA\Response(response: 200, description: 'Discount removed successfully')]
    )]
    public function removeDiscount(Request $request, int $salon, int $booking)
    {
        $salon   = $this->salon($request, $salon);
        $booking = $this->editable($salon, $booking);

        if ($booking instanceof \Illuminate\Http\JsonResponse) {
            return $booking;
        }

        $booking->update(['salon_discount_percent' => 0]);
        $this->svc->recalculate($booking);

        return $this->edited($booking, 'Discount removed successfully');
    }
}