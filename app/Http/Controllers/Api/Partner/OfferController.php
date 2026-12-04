<?php

namespace App\Http\Controllers\Api\Partner;

use App\Http\Controllers\Controller;
use App\Models\Offer;
use App\Models\Partner;
use App\Models\Salon;
use App\Models\SalonService;
use App\Services\BookingService;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
use OpenApi\Attributes as OA;

/** Offers of one salon (owner only). Offers are applied automatically to bookings (see BookingService). */
class OfferController extends Controller
{
    public function __construct(private BookingService $svc)
    {
    }

    /* ------------------------------------------------------------------
     | Helpers
     * ------------------------------------------------------------------ */

    private function salon(Request $request, int $id): Salon
    {
        $user  = $request->user();
        $salon = Salon::find($id);

        abort_unless(
            $salon && $user->role === Partner::ROLE_OWNER && (int) $salon->partner_id === (int) $user->id,
            404,
            'Salon not found'
        );

        return $salon;
    }

    private function find(Salon $salon, int $id): ?Offer
    {
        return Offer::where('salon_id', $salon->id)->find($id);
    }

    private function notFound()
    {
        return response()->json(['status' => false, 'message' => 'Offer not found.'], 404);
    }

    /** categories that have services in this salon: id, name, services_count */
    private function categories(Salon $salon): Collection
    {
        return SalonService::with('category')
            ->where('salon_id', $salon->id)
            ->where('is_active', true)
            ->get()
            ->groupBy('salon_category_id')
            ->map(fn ($g) => [
                'id'             => (int) $g->first()->salon_category_id,
                'name'           => $g->first()->category?->name,
                'services_count' => $g->count(),
            ])
            ->sortBy('name')
            ->values();
    }

    private function serviceRow(SalonService $s): array
    {
        return [
            'id'               => $s->id,
            'name'             => $s->name,
            'for_whom'         => $s->for_whom,
            'duration_minutes' => (int) $s->duration_minutes,
            'price'            => (float) $s->price,
            'cover_image'      => $this->svc->url($s->cover_image),
            'category_id'      => $s->salon_category_id,
            'category'         => $s->category?->name,
        ];
    }

    private function format(Offer $o, Collection $cats, Collection $services): array
    {
        $ids = array_map('intval', $o->target_ids ?? []);

        return [
            'id'        => $o->id,
            'name'      => $o->name,
            'type'      => $o->type,
            'value'     => (float) $o->value,
            'label'     => $o->label(),
            'starts_on' => $o->starts_on->toDateString(),
            'ends_on'   => $o->ends_on->toDateString(),
            'status'    => $o->status(),
            'is_active' => (bool) $o->is_active,
            'applied_to' => [
                'type'       => $o->apply_to,
                'label'      => ['all' => 'All Services', 'category' => 'Specific Category', 'service' => 'Specific Services'][$o->apply_to] ?? '',
                'categories' => $o->apply_to === Offer::APPLY_CATEGORY ? $cats->whereIn('id', $ids)->values() : [],
                'services'   => $o->apply_to === Offer::APPLY_SERVICE
                    ? collect($ids)->map(fn ($id) => $services->get($id))->filter()->map(fn ($s) => $this->serviceRow($s))->values()
                    : [],
            ],
        ];
    }

    private function validated(Request $request, Salon $salon, bool $create): array
    {
        $flat = $request->input('type') === Offer::TYPE_FLAT;

        $validator = Validator::make($request->all(), [
            'name'           => 'required|string|max:100',
            'type'           => 'required|in:discount,flat',
            'value'          => $flat ? ['required', 'numeric', 'min:1', 'max:100000'] : ['required', 'numeric', 'gt:0', 'max:100'],
            'starts_on'      => array_merge(['required', 'date_format:Y-m-d'], $create ? ['after_or_equal:today'] : []),
            'ends_on'        => 'required|date_format:Y-m-d|after_or_equal:starts_on',
            'apply_to'       => 'required|in:all,category,service',
            'category_ids'   => 'required_if:apply_to,category|nullable|array|min:1',
            'category_ids.*' => 'integer|distinct',
            'service_ids'    => 'required_if:apply_to,service|nullable|array|min:1',
            'service_ids.*'  => 'integer|distinct',
        ], [
            'name.required'               => 'Enter the offer name.',
            'value.required'              => $flat ? 'Enter the flat amount.' : 'Enter the percentage.',
            'value.max'                   => $flat ? 'Flat amount is too high.' : 'Percentage cannot be more than 100.',
            'starts_on.after_or_equal'    => 'Start date cannot be in the past.',
            'ends_on.after_or_equal'      => 'End date must be on or after the start date.',
            'category_ids.required_if'    => 'Select at least one category.',
            'service_ids.required_if'     => 'Select at least one service.',
        ]);

        // the selected categories / services must belong to this salon
        $validator->after(function ($v) use ($request, $salon) {
            if ($v->errors()->isNotEmpty()) {
                return;
            }

            if ($request->apply_to === Offer::APPLY_CATEGORY) {
                $ids   = array_map('intval', $request->category_ids);
                $valid = SalonService::where('salon_id', $salon->id)->whereIn('salon_category_id', $ids)
                    ->distinct()->pluck('salon_category_id')->count();

                if ($valid !== count($ids)) {
                    $v->errors()->add('category_ids', 'One of the selected categories does not belong to this salon.');
                }
            }

            if ($request->apply_to === Offer::APPLY_SERVICE) {
                $ids   = array_map('intval', $request->service_ids);
                $valid = SalonService::where('salon_id', $salon->id)->whereIn('id', $ids)->count();

                if ($valid !== count($ids)) {
                    $v->errors()->add('service_ids', 'One of the selected services does not belong to this salon.');
                }
            }
        });

        $data = $validator->validate();

        $data['target_ids'] = match ($data['apply_to']) {
            Offer::APPLY_CATEGORY => array_map('intval', $data['category_ids']),
            Offer::APPLY_SERVICE  => array_map('intval', $data['service_ids']),
            default               => null,
        };

        unset($data['category_ids'], $data['service_ids']);

        return $data;
    }

