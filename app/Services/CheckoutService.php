<?php

namespace App\Services;

use App\Exceptions\CheckoutException;
use App\Models\Cart;
use App\Models\Nego;
use App\Models\Order;
use App\Models\Product;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Midtrans\Config;
use Midtrans\Snap;
use Midtrans\Transaction as MidtransTransaction;

class CheckoutService
{
    public const APP_FEE = 2000;
    public const OTHER_FEE = 1000;

    public function __construct()
    {
        Config::$serverKey = config('midtrans.server_key');
        Config::$isProduction = config('midtrans.is_production');
        Config::$isSanitized = config('midtrans.is_sanitized');
        Config::$is3ds = config('midtrans.is_3ds');
    }

    /**
     * @param  array<int, array{product_id: int, quantity: int, nego_id?: int|null}>  $items
     */
    public function checkout(User $user, array $items, ?string $address, ?string $payMethod, bool $fromCart = false): array
    {
        if (empty($items)) {
            throw new CheckoutException('No items to checkout');
        }

        return DB::transaction(function () use ($user, $items, $address, $payMethod, $fromCart) {
            $products = Product::with('user')
                ->whereIn('id', array_column($items, 'product_id'))
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $lines = collect($items)->map(function (array $item) use ($user, $products, $fromCart) {
                $product = $products->get($item['product_id']);
                $quantity = (int) $item['quantity'];

                if (!$product) {
                    throw new CheckoutException('Product not found', 404);
                }
                if ($product->status !== 'available') {
                    throw new CheckoutException("Product {$product->name} is not available");
                }
                if ((int) $product->user_id === (int) $user->id) {
                    throw new CheckoutException('You cannot buy your own product');
                }
                if ((int) $product->quantity < $quantity) {
                    throw new CheckoutException("Insufficient stock for {$product->name}");
                }

                $nego = $this->resolveNego($user, $product, $item['nego_id'] ?? null, $fromCart);
                $unitPrice = $nego ? (int) $nego->nego_price : (int) $product->price;

                return [
                    'product' => $product,
                    'nego' => $nego,
                    'quantity' => $quantity,
                    'unit_price' => $unitPrice,
                    'subtotal' => $unitPrice * $quantity,
                ];
            });

            $subtotal = $lines->sum('subtotal');
            $totalPrice = $subtotal + self::APP_FEE + self::OTHER_FEE;
            $receipt = 'TRX-' . time() . '-' . random_int(1000, 9999);

            $transaction = Transaction::create([
                'user_id' => $user->id,
                'total_price' => $totalPrice,
                'payment_method' => $payMethod ?? 'midtrans',
                'status' => 'pending',
                'from_cart' => $fromCart,
                'receipt' => $receipt,
            ]);

            $orders = $lines->map(fn (array $line) => Order::create([
                'user_id' => $user->id,
                'transaction_id' => $transaction->id,
                'product_id' => $line['product']->id,
                'nego_id' => $line['nego']?->id,
                'product_name' => $line['product']->name,
                'unit_price' => $line['unit_price'],
                'quantity' => $line['quantity'],
                'total_price' => $line['subtotal'],
                'status' => 'pending',
                'address' => $address ?? $user->address,
            ]));

            $itemDetails = $lines->map(fn (array $line) => [
                'id' => $line['product']->id,
                'price' => $line['unit_price'],
                'quantity' => $line['quantity'],
                'name' => Str::limit($line['product']->name, 47),
                'merchant_name' => Str::limit($line['product']->user->name, 47),
                'category' => $line['product']->category,
            ])->values()->all();

            $itemDetails[] = ['id' => 'APP-FEE', 'price' => self::APP_FEE, 'quantity' => 1, 'name' => 'Biaya Aplikasi'];
            $itemDetails[] = ['id' => 'OTH-FEE', 'price' => self::OTHER_FEE, 'quantity' => 1, 'name' => 'Biaya Lain-lain'];

            $finishUrl = $orders->count() === 1
                ? config('app.frontend_url') . '/order/' . $orders->first()->id
                : config('app.frontend_url') . '/transaction/' . $receipt;

            $payload = [
                'transaction_details' => [
                    'order_id' => $receipt,
                    'gross_amount' => $totalPrice,
                ],
                'item_details' => $itemDetails,
                'customer_details' => [
                    'first_name' => $user->name,
                    'email' => $user->email,
                    'phone' => $user->phone ?? '',
                ],
                'callbacks' => [
                    'finish' => $finishUrl,
                ],
            ];

            if ($payMethod) {
                $payload['enabled_payments'] = [$payMethod];
            }

            $snap = Snap::createTransaction($payload);

            $transaction->update(['link_payment' => $snap->redirect_url]);

            $lines->each(function (array $line) {
                $line['product']->decrement('quantity', $line['quantity']);
                $line['nego']?->update(['status' => 'used']);
            });

            return [
                'transaction_id' => $transaction->id,
                'receipt' => $receipt,
                'subtotal' => $subtotal,
                'fees' => self::APP_FEE + self::OTHER_FEE,
                'total_price' => $totalPrice,
                'payment_url' => $snap->redirect_url,
                'snap_token' => $snap->token,
                'order' => ['id' => $orders->first()->id],
                'orders' => $orders->values()->map(fn (Order $order, int $i) => [
                    'id' => $order->id,
                    'product_id' => $order->product_id,
                    'product_name' => $lines[$i]['product']->name,
                    'quantity' => $order->quantity,
                    'price' => $lines[$i]['unit_price'],
                    'total_price' => $lines[$i]['subtotal'],
                ])->all(),
            ];
        });
    }

