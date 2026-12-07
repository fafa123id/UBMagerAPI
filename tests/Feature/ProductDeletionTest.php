<?php

namespace Tests\Feature;

use App\Models\Cart;
use App\Models\Favorite;
use App\Models\Nego;
use App\Models\Order;
use App\Models\Product;
use App\Models\Transaction;
use App\Models\User;
use App\Repositories\Abstract\ProductRepositoryInterface;
use App\Repositories\Abstract\UserRepositoryInterface;
use App\Services\CheckoutService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProductDeletionTest extends TestCase
{
    use RefreshDatabase;

    private User $seller;
    private User $buyer;
    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seller = User::factory()->create(['username' => 'seller']);
        $this->buyer = User::factory()->create(['username' => 'buyer']);
        $this->product = Product::create([
            'name' => 'Kalkulator Casio',
            'type' => 'barang',
            'category' => 'elektronik',
            'quantity' => 5,
            'price' => 50000,
            'status' => 'available',
            'user_id' => $this->seller->id,
            'image1' => 'products/casio.jpg',
        ]);

        $this->actingAs($this->seller);
    }

    public function test_product_without_active_orders_is_soft_deleted(): void
    {
        $order = $this->makeOrder('success', 'finished');

        $response = $this->repository()->delete($this->product->id)->response();

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSoftDeleted($this->product);
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'status' => 'finished']);
        $this->assertSame('Kalkulator Casio', $order->fresh()->product->name);
    }

    public function test_deletion_is_rejected_while_orders_are_active(): void
    {
        $this->makeOrder('pending', 'pending');
        $this->makeOrder('success', 'processed');

        $response = $this->repository()->delete($this->product->id)->response();
        $body = $response->getData(true);

        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame(['unpaid_orders' => 1, 'ongoing_orders' => 1], $body['data']);
        $this->assertNotSoftDeleted($this->product);
    }

    public function test_forced_deletion_cancels_unpaid_and_keeps_paid_orders(): void
    {
        $unpaid = $this->makeOrder('pending', 'pending');
        $shipping = $this->makeOrder('success', 'processed');
        Cart::create(['user_id' => $this->buyer->id, 'product_id' => $this->product->id, 'quantity' => 1]);
        Favorite::create(['user_id' => $this->buyer->id, 'product_id' => $this->product->id]);
        $nego = Nego::create([
            'user_id' => $this->buyer->id,
            'product_id' => $this->product->id,
            'nego_price' => 45000,
            'status' => 'accepted',
        ]);

        $this->partialMock(CheckoutService::class, function ($mock) use ($unpaid) {
            $mock->shouldReceive('cancelAtGateway')->once()->with($unpaid->transaction->receipt);
        });

        $response = $this->repository()->delete($this->product->id, true)->response();

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSoftDeleted($this->product);
        $this->assertDatabaseHas('orders', ['id' => $unpaid->id, 'status' => 'cancelled']);
        $this->assertDatabaseHas('transactions', ['id' => $unpaid->transaction_id, 'status' => 'cancelled']);
        $this->assertDatabaseHas('orders', ['id' => $shipping->id, 'status' => 'processed']);
        $this->assertDatabaseMissing('carts', ['product_id' => $this->product->id]);
        $this->assertDatabaseMissing('favorites', ['product_id' => $this->product->id]);
        $this->assertSame('cancelled', $nego->fresh()->status);
        $this->assertSame(5, (int) Product::withTrashed()->find($this->product->id)->quantity);
    }

    public function test_seller_still_sees_orders_of_deleted_product(): void
    {
        $order = $this->makeOrder('success', 'processing');

        $this->product->delete();

        $this->assertTrue($this->seller->ordersThroughProducts()->whereKey($order->id)->exists());
    }

    public function test_database_refuses_hard_delete_of_ordered_product(): void
    {
        $this->makeOrder('success', 'finished');

        $this->expectException(QueryException::class);

        $this->product->forceDelete();
    }

    public function test_user_with_order_history_cannot_be_deleted(): void
    {
        $this->makeOrder('success', 'finished');

        $users = $this->app->make(UserRepositoryInterface::class);

        $this->assertSame(409, $users->delete($this->buyer->id)->getStatusCode());
        $this->assertSame(409, $users->delete($this->seller->id)->getStatusCode());
        $this->assertDatabaseHas('users', ['id' => $this->buyer->id]);
    }

    public function test_database_refuses_hard_delete_of_user_with_transactions(): void
    {
        $this->makeOrder('success', 'finished');

        $this->expectException(QueryException::class);

        $this->buyer->delete();
    }

    private function makeOrder(string $transactionStatus, string $orderStatus): Order
    {
        $transaction = Transaction::create([
            'user_id' => $this->buyer->id,
            'total_price' => 53000,
            'payment_method' => 'midtrans',
            'status' => $transactionStatus,
            'receipt' => 'TRX-' . uniqid(),
        ]);

        return Order::create([
            'user_id' => $this->buyer->id,
            'transaction_id' => $transaction->id,
            'product_id' => $this->product->id,
            'product_name' => $this->product->name,
            'unit_price' => 50000,
            'quantity' => 1,
            'total_price' => 50000,
            'status' => $orderStatus,
        ]);
    }

    private function repository(): ProductRepositoryInterface
    {
        return $this->app->make(ProductRepositoryInterface::class);
    }
}
