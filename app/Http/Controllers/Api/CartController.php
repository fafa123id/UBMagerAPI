<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\CartResource;
use App\Models\Product;
use App\Services\CheckoutService;
use Illuminate\Http\Request;

class CartController extends Controller
{
    public function index()
    {
        $user = auth()->user();

        $carts = $user->carts()->with('product.user')->latest()->get();

        $negoPrices = $user->nego()
            ->whereIn('product_id', $carts->pluck('product_id'))
            ->where('status', 'accepted')
            ->latest()
            ->get()
            ->unique('product_id')
            ->pluck('nego_price', 'product_id');

        $carts->each(fn ($cart) => $cart->nego_price = $negoPrices->get($cart->product_id));

        $items = CartResource::collection($carts)->resolve();
        $subtotal = collect($items)->where('is_available', true)->sum('subtotal');
        $fees = $subtotal > 0 ? CheckoutService::APP_FEE + CheckoutService::OTHER_FEE : 0;

        return response()->json([
            'success' => true,
            'data' => [
                'items' => $items,
                'summary' => [
                    'total_items' => $carts->sum('quantity'),
                    'subtotal' => $subtotal,
                    'fees' => $fees,
                    'total_price' => $subtotal + $fees,
                ],
            ],
        ], 200);
    }

    public function count()
    {
        return response()->json([
            'success' => true,
            'data' => ['count' => auth()->user()->carts()->count()],
        ], 200);
    }

    public function store(Request $request)
    {
        $request->validate([
            'product_id' => 'required|exists:products,id',
            'quantity' => 'sometimes|integer|min:1',
        ]);

        $user = auth()->user();
        $product = Product::findOrFail($request->product_id);
        $quantity = (int) $request->input('quantity', 1);

        if ($error = $this->productError($product, $user->id)) {
            return $error;
        }

        $cart = $user->carts()->firstOrNew(['product_id' => $product->id]);
        $newQuantity = ($cart->exists ? $cart->quantity : 0) + $quantity;

        if ($newQuantity > (int) $product->quantity) {
            return response()->json([
                'success' => false,
                'message' => 'Quantity exceeds available stock',
            ], 400);
        }

        $cart->quantity = $newQuantity;
        $cart->save();

        return response()->json([
            'success' => true,
            'message' => 'Product added to cart.',
            'data' => $cart,
        ], 201);
    }

    public function update(Request $request, $id)
    {
        $request->validate([
            'quantity' => 'required|integer|min:1',
        ]);

        $cart = auth()->user()->carts()->with('product')->find($id);

        if (!$cart) {
            return response()->json(['success' => false, 'message' => 'Cart item not found'], 404);
        }

        if ((int) $request->quantity > (int) $cart->product->quantity) {
            return response()->json([
                'success' => false,
                'message' => 'Quantity exceeds available stock',
            ], 400);
        }

        $cart->update(['quantity' => (int) $request->quantity]);

        return response()->json([
            'success' => true,
            'message' => 'Cart updated.',
            'data' => $cart,
        ], 200);
    }

    public function destroy($id)
    {
        $deleted = auth()->user()->carts()->where('id', $id)->delete();

        if (!$deleted) {
            return response()->json(['success' => false, 'message' => 'Cart item not found'], 404);
        }

        return response()->json(['success' => true, 'message' => 'Product removed from cart.'], 200);
    }

    public function clear()
    {
        auth()->user()->carts()->delete();

        return response()->json(['success' => true, 'message' => 'Cart cleared.'], 200);
    }

    private function productError(Product $product, int $userId)
    {
        if ((int) $product->user_id === $userId) {
            return response()->json(['success' => false, 'message' => 'You cannot add your own product to cart'], 400);
        }

        if ($product->status !== 'available' || (int) $product->quantity < 1) {
            return response()->json(['success' => false, 'message' => 'Product is not available'], 400);
        }

        return null;
    }
}
