<?php

namespace App\Http\Controllers\Api;

use App\Actions\Shop\DeleteShopAction;
use App\Http\Controllers\Controller;
use App\Models\Shop;
use App\Rules\UniqueForTenant;
use App\Support\PageSize;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ShopController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = Shop::query();

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        $shops = $query->orderBy('name')->paginate(PageSize::from($request, 20));

        return response()->json([
            'success' => true,
            'data' => $shops,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorize('create', Shop::class);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'code' => ['nullable', 'string', 'max:50', new UniqueForTenant(Shop::class, 'code')],
            'description' => ['nullable', 'string'],
            'phone' => ['nullable', 'string', 'max:20'],
            'timezone' => ['nullable', 'timezone:all'],
            'email' => ['nullable', 'email', 'max:255'],
            'address' => ['nullable', 'string', 'max:500'],
            'city' => ['nullable', 'string', 'max:100'],
            'state' => ['nullable', 'string', 'max:100'],
            'country' => ['nullable', 'string', 'max:100'],
        ]);

        $shop = Shop::create($validated);

        return response()->json([
            'success' => true,
            'message' => 'Shop created successfully.',
            'data' => $shop,
        ], 201);
    }

    public function show(Shop $shop): JsonResponse
    {
        $this->authorize('view', $shop);

        $shop->load('manager');

        return response()->json([
            'success' => true,
            'data' => $shop,
        ]);
    }

    public function update(Request $request, Shop $shop): JsonResponse
    {
        $this->authorize('update', $shop);

        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'phone' => ['nullable', 'string', 'max:20'],
            'timezone' => ['nullable', 'timezone:all'],
            'email' => ['nullable', 'email', 'max:255'],
            'address' => ['nullable', 'string', 'max:500'],
            'city' => ['nullable', 'string', 'max:100'],
            'state' => ['nullable', 'string', 'max:100'],
            'country' => ['nullable', 'string', 'max:100'],
        ]);

        $shop->update($validated);

        return response()->json([
            'success' => true,
            'message' => 'Shop updated successfully.',
            'data' => $shop,
        ]);
    }

    /**
     * As on the web: staff are detached and the M-Pesa till registration is
     * cleared, so another shop can register that till.
     */
    public function destroy(Shop $shop, DeleteShopAction $delete): JsonResponse
    {
        $this->authorize('delete', $shop);

        $delete->execute($shop);

        return response()->json([
            'success' => true,
            'message' => 'Shop deleted successfully.',
        ]);
    }
}
