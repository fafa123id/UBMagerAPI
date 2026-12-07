<?php

use App\Http\Controllers\Api\MitraController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth:api')->group(function () {
    Route::get('/mitra/eligibility', [MitraController::class, 'eligibility']);
    Route::post('/mitra/join', [MitraController::class, 'join']);
});
