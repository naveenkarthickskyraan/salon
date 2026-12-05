<?php

namespace App\Http\Controllers\Api\Customer;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\Customer;
use App\Models\Salon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use OpenApi\Attributes as OA;

class HomeController extends Controller
{
    #[OA\Get(
        path: '/api/customer/home',
        operationId: 'customerHome',
        tags: ['Customer Home'],
        summary: 'Get home categories, top-rated salons, and recently completed salons',
        security: [['sanctum' => []]],
        responses: [new OA\Response(response: 200, description: 'Customer home page data')]
    )]
    public function index(Request $request)
    {
        /** @var Customer $customer */
        $customer = $request->user();
        $lookingFor = $customer->looking_for ?? [];
        $audiences = in_array('everyone', $lookingFor, true) || !$lookingFor
            ? null
            : array_values(array_unique([...$lookingFor, 'everyone']));

        $categories = DB::table('service_categories')
            ->where('is_active', true)
            ->orderBy('sort_order')->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn ($category) => ['id' => $category->id, 'name' => $category->name])
            ->values();

        $topRated = Salon::query()
            ->select('salons.*')
            ->selectSub(DB::table('booking_items as bi')
                ->join('bookings as b', 'b.id', '=', 'bi.booking_id')
                ->selectRaw('AVG(bi.rating)')
                ->whereColumn('b.salon_id', 'salons.id')
                ->whereNotNull('bi.rating'), 'rating')
            ->selectSub(DB::table('booking_items as bi')
                ->join('bookings as b', 'b.id', '=', 'bi.booking_id')
                ->selectRaw('COUNT(bi.id)')
                ->whereColumn('b.salon_id', 'salons.id')
                ->whereNotNull('bi.rating'), 'rating_count')
            ->selectSub(DB::table('bookings as b')
                ->selectRaw('COUNT(b.id)')
                ->whereColumn('b.salon_id', 'salons.id')
                ->whereNotNull('b.review')->where('b.review', '<>', ''), 'review_count')
            ->whereHas('services', fn ($services) => $services->where('is_active', true)
                ->when($audiences, fn ($query) => $query->whereIn('for_whom', $audiences)))
            ->with('coverImages')
            ->orderByRaw('rating IS NULL')
            ->orderByDesc('rating')->orderByDesc('rating_count')->orderBy('business_name')
            ->limit(10)->get()
            ->map(fn (Salon $salon) => $this->salonCard($salon, [
                'rating' => $salon->rating === null ? null : round((float) $salon->rating, 1),
                'rating_count' => (int) $salon->rating_count,
                'review_count' => (int) $salon->review_count,
            ]))->values();

        $visitAgain = Booking::with('salon.coverImages')
            ->where('customer_id', $customer->id)
            ->where('status', Booking::STATUS_COMPLETED)
            ->orderByDesc('booking_date')->orderByDesc('starts_at')
            ->limit(50)->get()
            ->pluck('salon')->filter()->unique('id')->take(10)
            ->map(fn (Salon $salon) => $this->salonCard($salon))->values();

        return response()->json([
            'status' => true,
            'data' => [
                'looking_for' => $lookingFor,
                'categories' => $categories,
                'top_rated_salons' => $topRated,
                'visit_again' => $visitAgain,
            ],
        ]);
    }

    #[OA\Get(
        path: '/api/customer/salons/{salon}/reviews',
        operationId: 'customerSalonReviews',
        tags: ['Customer Home'],
        summary: 'Get salon rating summary and customer reviews',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'salon', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'per_page', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 50)),
        ],
        responses: [new OA\Response(response: 200, description: 'Salon rating summary and review list'), new OA\Response(response: 404, description: 'Salon not found')]
    )]
    public function reviews(Request $request, int $salon)
    {
        Salon::findOrFail($salon);
        $request->validate(['per_page' => 'nullable|integer|between:1,50']);

        $ratings = DB::table('booking_items as bi')
            ->join('bookings as b', 'b.id', '=', 'bi.booking_id')
            ->where('b.salon_id', $salon)
            ->whereNotNull('bi.rating');
        $summary = (clone $ratings)->selectRaw('AVG(bi.rating) AS average_rating, COUNT(bi.id) AS total_ratings')->first();
        $distributionRows = (clone $ratings)->select('bi.rating')->selectRaw('COUNT(bi.id) AS count')
            ->groupBy('bi.rating')->get()->keyBy('rating');

        $page = Booking::with(['customer', 'items'])
            ->where('salon_id', $salon)
            ->where('status', Booking::STATUS_COMPLETED)
            ->whereNotNull('review')->where('review', '<>', '')
            ->orderByDesc('rated_at')->orderByDesc('id')
            ->paginate($request->integer('per_page', 20));

        return response()->json([
            'status' => true,
            'data' => [
                'summary' => [
                    'average_rating' => $summary->average_rating === null ? null : round((float) $summary->average_rating, 1),
                    'total_ratings' => (int) $summary->total_ratings,
                    'total_reviews' => (int) $page->total(),
                    'rating_distribution' => collect(range(1, 5))->mapWithKeys(fn ($rating) => [
                        (string) $rating => (int) ($distributionRows->get($rating)->count ?? 0),
                    ]),
                ],
                'reviews' => $page->getCollection()->map(fn (Booking $booking) => [
                    'booking_id' => $booking->id,
                    'customer' => [
                        'name' => $booking->customer?->name,
                        'photo_url' => $booking->customer?->photo ? Storage::disk('public')->url($booking->customer->photo) : null,
                    ],
                    'rating' => $booking->items->whereNotNull('rating')->isEmpty()
                        ? null
                        : round((float) $booking->items->whereNotNull('rating')->avg('rating'), 1),
                    'service_ratings' => $booking->items->map(fn ($item) => [
                        'service_name' => $item->service_name,
                        'rating' => $item->rating === null ? null : (int) $item->rating,
                    ])->values(),
                    'review' => $booking->review,
                    'created_at' => $booking->rated_at?->toIso8601String(),
                ])->values(),
            ],
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    private function salonCard(Salon $salon, array $metrics = []): array
    {
        return [
            'id' => $salon->id,
            'name' => $salon->business_name,
            'business_type' => $salon->business_type,
            'city' => $salon->city,
            'locality' => $salon->locality,
            'address' => trim(implode(', ', array_filter([$salon->address_line, $salon->locality, $salon->city, $salon->state]))),
            'latitude' => $salon->latitude,
            'longitude' => $salon->longitude,
            'cover_images' => $salon->coverImages->map(fn ($image) => Storage::disk('public')->url($image->image_path))->values(),
            'rating' => $metrics['rating'] ?? null,
            'rating_count' => $metrics['rating_count'] ?? 0,
            'review_count' => $metrics['review_count'] ?? 0,
        ];
    }
}