    public function cancel(Transaction $transaction): bool
    {
        return DB::transaction(function () use ($transaction) {
            $transaction = Transaction::whereKey($transaction->id)->lockForUpdate()->first();

            if (!$transaction || $transaction->status === 'cancelled') {
                return false;
            }

            $orders = $transaction->orders()->get();

            $transaction->orders()->update(['status' => 'cancelled']);
            $transaction->update(['status' => 'cancelled', 'link_payment' => null]);

            $activeProductIds = Product::whereKey($orders->pluck('product_id'))->pluck('id');

            foreach ($orders as $order) {
                if (!$activeProductIds->contains($order->product_id)) {
                    continue;
                }

                Product::whereKey($order->product_id)->increment('quantity', $order->quantity);

                if ($order->nego_id) {
                    Nego::whereKey($order->nego_id)->where('status', 'used')->update(['status' => 'accepted']);
                }

                if ($transaction->from_cart) {
                    $cart = Cart::firstOrNew([
                        'user_id' => $transaction->user_id,
                        'product_id' => $order->product_id,
                    ]);
                    $cart->quantity = ($cart->exists ? $cart->quantity : 0) + $order->quantity;
                    $cart->save();
                }
            }

            return true;
        });
    }

    public function cancelAtGateway(string $receipt): void
    {
        try {
            $status = MidtransTransaction::status($receipt);

            if (isset($status->transaction_status)) {
                MidtransTransaction::cancel($receipt);
            }
        } catch (\Exception $e) {
            Log::warning("Midtrans cancel skipped for {$receipt}: " . $e->getMessage());
        }
    }

    private function resolveNego(User $user, Product $product, ?int $negoId, bool $autoNego): ?Nego
    {
        if ($negoId) {
            $nego = $user->nego()->lockForUpdate()->find($negoId);

            if (!$nego || $nego->status !== 'accepted') {
                throw new CheckoutException('Invalid or inactive negotiation');
            }
            if ((int) $nego->product_id !== (int) $product->id) {
                throw new CheckoutException('Negotiation ID does not match the request');
            }

            return $nego;
        }

        if (!$autoNego) {
            return null;
        }

        return $user->nego()
            ->where('product_id', $product->id)
            ->where('status', 'accepted')
            ->latest()
            ->lockForUpdate()
            ->first();
    }
}
