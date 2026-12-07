<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\ProductResource;
use App\Http\Resources\successReturn;
use App\Models\Product;
use App\Repositories\Abstract\ProductRepositoryInterface;
use Illuminate\Support\Facades\Storage;
use Illuminate\Http\Request;


class ProductController extends Controller
{
    protected $products;
    private $modelType = ["Barang", "Jasa"];
    private $modelCategory = [
        "Barang" => [
            "Elektronik",
            "Pakaian",
            "Buku",
            "Perabot",
            "Mainan",
            "Alat Tulis",
            "Olahraga",
            "Kesehatan",
            "Makanan & Minuman",
            "Kecantikan",
            "Otomotif",
            "Hobi",
            "Perlengkapan Rumah",
            "Alat Musik",
        ],
        "Jasa" => [
            "Jasa Pengiriman",
            "Jasa Kebersihan",
            "Jasa Perbaikan",
            "Jasa Desain",
            "Jasa Konsultasi",
            "Jasa Fotografi",
            "Jasa Transportasi",
            "Jasa Hiburan"
        ]
    ];
    public function __construct(ProductRepositoryInterface $products)
    {
        $this->products = $products;
    }
    public function getPageCount(Request $request)
    {
        $type = $request->query("type");
        $category = $request->query("category");
        $query = $request->query("query");
        $perpage = $request->query("perpage", 10);
        $queries = $query ? $query : null;
        $typeList = $type && $type !== 'all' ? array_map('trim', explode(',', $type)) : null;
        $categoryList = $category && $category !== 'all' ? array_map('trim', explode(',', $category)) : null;
        $pageCount = $this->products->getPageCount($typeList, $categoryList, $queries, $perpage);
        return new successReturn(
            [
                'status' => 200,
                'message' => 'Page count retrieved successfully',
                'data' => [
                    'page_count' => $pageCount,
                ],
            ]
        );
    }
    /**
     * GET: /api/product
     * 
     * Display a listing of the products.
     * This method retrieves all products based on the provided type, category, and query parameters.
     */
    public function index(Request $request)
    {
        $type = $request->query("type");
        $category = $request->query("category");
        $query = $request->query("query");
        $limit = $request->query("limit");
        $page = $request->query("page", 1);
        $perpage = $request->query("perpage", 10);
        $queries = $query ? $query : null;
        $typeList = $type && $type !== 'all' ? array_map('trim', explode(',', $type)) : null;
        $categoryList = $category && $category !== 'all' ? array_map('trim', explode(',', $category)) : null;
        return new successReturn(
            [
                'status' => 200,
                'message' => 'Product retrieved successfully',
                'data' => ProductResource::collection($this->products->all($typeList, $categoryList, $queries, $limit, $page, $perpage)),
            ]
        );
    }

    public function options()
    {
        return response()->json([
            'success' => true,
            'data' => [
                'types' => $this->modelType,
                'categories' => $this->modelCategory,
            ],
        ], 200);
    }

    public function myProducts(Request $request)
    {
        $request->validate([
            'status' => 'sometimes|in:available,unavailable',
            'query' => 'sometimes|nullable|string|max:100',
        ]);

        $products = auth()->user()->product()
            ->with(['user', 'ratings'])
            ->when($request->query('status'), fn ($q, $status) => $q->where('status', $status))
            ->when($request->query('query'), fn ($q, $query) => $q->whereLike('name', '%' . $query . '%'))
            ->latest()
            ->get();

        return response()->json([
            'success' => true,
            'data' => ProductResource::collection($products),
        ], 200);
    }

    /**
     * GET: /api/product/{id}
     * 
     * Display a specific product by ID.
     * This method retrieves a product by its ID.
     */
    public function show($id)
    {
        return $this->products->find($id);
    }

    /**
     * GET: /api/product-type
     * 
     * Get all product's type.
     * This method retrieves all products of a specific type.
     */
    public function getType()
    {
        return $this->products->getType();
    }

    /**
     * GET: /api/product-category/{type}
     * 
     * Get all product's category by type.
     * This method retrieves all categories of products based on the provided type.
     */
    public function getCategoryByType($type)
    {
        return $this->products->getCategoryByType($type);
    }

