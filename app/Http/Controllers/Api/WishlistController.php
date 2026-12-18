<?php

namespace App\Http\Controllers\Api;

use App\Http\Api\ApiResponse;
use App\Http\Controllers\Controller;
use App\Http\Resources\ProductResource;
use App\Models\Product;
use App\Services\WishlistService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class WishlistController extends Controller
{
    public function index(Request $request, WishlistService $wishlist): JsonResponse
    {
        return ApiResponse::ok(ProductResource::collection($wishlist->products($request->user())));
    }

    public function toggle(Request $request, Product $product, WishlistService $wishlist): JsonResponse
    {
        // Only a live product can be saved (same 404 as a missing one); a saved one can always be removed.
        $state = $wishlist->toggle($request->user(), $product);
        abort_if($state === null, 404);

        return ApiResponse::ok(['wishlisted' => $state]);
    }
}
