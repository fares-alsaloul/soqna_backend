<?php

namespace Modules\Users\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Modules\Users\Http\Requests\AddressRequest;
use Modules\Users\Http\Resources\AddressResource;
use Modules\Users\Models\Address;
use Modules\Users\Services\AddressService;

/** /me/addresses. Every lookup is scoped to the signed-in user: another user's address is 404 (T1). */
class AddressController extends Controller
{
    public function __construct(private readonly AddressService $addresses) {}

    public function index(Request $request): JsonResponse
    {
        $page = $this->user($request)->addresses()
            ->where('is_active', true)
            ->with('deliveryZone')
            ->orderByDesc('is_default')
            ->orderByDesc('id')
            ->paginate(min(max($request->integer('per_page', 20), 1), 100));

        return ApiResponse::success(AddressResource::collection($page));
    }

    public function store(AddressRequest $request): JsonResponse
    {
        $address = $this->addresses->create($this->user($request), $request->validated());

        return ApiResponse::success(new AddressResource($address->load('deliveryZone')), status: 201);
    }

    public function update(AddressRequest $request, int $address): JsonResponse
    {
        /** @var Address $model */
        $model = $this->user($request)->addresses()->findOrFail($address);
        Gate::authorize('update', $model);

        $model = $this->addresses->update($model, $request->validated());

        return ApiResponse::success(new AddressResource($model->load('deliveryZone')));
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