    /**
     * POST: /api/product
     * 
     * Store a newly created product for seller.
     * This method allows the authenticated user to create a new product with the provided details.
     * @authenticated
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string',
            'type' => 'required|string|in:' . implode(',', $this->modelType),
            'category' => 'required|string|in:' . implode(',', $this->modelCategory[$request->type] ?? []),
            'description' => 'required|string',
            'quantity' => 'nullable|integer|min:0',
            'price' => 'required|numeric|min:0',
            'status' => 'in:available,unavailable',
            'image1' => 'required|image|mimes:jpeg,png,jpg|max:2048',
            'image2' => 'nullable|image|mimes:jpeg,png,jpg|max:2048',
            'image3' => 'nullable|image|mimes:jpeg,png,jpg|max:2048',
        ],
        [
            'type.in' => 'The selected type is invalid. (supported types: Barang, Jasa)',
            'category.in' => 'The selected category is invalid for the given type.',
        ]);
        if (request()->hasFile('image1')) {
            $validated['image1'] = config('filesystems.disks.s3.url') . $request->file('image1')->store('images', 's3');
        }
        if (request()->hasFile('image2')) {
            $validated['image2'] = config('filesystems.disks.s3.url') . $request->file('image2')->store('images', 's3');
        }
        if (request()->hasFile('image3')) {
            $validated['image3'] = config('filesystems.disks.s3.url') . $request->file('image3')->store('images', 's3');
        }
        return $this->products->create($validated);
    }

    /**
     * PUT: /api/product/{id}
     * 
     * Update the specified product by ID for seller.
     * This method allows the authenticated user to update an existing product with the provided details.
     * @authenticated
     */
    public function update(Request $request, $id)
    {
        $validated = $request->validate([
            'name' => 'sometimes|required|string',
            'type' => 'sometimes|required|string',
            'category' => 'sometimes|required|string',
            'description' => 'sometimes|required|string',
            'quantity' => 'sometimes|nullable|integer|min:0',
            'price' => 'sometimes|required|numeric|min:0',
            'status' => 'in:available,unavailable',
            'image1' => 'sometimes|required|image|mimes:jpeg,png,jpg|max:2048',
            'image2' => 'sometimes|nullable|image|mimes:jpeg,png,jpg|max:2048',
            'image3' => 'sometimes|nullable|image|mimes:jpeg,png,jpg|max:2048',
        ]);
        $product = auth()->user()->product()->findOrFail($id);
        if ($request->hasFile('image1')) {
            Storage::disk('s3')->delete($product->image1);
            $validated['image1'] = config('filesystems.disks.s3.url') . $request->file('image1')->store('images', 's3');
        }
        if ($request->hasFile('image2')) {
            // Delete the old image2 if it exists
            if ($product->image2 && Storage::disk('s3')->exists($product->image2)) {
                Storage::disk('s3')->delete($product->image2);
            }
            $validated['image2'] = config('filesystems.disks.s3.url') . $request->file('image2')->store('images', 's3');
        }
        if ($request->hasFile('image3')) {
            // Delete the old image3 if it exists
            if ($product->image3 && Storage::disk('s3')->exists($product->image3)) {
                Storage::disk('s3')->delete($product->image3);
            }
            $validated['image3'] = config('filesystems.disks.s3.url') . $request->file('image3')->store('images', 's3');
        }
        $updated = $this->products->update($id, $validated);

        return $updated;
    }

    /**
     * DELETE: /api/product/{id}
     * 
     * Remove the specified product by ID for seller.
     * This method allows the authenticated user to delete a product by its ID.
     * Returns 409 while the product still has active orders unless `force` is true.
     * With `force`, unpaid transactions are cancelled and paid orders continue to completion.
     * @authenticated
     */
    public function destroy(Request $request, $id)
    {
        return $this->products->delete($id, $request->boolean('force'));
    }
    public function isFavorited($id)
    {
        $product = Product::findOrFail($id);
        $isFavorited = $product->isFavoritedByAuthUser();

        return new successReturn(
            [
                'status' => 200,
                'message' => 'Favorite status retrieved successfully',
                'data' => [
                    'is_favorited' => $isFavorited,
                ],
            ]
        );
    }
}