    /* ------------------------------------------------------------------
     | Create form options
     * ------------------------------------------------------------------ */

    #[OA\Get(
        path: '/api/partner/salons/{salon}/offers/options',
        operationId: 'partnerOfferOptions',
        tags: ['Partner Offers'],
        summary: 'Create offer form: categories (with services count) and services to pick from',
        security: [['bearerAuth' => []]],
        parameters: [new OA\Parameter(name: 'salon', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [new OA\Response(response: 200, description: 'categories + services')]
    )]
    public function options(Request $request, int $salon)
    {
        $salon = $this->salon($request, $salon);

        $services = SalonService::with('category')->where('salon_id', $salon->id)->where('is_active', true)->orderBy('name')->get();

        return response()->json([
            'status' => true,
            'data'   => [
                'categories' => $this->categories($salon),
                'services'   => $services->map(fn ($s) => $this->serviceRow($s))->values(),
            ],
        ]);
    }

    /* ------------------------------------------------------------------
     | List / detail
     * ------------------------------------------------------------------ */

    #[OA\Get(
        path: '/api/partner/salons/{salon}/offers',
        operationId: 'partnerOfferList',
        tags: ['Partner Offers'],
        summary: 'Offers list. status: all | active | expired | inactive | upcoming',
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'salon', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'status', in: 'query', required: false, schema: new OA\Schema(type: 'string', enum: ['all', 'active', 'expired', 'inactive', 'upcoming'])),
        ],
        responses: [new OA\Response(response: 200, description: 'Offers')]
    )]
    public function index(Request $request, int $salon)
    {
        $salon = $this->salon($request, $salon);

        $request->validate(['status' => 'nullable|in:all,active,expired,inactive,upcoming']);

        $cats     = $this->categories($salon);
        $services = SalonService::with('category')->where('salon_id', $salon->id)->get()->keyBy('id');
        $status   = $request->input('status', 'all');

        $offers = Offer::where('salon_id', $salon->id)->latest('id')->get()
            ->filter(fn ($o) => $status === 'all' || $o->status() === $status)
            ->map(fn ($o) => $this->format($o, $cats, $services))
            ->values();

        return response()->json(['status' => true, 'data' => $offers]);
    }

    #[OA\Get(
        path: '/api/partner/salons/{salon}/offers/{offer}',
        operationId: 'partnerOfferShow',
        tags: ['Partner Offers'],
        summary: 'Offer detail',
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'salon', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'offer', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [new OA\Response(response: 200, description: 'Offer'), new OA\Response(response: 404, description: 'Not found')]
    )]
    public function show(Request $request, int $salon, int $offer)
    {
        $salon = $this->salon($request, $salon);
        $offer = $this->find($salon, $offer);

        if (!$offer) {
            return $this->notFound();
        }

        return response()->json([
            'status' => true,
            'data'   => $this->format(
                $offer,
                $this->categories($salon),
                SalonService::with('category')->where('salon_id', $salon->id)->get()->keyBy('id')
            ),
        ]);
    }

    /* ------------------------------------------------------------------
     | Create / update / status / delete
     * ------------------------------------------------------------------ */

    #[OA\Post(
        path: '/api/partner/salons/{salon}/offers',
        operationId: 'partnerOfferCreate',
        tags: ['Partner Offers'],
        summary: 'Create Offer. type discount = percentage, flat = flat amount off each service',
        security: [['bearerAuth' => []]],
        parameters: [new OA\Parameter(name: 'salon', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['name', 'type', 'value', 'starts_on', 'ends_on', 'apply_to'],
            properties: [
                new OA\Property(property: 'name', type: 'string', example: 'Year Ending Special Offer'),
                new OA\Property(property: 'type', type: 'string', enum: ['discount', 'flat'], example: 'discount'),
                new OA\Property(property: 'value', type: 'number', example: 10, description: 'discount: percentage (1 to 100). flat: amount in rupees'),
                new OA\Property(property: 'starts_on', type: 'string', example: '2026-12-10'),
                new OA\Property(property: 'ends_on', type: 'string', example: '2026-12-31'),
                new OA\Property(property: 'apply_to', type: 'string', enum: ['all', 'category', 'service'], example: 'all'),
                new OA\Property(property: 'category_ids', type: 'array', nullable: true, description: 'Required when apply_to = category', items: new OA\Items(type: 'integer')),
                new OA\Property(property: 'service_ids', type: 'array', nullable: true, description: 'Required when apply_to = service', items: new OA\Items(type: 'integer')),
            ]
        )),
        responses: [
            new OA\Response(response: 201, description: 'New offer created successfully'),
            new OA\Response(response: 422, description: 'Validation error'),
        ]
    )]
    public function store(Request $request, int $salon)
    {
        $salon = $this->salon($request, $salon);
        $data  = $this->validated($request, $salon, true);

        $offer = Offer::create($data + ['salon_id' => $salon->id, 'is_active' => true]);

        return response()->json([
            'status'  => true,
            'message' => 'New offer created successfully',
            'data'    => $this->format($offer, $this->categories($salon), SalonService::with('category')->where('salon_id', $salon->id)->get()->keyBy('id')),
        ], 201);
    }

    #[OA\Post(
        path: '/api/partner/salons/{salon}/offers/{offer}',
        operationId: 'partnerOfferUpdate',
        tags: ['Partner Offers'],
        summary: 'Edit an offer (send the full form, same body as create)',
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'salon', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'offer', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['name', 'type', 'value', 'starts_on', 'ends_on', 'apply_to'],
            properties: [
                new OA\Property(property: 'name', type: 'string', example: 'Year Ending Special Offer'),
                new OA\Property(property: 'type', type: 'string', enum: ['discount', 'flat'], example: 'flat'),
                new OA\Property(property: 'value', type: 'number', example: 200),
                new OA\Property(property: 'starts_on', type: 'string', example: '2026-12-10'),
                new OA\Property(property: 'ends_on', type: 'string', example: '2026-12-31'),
                new OA\Property(property: 'apply_to', type: 'string', enum: ['all', 'category', 'service'], example: 'service'),
                new OA\Property(property: 'category_ids', type: 'array', nullable: true, items: new OA\Items(type: 'integer')),
                new OA\Property(property: 'service_ids', type: 'array', nullable: true, items: new OA\Items(type: 'integer')),
            ]
        )),
        responses: [new OA\Response(response: 200, description: 'Offer updated'), new OA\Response(response: 404, description: 'Not found')]
    )]
    public function update(Request $request, int $salon, int $offer)
    {
        $salon = $this->salon($request, $salon);
        $offer = $this->find($salon, $offer);

        if (!$offer) {
            return $this->notFound();
        }

        $offer->update($this->validated($request, $salon, false));

        return response()->json([
            'status'  => true,
            'message' => 'Offer updated successfully',
            'data'    => $this->format($offer->fresh(), $this->categories($salon), SalonService::with('category')->where('salon_id', $salon->id)->get()->keyBy('id')),
        ]);
    }

    #[OA\Patch(
        path: '/api/partner/salons/{salon}/offers/{offer}/status',
        operationId: 'partnerOfferStatus',
        tags: ['Partner Offers'],
        summary: 'Activate / deactivate an offer',
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'salon', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'offer', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['is_active'],
            properties: [new OA\Property(property: 'is_active', type: 'boolean', example: false)]
        )),
        responses: [
            new OA\Response(response: 200, description: 'Status changed'),
            new OA\Response(response: 422, description: 'Expired offers cannot be activated'),
        ]
    )]
    public function status(Request $request, int $salon, int $offer)
    {
        $salon = $this->salon($request, $salon);
        $offer = $this->find($salon, $offer);

        if (!$offer) {
            return $this->notFound();
        }

        $data = $request->validate(['is_active' => 'required|boolean']);

        if ($data['is_active'] && $offer->status() === 'expired') {
            return response()->json([
                'status'  => false,
                'message' => 'Expired offers cannot be activated. Edit the validity dates first.',
            ], 422);
        }

        $offer->update(['is_active' => $data['is_active']]);

        return response()->json([
            'status'  => true,
            'message' => $data['is_active'] ? 'Offer activated successfully' : 'Offer deactivated successfully',
            'data'    => ['id' => $offer->id, 'status' => $offer->status(), 'is_active' => (bool) $offer->is_active],
        ]);
    }

    #[OA\Delete(
        path: '/api/partner/salons/{salon}/offers/{offer}',
        operationId: 'partnerOfferDelete',
        tags: ['Partner Offers'],
        summary: 'Delete an offer (old bookings keep the discount they already got)',
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'salon', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'offer', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [new OA\Response(response: 200, description: 'Offer deleted'), new OA\Response(response: 404, description: 'Not found')]
    )]
    public function destroy(Request $request, int $salon, int $offer)
    {
        $salon = $this->salon($request, $salon);
        $offer = $this->find($salon, $offer);

        if (!$offer) {
            return $this->notFound();
        }

        $offer->delete();

        return response()->json(['status' => true, 'message' => 'Offer deleted successfully']);
    }
}