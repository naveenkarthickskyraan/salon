<?php

namespace App\Http\Controllers\Api\Partner;

use App\Http\Controllers\Api\Partner\Concerns\ResolvesSalon;
use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\Salon;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use OpenApi\Attributes as OA;

class ClientController extends Controller
{
    use ResolvesSalon;

    #[OA\Get(
        path: '/api/partner/salons/{salon}/clients',
        operationId: 'partnerClientList',
        tags: ['Partner Clients'],
        summary: 'My Clients: search + filter (gender, customer, status)',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'salon', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'search', in: 'query', description: 'Client name or mobile number', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'gender', in: 'query', description: 'Comma separated: male,female', schema: new OA\Schema(type: 'string', example: 'female')),
            new OA\Parameter(name: 'customer', in: 'query', description: 'Comma separated: online,manual', schema: new OA\Schema(type: 'string', example: 'manual')),
            new OA\Parameter(name: 'status', in: 'query', description: 'Comma separated: active,inactive. Both or empty = all', schema: new OA\Schema(type: 'string', example: 'active')),
            new OA\Parameter(name: 'per_page', in: 'query', schema: new OA\Schema(type: 'integer', example: 20)),
        ],
        responses: [new OA\Response(response: 200, description: 'Paginated clients'), new OA\Response(response: 404, description: 'Salon not found')]
    )]
    public function index(Request $request, int $salon)
    {
        $salon = $this->ownedSalon($request, $salon);

        $request->validate([
            'search'   => 'nullable|string|max:100',
            'per_page' => 'nullable|integer|min:1|max:50',
        ]);

        $genders  = array_values(array_intersect($this->listParam($request, 'gender'), ['male', 'female']));
        $sources  = array_values(array_intersect($this->listParam($request, 'customer'), ['online', 'manual']));
        $statuses = array_values(array_intersect($this->listParam($request, 'status'), ['active', 'inactive']));

        $query = $salon->customers()
            ->withCount('salons')
            ->when($request->filled('search'), function ($q) use ($request) {
                $term = '%' . addcslashes($request->search, '%_\\') . '%';
                $q->where(fn ($w) => $w->where('customers.name', 'like', $term)->orWhere('customers.mobile', 'like', $term));
            })
            ->when($genders, fn ($q) => $q->whereIn('customers.gender', $genders))
            ->when($sources, fn ($q) => $q->wherePivotIn('source', $sources));

        // Active and Inactive both ticked (or none) means no status filter
        if (count($statuses) === 1) {
            $query->wherePivot('is_active', $statuses[0] === 'active');
        }

        $clients = $query->orderByDesc('customer_salon.id')->paginate($request->integer('per_page', 20));

        return response()->json([
            'status' => true,
            'data'   => $clients->getCollection()->map(fn ($c) => $this->clientArray($c))->all(),
            'meta'   => [
                'current_page' => $clients->currentPage(),
                'last_page'    => $clients->lastPage(),
                'total'        => $clients->total(),
            ],
        ]);
    }

    #[OA\Get(
        path: '/api/partner/salons/{salon}/clients/{client}',
        operationId: 'partnerClientShow',
        tags: ['Partner Clients'],
        summary: 'Client detail (client = customer id)',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'salon', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'client', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [new OA\Response(response: 200, description: 'Client'), new OA\Response(response: 404, description: 'Not found')]
    )]
    public function show(Request $request, int $salon, int $client)
    {
        $salon = $this->ownedSalon($request, $salon);

        return response()->json(['status' => true, 'data' => $this->clientArray($this->findClient($salon, $client))]);
    }

    #[OA\Post(
        path: '/api/partner/salons/{salon}/clients',
        operationId: 'partnerClientCreate',
        tags: ['Partner Clients'],
        summary: 'Add a client (saved in customers and linked to this salon, customer_by = manual)',
        security: [['sanctum' => []]],
        parameters: [new OA\Parameter(name: 'salon', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\MediaType(
            mediaType: 'multipart/form-data',
            schema: new OA\Schema(required: ['name', 'mobile', 'gender'], properties: [
                new OA\Property(property: 'name', type: 'string', example: 'Madonna'),
                new OA\Property(property: 'gender', type: 'string', enum: ['male', 'female']),
                new OA\Property(property: 'country_code', type: 'string', example: '+91'),
                new OA\Property(property: 'mobile', type: 'string', example: '9876543210'),
                new OA\Property(property: 'email', type: 'string', example: 'madonna@example.com'),
                new OA\Property(property: 'birthday', type: 'string', format: 'date', example: '1996-09-12'),
                new OA\Property(property: 'photo', type: 'string', format: 'binary'),
            ])
        )),
        responses: [
            new OA\Response(response: 201, description: 'Created / linked'),
            new OA\Response(response: 409, description: 'This client is already in your salon (client_id returned)'),
            new OA\Response(response: 422, description: 'Validation error'),
        ]
    )]
    public function store(Request $request, int $salon)
    {
        $salon = $this->ownedSalon($request, $salon);
        $data  = $this->validated($request, false);

        $countryCode = $data['country_code'] ?? '+91';
        $customer    = $this->findCustomer($countryCode, $data['mobile']);

        if ($customer && $salon->customers()->where('customers.id', $customer->id)->exists()) {
            return $this->duplicateResponse($customer);
        }

        $stored = null;

        try {
            DB::transaction(function () use ($request, $salon, $data, $countryCode, &$customer, &$stored) {
                // New mobile number: create the customer (not verified yet).
                // Existing customer: only link, their own data is not touched.
                if (!$customer) {
                    $attrs = [
                        'name'         => $data['name'],
                        'gender'       => $data['gender'],
                        'country_code' => $countryCode,
                        'mobile'       => $data['mobile'],
                        'email'        => $data['email'] ?? null,
                        'birthday'     => $data['birthday'] ?? null,
                    ];

                    if ($request->hasFile('photo')) {
                        $attrs['photo'] = $stored = $request->file('photo')->store('customers', 'public');
                    }

                    $customer = Customer::create($attrs);
                }

                $salon->customers()->attach($customer->id, ['source' => 'manual', 'is_active' => true]);
            });
        } catch (QueryException $e) {
            if ($stored) {
                Storage::disk('public')->delete($stored);
            }

            // double tap on Create: the unique index caught the second request
            if ((string) $e->getCode() === '23000' && ($existing = $this->findCustomer($countryCode, $data['mobile']))) {
                return $this->duplicateResponse($existing);
            }

            throw $e;
        }

        return response()->json([
            'status'  => true,
            'message' => 'Client added',
            'data'    => $this->clientArray($this->findClient($salon, $customer->id)),
        ], 201);
    }

    #[OA\Post(
        path: '/api/partner/salons/{salon}/clients/{client}',
        operationId: 'partnerClientUpdate',
        tags: ['Partner Clients'],
        summary: 'Edit client (only while the client has not verified their own account)',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'salon', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'client', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\MediaType(
            mediaType: 'multipart/form-data',
            schema: new OA\Schema(properties: [
                new OA\Property(property: 'name', type: 'string'),
                new OA\Property(property: 'gender', type: 'string', enum: ['male', 'female']),
                new OA\Property(property: 'country_code', type: 'string', example: '+91'),
                new OA\Property(property: 'mobile', type: 'string'),
                new OA\Property(property: 'email', type: 'string'),
                new OA\Property(property: 'birthday', type: 'string', format: 'date'),
                new OA\Property(property: 'photo', type: 'string', format: 'binary'),
            ])
        )),
        responses: [
            new OA\Response(response: 200, description: 'Saved'),
            new OA\Response(response: 403, description: 'CLIENT_PROFILE_LOCKED: the client owns this account'),
            new OA\Response(response: 409, description: 'Another customer already has this mobile'),
            new OA\Response(response: 422, description: 'Validation error'),
        ]
    )]
    public function update(Request $request, int $salon, int $client)
    {
        $salon  = $this->ownedSalon($request, $salon);
        $client = $this->findClient($salon, $client);

        if (!$this->editable($client)) {
            return response()->json([
                'status'  => false,
                'code'    => 'CLIENT_PROFILE_LOCKED',
                'message' => 'This client has their own account, so only they can change these details.',
            ], 403);
        }

        $data = $this->validated($request, true);

        unset($data['photo']);

        if (array_key_exists('country_code', $data) || array_key_exists('mobile', $data)) {
            $taken = Customer::where('country_code', $data['country_code'] ?? $client->country_code)
                ->where('mobile', $data['mobile'] ?? $client->mobile)
                ->where('id', '!=', $client->id)
                ->exists();

            if ($taken) {
                return response()->json([
                    'status'  => false,
                    'code'    => 'MOBILE_TAKEN',
                    'message' => 'This mobile number is already used by another customer',
                ], 409);
            }
        }

        $oldPhoto = $client->photo;
        $newPhoto = null;

        if ($request->hasFile('photo')) {
            $data['photo'] = $newPhoto = $request->file('photo')->store('customers', 'public');
        }

        try {
            $client->update($data);
        } catch (\Throwable $e) {
            if ($newPhoto) {
                Storage::disk('public')->delete($newPhoto);
            }
            throw $e;
        }

        if ($newPhoto && $oldPhoto) {
            Storage::disk('public')->delete($oldPhoto);
        }

        return response()->json([
            'status'  => true,
            'message' => 'Changes saved',
            'data'    => $this->clientArray($this->findClient($salon, $client->id)),
        ]);
    }

    #[OA\Patch(
        path: '/api/partner/salons/{salon}/clients/{client}/status',
        operationId: 'partnerClientStatus',
        tags: ['Partner Clients'],
        summary: 'Activate / deactivate a client for this salon',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'salon', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'client', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['is_active'],
            properties: [new OA\Property(property: 'is_active', type: 'boolean', example: false)]
        )),
        responses: [new OA\Response(response: 200, description: 'Updated')]
    )]
    public function status(Request $request, int $salon, int $client)
    {
        $salon  = $this->ownedSalon($request, $salon);
        $client = $this->findClient($salon, $client);
        $data   = $request->validate(['is_active' => 'required|boolean']);

        $salon->customers()->updateExistingPivot($client->id, ['is_active' => (bool) $data['is_active']]);

        $client = $this->findClient($salon, $client->id);

        return response()->json([
            'status'  => true,
            'message' => $client->pivot->is_active ? 'Client activated' : 'Client deactivated',
            'data'    => $this->clientArray($client),
        ]);
    }

    /* ------------------------------------------------------------------
     | Helpers
     * ------------------------------------------------------------------ */

    private function validated(Request $request, bool $update): array
    {
        $required = $update ? 'sometimes' : 'required';

        return Validator::make($request->all(), [
            'name'         => [$required, 'string', 'max:100'],
            'gender'       => [$required, 'in:male,female'],
            'country_code' => ['nullable', 'regex:/^\+\d{1,4}$/'],
            'mobile'       => [$required, 'digits_between:6,15'],
            'email'        => 'nullable|email|max:191',
            'birthday'     => 'nullable|date_format:Y-m-d|before:today',
            'photo'        => 'nullable|image|mimes:jpg,jpeg,png,webp|max:5120',
        ])->validate();
    }

    /** A customer of THIS salon (pivot data loaded). 404 if not linked. */
    private function findClient(Salon $salon, int $customerId): Customer
    {
        return $salon->customers()
            ->withCount('salons')
            ->where('customers.id', $customerId)
            ->firstOrFail();
    }

    private function findCustomer(string $countryCode, string $mobile): ?Customer
    {
        return Customer::where('country_code', $countryCode)->where('mobile', $mobile)->first();
    }

    /** The salon can edit only while the client has no verified account and belongs to this salon alone. */
    private function editable(Customer $c): bool
    {
        return !$c->mobile_verified_at && ($c->salons_count ?? 1) <= 1;
    }

    private function clientArray(Customer $c): array
    {
        return [
            'id'           => $c->id,
            'name'         => $c->name,
            'gender'       => $c->gender,
            'country_code' => $c->country_code,
            'mobile'       => $c->mobile,
            'email'        => $c->email,
            'birthday'     => $c->birthday ? Carbon::parse($c->birthday)->toDateString() : null,
            'photo_url'    => $c->photo ? Storage::disk('public')->url($c->photo) : null,
            'customer_by'  => $c->pivot->source,
            'is_active'    => (bool) $c->pivot->is_active,
            'can_edit'     => $this->editable($c),
        ];
    }

    private function duplicateResponse(Customer $existing): JsonResponse
    {
        return response()->json([
            'status'    => false,
            'code'      => 'CLIENT_EXISTS',
            'message'   => 'A client with this mobile number already exists',
            'client_id' => $existing->id,
        ], 409);
    }

    /** Accepts "a,b,c" or an array (a[]=1&a[]=2) and returns a clean list of strings. */
    private function listParam(Request $request, string $key): array
    {
        $value = $request->input($key);
        $items = is_array($value) ? $value : explode(',', (string) $value);

        return array_values(array_filter(
            array_map(fn ($v) => trim((string) $v), array_filter($items, 'is_scalar')),
            fn ($v) => $v !== ''
        ));
    }
}