<?php

use App\Http\Controllers\Api\SellerController;
use Illuminate\Support\Facades\Route;

Route::get('/sellers/{id}', [SellerController::class, 'show'])->whereNumber('id');
Route::get('/sellers/{id}/products', [SellerController::class, 'products'])->whereNumber('id');
Route::get('/sellers/{id}/reviews', [SellerController::class, 'reviews'])->whereNumber('id');
