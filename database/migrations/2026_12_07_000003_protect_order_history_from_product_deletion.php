<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->softDeletes();
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->string('product_name')->nullable()->after('nego_id');
            $table->decimal('unit_price', 10, 2)->nullable()->after('product_name');
        });

        DB::table('orders')
            ->join('products', 'products.id', '=', 'orders.product_id')
            ->select('orders.id', 'orders.quantity', 'orders.total_price', 'products.name')
            ->orderBy('orders.id')
            ->chunk(500, function ($orders) {
                foreach ($orders as $order) {
                    DB::table('orders')->where('id', $order->id)->update([
                        'product_name' => $order->name,
                        'unit_price' => $order->quantity > 0
                            ? round($order->total_price / $order->quantity, 2)
                            : $order->total_price,
                    ]);
                }
            });

        Schema::table('orders', function (Blueprint $table) {
            $table->dropForeign(['product_id']);
            $table->dropForeign(['transaction_id']);
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->foreign('product_id')->references('id')->on('products')->restrictOnDelete();
            $table->foreign('transaction_id')->references('id')->on('transactions')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropForeign(['product_id']);
            $table->dropForeign(['transaction_id']);
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->foreign('product_id')->references('id')->on('products')->cascadeOnDelete();
            $table->foreign('transaction_id')->references('id')->on('transactions')->cascadeOnDelete();
            $table->dropColumn(['product_name', 'unit_price']);
        });

        Schema::table('products', function (Blueprint $table) {
            $table->dropSoftDeletes();
        });
    }
};
