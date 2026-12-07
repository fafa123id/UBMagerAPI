<?php

namespace App\Http\Controllers\Api;

use App\Http\Resources\successReturn;
use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Transaction;

class HistoryController extends Controller
{
    /**
     * GET: /api/history
     * 
     * Display a listing of the transactions for the authenticated user.
     * This method retrieves all transactions and their associated orders and products.
     * @authenticated
     */
    public function index(Request $request)
    {
        $request->validate([
            'status' => 'sometimes|nullable|string',
            'page' => 'sometimes|integer|min:1',
            'perpage' => 'sometimes|integer|min:1|max:50',
        ]);

        $status = $request->query('status');
        $page = (int) $request->query('page', 1);
        $perpage = (int) $request->query('perpage', 5);

        $query = auth()->user()->transaction()
            ->with(['orders' => fn ($q) => $q->orderBy('id'), 'orders.product.user'])
            ->when($status, fn ($q) => $q->whereHas('orders', fn ($o) => $o->where('status', $status)));

        $total = (clone $query)->count();

        $transactions = $query
            ->orderByDesc(
                Order::select('updated_at')
                    ->whereColumn('orders.transaction_id', 'transactions.id')
                    ->latest('updated_at')
                    ->limit(1)
            )
            ->orderByDesc('id')
            ->skip(($page - 1) * $perpage)
            ->take($perpage)
            ->get();

        return response()->json([
            'success' => true,
            'data' => $transactions->map(fn (Transaction $transaction) => [
                'id' => $transaction->id,
                'receipt' => $transaction->receipt,
                'status' => $transaction->status,
                'payment_method' => $transaction->payment_method,
                'link_payment' => $transaction->link_payment,
                'total_price' => $transaction->total_price,
                'from_cart' => $transaction->from_cart,
                'created_at' => $transaction->created_at,
                'updated_at' => $transaction->updated_at,
                'orders' => $transaction->orders,
            ]),
            'meta' => [
                'current_page' => $page,
                'per_page' => $perpage,
                'total' => $total,
                'last_page' => max(1, (int) ceil($total / $perpage)),
            ],
        ]);
    }
    /**
     * GET: /api/history/{id}
     * 
     * Get a specific transaction by ID for the authenticated user.
     * 
     * This method retrieves the transaction details along with its associated orders and products.
     * @authenticated
     */
    public function show($id)
    {
        // Get a specific transaction by ID for the authenticated user
        $order = auth()->user()->order()->with(['product.user', 'transaction.orders.product'])->findOrFail($id);

        return response()->json([
            'success' => true,
            'data' => $order,
        ]);
    }
}
