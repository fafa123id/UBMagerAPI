<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CartResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $product = $this->product;
        $price = (float) $product->price;
        $negoPrice = $this->nego_price !== null ? (float) $this->nego_price : null;
        $unitPrice = $negoPrice ?? $price;

        return [
            'id' => $this->id,
            'quantity' => $this->quantity,
            'price' => $price,
            'nego_price' => $negoPrice,
            'unit_price' => $unitPrice,
            'subtotal' => $unitPrice * $this->quantity,
            'is_available' => $product->status === 'available' && (int) $product->quantity >= $this->quantity,
            'product' => [
                'id' => $product->id,
                'name' => $product->name,
                'category' => $product->category,
                'type' => $product->type,
                'image1' => $product->image1,
                'stock' => (int) $product->quantity,
                'status' => $product->status,
                'seller' => [
                    'id' => $product->user?->id,
                    'name' => $product->user?->name,
                ],
            ],
            'created_at' => $this->created_at?->toDateTimeString(),
            'updated_at' => $this->updated_at?->toDateTimeString(),
        ];
    }
}
