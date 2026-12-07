<?php
namespace App\Repositories\Concrete;

use App\Http\Resources\failReturn;
use App\Http\Resources\ProductResource;
use App\Http\Resources\successReturn;
use App\Models\Product;
use App\Models\Transaction;
use App\Repositories\Abstract\ProductRepositoryInterface;
use App\Services\CheckoutService;
use Illuminate\Support\Facades\DB;

class ProductRepository implements ProductRepositoryInterface
{
    private const UNPAID_ORDER_STATUSES = ['pending'];
    private const ONGOING_ORDER_STATUSES = ['pending_review', 'processing', 'processed'];

    public function __construct(private CheckoutService $checkoutService)
    {
    }

    private function buildQuery($type, $category, $query)
    {
        $products = Product::with(['user', 'ratings']);
        if ($type) {
            $products->whereIn('type', $type);
        }
        if ($category) {
            $products->whereIn('category', $category);
        }
        if ($query) {
            $products->where(function ($q) use ($query) {
                $q->whereLike('name', '%' . $query . '%')
                  ->orWhereHas('user', function ($userQuery) use ($query) {
                      $userQuery->whereLike('name', '%' . $query . '%');
                  });
            });
        }
        $products->orderBy('quantity', 'desc');
        return $products;
    }
    public function getPageCount($type, $category, $query, $perpage)
    {
        $products = $this->buildQuery($type, $category, $query);
        return ceil($products->count() / $perpage);
    }
    public function all($type, $category , $query, $limit = null, $page = null, $perpage = null)
    {
        $products = $this->buildQuery($type, $category, $query);
        if ($page && $perpage) {
            $products->skip(($page - 1) * $perpage)->take($perpage);
        } elseif ($limit) {
            $products->limit($limit);
        }
        
        return $products->get();
    }
    public function getType()
    {
        return Product::distinct('type')->pluck('type');
    }
    public function getCategoryByType($type)
    {
        if ($type === '__all__') {
            return Product::distinct('category')->pluck('category');
        }
        return Product::where('type', $type)->distinct('category')->pluck('category');
    }
    public function find($id)
    {
        $product = Product::with(['user', 'ratings'])->find($id);
        if (!$product) {
            return new failReturn([
                'status' => 404,
                'message' => 'Product not found',
            ]);
        }
        return new successReturn(
            [
                'status' => 200,
                'message' => 'Product retrieved successfully',
                'data' => new ProductResource($product),
            ]
        );
    }

    public function create(array $data)
    {
        $product = auth()->user()->product()->create($data);
        return new successReturn(
            [
                'status' => 201,
                'message' => 'Product created successfully',
                'data' => new ProductResource($product),
            ]
        );
    }

    public function update($id, array $data)
    {
        $product = $this->tryCatch($id);
        if (!$product) {
            return new failReturn([
                'message' => 'Product not found',
                'status' => 404,
            ]);
        }
        $product->update($data);
        return new successReturn(
            [
                'status' => 200,
                'message' => 'Product updated successfully',
                'data' => new ProductResource($product),
            ]
        );
    }

    public function delete($id, bool $force = false)
    {
        $product = $this->tryCatch($id);
        if (!$product) {
            return new failReturn([
                'message' => 'Product not found',
                'status' => 404,
            ]);
        }

        $unpaidCount = $product->orders()->whereIn('status', self::UNPAID_ORDER_STATUSES)->count();
        $ongoingCount = $product->orders()->whereIn('status', self::ONGOING_ORDER_STATUSES)->count();

        if (!$force && ($unpaidCount > 0 || $ongoingCount > 0)) {
            return new failReturn([
                'status' => 409,
                'message' => 'Product still has active orders. Resend with force=true to delete it anyway: unpaid orders will be cancelled and paid orders must still be completed.',
                'data' => [
                    'unpaid_orders' => $unpaidCount,
                    'ongoing_orders' => $ongoingCount,
                ],
            ]);
        }

        $cancelledReceipts = DB::transaction(function () use ($product) {
            $product = Product::whereKey($product->id)->lockForUpdate()->firstOrFail();

            $product->carts()->delete();
            $product->favorites()->delete();
            $product->nego()->whereIn('status', ['pending', 'accepted'])->update(['status' => 'cancelled']);
            $product->delete();

            $transactions = Transaction::whereIn(
                'id',
                $product->orders()->whereIn('status', self::UNPAID_ORDER_STATUSES)->select('transaction_id')
            )->where('status', 'pending')->get();

            return $transactions
                ->filter(fn (Transaction $transaction) => $this->checkoutService->cancel($transaction))
                ->pluck('receipt')
                ->all();
        });

        foreach ($cancelledReceipts as $receipt) {
            $this->checkoutService->cancelAtGateway($receipt);
        }

        return new successReturn(
            [
                'status' => 200,
                'message' => 'Product deleted successfully',
                'data' => [
                    'cancelled_transactions' => count($cancelledReceipts),
                    'ongoing_orders' => $ongoingCount,
                ],
            ]
        );
    }
    private function tryCatch($id)
    {
        try {
            $product = auth()->user()->product()->findOrFail($id);
        } catch (\Exception $e) {
            return null; 
        }
        return $product;
    }
}

