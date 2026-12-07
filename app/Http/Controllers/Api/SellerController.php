<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\ProductResource;
use App\Models\Order;
use App\Models\Product;
use App\Models\Rating;
use App\Models\User;
use Illuminate\Http\Request;

class SellerController extends Controller
{
    public function show($id)
    {
        $seller = $this->findSeller($id);

        $products = Product::where('user_id', $seller->id)->where('status', 'available');

        $soldCount = (int) Order::where('status', 'finished')
            ->whereHas('product', fn ($q) => $q->where('user_id', $seller->id))
            ->sum('quantity');

        $categories = (clone $products)
            ->selectRaw('category, COUNT(*) as total')
            ->groupBy('category')
            ->orderByDesc('total')
            ->get();

        return response()->json([
            'success' => true,
            'data' => [
                'id' => $seller->id,
                'name' => $seller->name,
                'username' => $seller->username,
                'bio' => $seller->bio,
                'image' => $seller->image,
                'joined_at' => $seller->created_at?->toDateTimeString(),
                'rating' => [
                    'average' => (float) $seller->seller_rating_avg,
                    'count' => (int) $seller->seller_rating_count,
                ],
                'stats' => [
                    'products' => (clone $products)->count(),
                    'sold' => $soldCount,
                ],
                'categories' => $categories,
            ],
        ], 200);
    }

    public function products(Request $request, $id)
    {
        $request->validate([
            'category' => 'sometimes|nullable|string|max:100',
            'query' => 'sometimes|nullable|string|max:100',
            'sort' => 'sometimes|in:latest,bestseller,price_asc,price_desc',
            'page' => 'sometimes|integer|min:1',
            'perpage' => 'sometimes|integer|min:1|max:48',
        ]);

        $seller = $this->findSeller($id);
        $page = (int) $request->query('page', 1);
        $perpage = (int) $request->query('perpage', 12);

        $query = Product::with(['user', 'ratings'])
            ->withSum(['orders as sold_count' => fn ($q) => $q->where('status', 'finished')], 'quantity')
            ->where('user_id', $seller->id)
            ->where('status', 'available')
            ->when($request->query('category'), fn ($q, $category) => $q->where('category', $category))
            ->when($request->query('query'), fn ($q, $term) => $q->where('name', 'like', '%' . $term . '%'));

        $total = (clone $query)->count();

        match ($request->query('sort', 'latest')) {
            'bestseller' => $query->orderByDesc('sold_count')->orderByDesc('id'),
            'price_asc' => $query->orderBy('price'),
            'price_desc' => $query->orderByDesc('price'),
            default => $query->latest(),
        };

        $products = $query->skip(($page - 1) * $perpage)->take($perpage)->get();

        return response()->json([
            'success' => true,
            'data' => ProductResource::collection($products),
            'meta' => [
                'current_page' => $page,
                'per_page' => $perpage,
                'total' => $total,
                'last_page' => max(1, (int) ceil($total / $perpage)),
            ],
        ], 200);
    }

    public function reviews(Request $request, $id)
    {
        $request->validate([
            'rating' => 'sometimes|nullable|integer|min:1|max:5',
            'page' => 'sometimes|integer|min:1',
            'perpage' => 'sometimes|integer|min:1|max:30',
        ]);

        $seller = $this->findSeller($id);
        $page = (int) $request->query('page', 1);
        $perpage = (int) $request->query('perpage', 5);

        $base = Rating::whereHas('product', fn ($q) => $q->where('user_id', $seller->id));

        $distribution = (clone $base)
            ->selectRaw('rating, COUNT(*) as total')
            ->groupBy('rating')
            ->pluck('total', 'rating');

        $query = (clone $base)
            ->with(['user:id,name,image', 'product:id,name,image1'])
            ->when($request->query('rating'), fn ($q, $rating) => $q->where('rating', $rating))
            ->latest();

        $total = (clone $query)->count();
        $reviews = $query->skip(($page - 1) * $perpage)->take($perpage)->get();

        return response()->json([
            'success' => true,
            'data' => $reviews->map(fn (Rating $rating) => [
                'id' => $rating->id,
                'rating' => (int) $rating->rating,
                'comment' => $rating->comment,
                'image' => $rating->image,
                'created_at' => $rating->created_at?->toDateTimeString(),
                'user' => [
                    'name' => $rating->user?->name,
                    'image' => $rating->user?->image,
                ],
                'product' => [
                    'id' => $rating->product?->id,
                    'name' => $rating->product?->name,
                    'image1' => $rating->product?->image1,
                ],
            ]),
            'meta' => [
                'current_page' => $page,
                'per_page' => $perpage,
                'total' => $total,
                'last_page' => max(1, (int) ceil($total / $perpage)),
                'distribution' => collect(range(5, 1))->mapWithKeys(fn ($star) => [$star => (int) ($distribution[$star] ?? 0)]),
            ],
        ], 200);
    }

    private function findSeller($id): User
    {
        return User::whereKey($id)->where('role_id', 1)->firstOrFail();
    }
}
