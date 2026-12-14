<?php

use App\Http\Controllers\Gateway;
use Illuminate\Support\Facades\Route;

Route::post('gateway/enroll', [Gateway::class, 'enroll'])->middleware('throttle:10,1');
Route::post('gateway/heartbeat', [Gateway::class, 'heartbeat'])->middleware('throttle:120,1');
Route::post('gateway/rotate', [Gateway::class, 'heartbeat'])->middleware('throttle:10,1');
