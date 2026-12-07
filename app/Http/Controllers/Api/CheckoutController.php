<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Exceptions\CheckoutException;
use App\Models\Transaction;
use App\Services\CheckoutService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Midtrans\Config;
use Midtrans\Notification;
use Midtrans\Transaction as MidtransTransaction;

class CheckoutController extends Controller
{
    private const PAY_METHODS = 'credit_card,bank_transfer,gopay,shopeepay,other_qris,alfamart,indomaret';

    public function __construct(private CheckoutService $checkoutService)
    {
        // Set Midtrans configuration
        Config::$serverKey = config('midtrans.server_key');
        Config::$isProduction = config('midtrans.is_production');
        Config::$isSanitized = config('midtrans.is_sanitized');
        Config::$is3ds = config('midtrans.is_3ds');
    }


    /**
     * POST: /api/checkout
     *
     * Checkout a single product by user
     * @authenticated
     */
    public function checkout(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'product_id' => 'required|exists:products,id',
            'quantity' => 'required|integer|min:1',
            'address' => 'nullable|string|max:255',
            'nego_id' => 'nullable|integer|min:0',
            'pay_method' => 'nullable|string|in:' . self::PAY_METHODS,
        ]);

        if ($validator->fails()) {
            return $this->validationError($validator);
        }

        try {
            $data = $this->checkoutService->checkout(
                Auth::user(),
                [[
                    'product_id' => (int) $request->product_id,
                    'quantity' => (int) $request->quantity,
                    'nego_id' => $request->nego_id ? (int) $request->nego_id : null,
                ]],
                $request->address,
                $request->pay_method,
            );

            return response()->json([
                'success' => true,
                'message' => 'Checkout successful',
                'data' => $data,
            ], 201);
        } catch (CheckoutException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], $e->status());
        } catch (\Exception $e) {
            Log::error('Checkout failed: ' . $e->getMessage());

            return response()->json(['success' => false, 'message' => 'Checkout failed'], 500);
        }
    }

    /**
     * POST: /api/checkout/cart
     *
     * Checkout selected cart items (or the whole cart) in one transaction
     * @authenticated
     */
    public function checkoutCart(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'cart_ids' => 'nullable|array|min:1',
            'cart_ids.*' => 'integer|distinct',
            'address' => 'nullable|string|max:255',
            'pay_method' => 'nullable|string|in:' . self::PAY_METHODS,
        ]);

        if ($validator->fails()) {
            return $this->validationError($validator);
        }

        $user = Auth::user();
        $carts = $user->carts()
            ->when($request->filled('cart_ids'), fn ($q) => $q->whereIn('id', $request->cart_ids))
            ->get();

        if ($carts->isEmpty()) {
            return response()->json(['success' => false, 'message' => 'Cart is empty'], 400);
        }

        if ($request->filled('cart_ids') && $carts->count() !== count($request->cart_ids)) {
            return response()->json(['success' => false, 'message' => 'Some cart items were not found'], 404);
        }

        try {
            $data = DB::transaction(function () use ($user, $carts, $request) {
                $data = $this->checkoutService->checkout(
                    $user,
                    $carts->map(fn ($cart) => [
                        'product_id' => $cart->product_id,
                        'quantity' => $cart->quantity,
                    ])->all(),
                    $request->address,
                    $request->pay_method,
                    true,
                );

                $user->carts()->whereIn('id', $carts->pluck('id'))->delete();

                return $data;
            });

            return response()->json([
                'success' => true,
                'message' => 'Checkout successful',
                'data' => $data,
            ], 201);
        } catch (CheckoutException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], $e->status());
        } catch (\Exception $e) {
            Log::error('Cart checkout failed: ' . $e->getMessage());

            return response()->json(['success' => false, 'message' => 'Checkout failed'], 500);
        }
    }

    private function validationError($validator)
    {
        return response()->json([
            'success' => false,
            'message' => 'Validation error',
            'errors' => $validator->errors(),
        ], 422);
    }

    /**
     * POST: /api/midtrans/notification
     * 
     * Handle Midtrans notification
     * This endpoint processes notifications from Midtrans regarding transaction status updates.
     * it is not neccessary to user, but it is used to handle payment notifications from Midtrans.
     */
    public function handleNotification(Request $request)
    {
        // Ambil data dari notifikasi
        $transactionStatus = $request->input('transaction_status');
        $fraudStatus = $request->input('fraud_status');
        $receipt = $request->input('order_id'); // Menggunakan order_id sebagai receipt
        $grossAmount = $request->input('gross_amount'); // Jumlah total transaksi
        $transactionId = $request->input('transaction_id'); // ID transaksi dari Midtrans

        // Temukan transaksi berdasarkan order_id
        $transaction = Transaction::where('receipt', $receipt)->first();

        if (!$transaction) {
            Log::error("Transaction not found: {$receipt}");
            return response()->json(['message' => 'Transaction not found'], 404);
        }

        // Verifikasi jumlah yang diterima
        if ((float) $grossAmount != (float) $transaction->total_price) {
            Log::error("Amount mismatch for {$receipt}. Expected: {$transaction->total_price}, Received: {$grossAmount}");
            return response()->json(['message' => 'Amount mismatch'], 400);
        }
        if (!$transaction->orders()->exists()) {
            Log::error("Order not found for transaction: {$receipt}");
            return response()->json(['message' => 'Order not found'], 404);
        }
        try {
            $result = DB::transaction(function () use ($transaction, $transactionStatus, $fraudStatus, $receipt) {
                $transaction = Transaction::whereKey($transaction->id)->lockForUpdate()->first();
                $isCancelled = $transaction->status === 'cancelled';
                $isPaid = $transactionStatus === 'settlement'
                    || ($transactionStatus === 'capture' && $fraudStatus === 'accept');
                $isFailed = in_array($transactionStatus, ['deny', 'expire', 'cancel'], true)
                    || ($transactionStatus === 'capture' && $fraudStatus === 'deny');

                if ($isPaid) {
                    if ($isCancelled) {
                        Log::warning("Received payment notification for cancelled transaction: {$receipt}");
                        return 'Transaction already cancelled';
                    }
                    $transaction->update(['status' => 'success']);
                    $transaction->orders()->where('status', 'pending')->update(['status' => 'processing']);
                } elseif ($transactionStatus === 'capture' && $fraudStatus === 'challenge') {
                    $transaction->update(['status' => 'challenge']);
                    $transaction->orders()->update(['status' => 'pending_review']);
                } elseif ($isFailed) {
                    $this->checkoutService->cancel($transaction);
                } elseif ($transactionStatus === 'pending' && !$isCancelled) {
                    $transaction->update(['status' => 'pending']);
                }

                Log::info("Transaction {$receipt} status updated to {$transaction->fresh()->status}");

                return 'OK';
            });

            return response()->json(['message' => $result], 200);
        } catch (\Exception $e) {
            Log::error('Error processing notification: ' . $e->getMessage());
            return response()->json(['message' => 'Error processing notification'], 500);
        }
    }



    /**
     * GET: /api/transaction/{receipt}
     * 
     * Get transaction status by receipt
     * This endpoint is used to check the status of a transaction by its receipt number.
     * It returns the transaction details including status, total price, payment method, and associated orders.
     * @authenticated
     */
    public function getTransactionStatus($receipt)
    {
        try {
            $transaction = Transaction::with(['orders.product', 'user'])
                ->where('user_id', Auth::id())
                ->where('receipt', $receipt)
                ->first();

            if (!$transaction) {
                return response()->json([
                    'success' => false,
                    'message' => 'Transaction not found'
                ], 404);
            }

            return response()->json([
                'success' => true,
                'data' => [
                    'transaction_id' => $transaction->id,
                    'receipt' => $transaction->receipt,
                    'total_price' => $transaction->total_price,
                    'status' => $transaction->status,
                    'payment_method' => $transaction->payment_method,
                    'link_payment' => $transaction->link_payment,
                    'from_cart' => $transaction->from_cart,
                    'created_at' => $transaction->created_at,
                    'orders' => $transaction->orders->map(function ($order) {
                        return [
                            'id' => $order->id,
                            'product_id' => $order->product_id,
                            'product_name' => $order->product->name,
                            'product_image' => $order->product->image1,
                            'quantity' => $order->quantity,
                            'price' => $order->quantity ? round($order->total_price / $order->quantity, 2) : 0,
                            'total_price' => $order->total_price,
                            'status' => $order->status,
                        ];
                    })
                ]
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to get transaction status: ' . $e->getMessage()
            ], 500);
        }
    }


    /**
     * GET: /api/transactions
     * 
     * Get all transactions of the authenticated user
     * 
     * This endpoint retrieves all transactions made by the authenticated user.
     * It returns a list of transactions with their details including receipt, total price, status, payment method,
     * and associated orders.
     * @authenticated
     */
    public function getUserTransactions()
    {
        try {
            $user = Auth::user();

            $transactions = Transaction::with(['orders.product'])
                ->where('user_id', $user->id)
                ->orderBy('created_at', 'desc')
                ->get();

            return response()->json([
                'success' => true,
                'data' => $transactions->map(function ($transaction) {
                    return [
                        'transaction_id' => $transaction->id,
                        'receipt' => $transaction->receipt,
                        'total_price' => $transaction->total_price,
                        'status' => $transaction->status,
                        'payment_method' => $transaction->payment_method,
                        'link_payment' => $transaction->link_payment,
                        'from_cart' => $transaction->from_cart,
                        'created_at' => $transaction->created_at,
                        'orders' => $transaction->orders->map(function ($order) {
                            return [
                                'id' => $order->id,
                                'product_id' => $order->product_id,
                                'product_name' => $order->product->name,
                                'product_image' => $order->product->image1,
                                'quantity' => $order->quantity,
                                'price' => $order->quantity ? round($order->total_price / $order->quantity, 2) : 0,
                                'total_price' => $order->total_price,
                                'status' => $order->status,
                            ];
                        })
                    ];
                })
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to get transactions: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Update transaction and order status
     */

    private function updateTransactionStatus($transaction, $status)
    {
        $transaction->update(['status' => $status]);
        $transaction->orders()->update(['status' => $status]);
    }

    /**
     * GET: /api/transactions/cancel/{id}
     * 
     * Cancel a transaction
     * This endpoint allows the authenticated user to cancel a transaction.
     * @authenticated
     */
    public function cancelTransaction($id)
    {
        $transaction = auth()->user()->transaction()->find($id);

        if (!$transaction) {
            return response()->json([
                'success' => false,
                'message' => 'Transaction not found'
            ], 404);
        }

        if ($transaction->status !== 'pending') {
            return response()->json([
                'success' => false,
                'message' => 'Only pending transactions can be cancelled'
            ], 400);
        }

        try {
            $this->checkoutService->cancel($transaction);
        } catch (\Exception $e) {
            Log::error('Cancel transaction failed: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to cancel transaction'
            ], 500);
        }

        try {
            $status = MidtransTransaction::status($transaction->receipt);

            if (isset($status->transaction_status)) {
                MidtransTransaction::cancel($transaction->receipt);
            }
        } catch (\Exception $midtransError) {
            Log::warning("Midtrans cancel skipped: " . $midtransError->getMessage());
        }

        return response()->json([
            'success' => true,
            'message' => 'Transaction cancelled successfully'
        ]);
    }

    /**
     * GET: /api/payment/finish
     * 
     * Finish transaction view
     * 
     * This method returns a view for the finish page after a successful transaction.
     * It is handled by the Midtrans callback after payment completion.
     */
    public function finish()
    {
        return view('midtrans.finish');
    }
}
