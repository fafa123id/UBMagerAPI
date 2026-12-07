<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const FEES = 3000;

    public function up(): void
    {
        $orderIds = DB::table('orders')
            ->join('transactions', 'transactions.id', '=', 'orders.transaction_id')
            ->whereColumn('orders.total_price', 'transactions.total_price')
            ->where('orders.total_price', '>', self::FEES)
            ->pluck('orders.id');

        $orderIds->chunk(500)->each(function ($ids) {
            DB::table('orders')
                ->whereIn('id', $ids->all())
                ->update(['total_price' => DB::raw('total_price - ' . self::FEES)]);
        });
    }

    public function down(): void
    {
        $orderIds = DB::table('orders')
            ->join('transactions', 'transactions.id', '=', 'orders.transaction_id')
            ->whereRaw('orders.total_price + ' . self::FEES . ' = transactions.total_price')
            ->pluck('orders.id');

        $orderIds->chunk(500)->each(function ($ids) {
            DB::table('orders')
                ->whereIn('id', $ids->all())
                ->update(['total_price' => DB::raw('total_price + ' . self::FEES)]);
        });
    }
};
