<?php

use App\Http\Controllers\PhoneApi;
use Illuminate\Support\Facades\Route;

// Phones often share one internet connection, so only sign-in is limited by address.
Route::post('phone/connect', [PhoneApi::class, 'connect'])->middleware('throttle:20,1,phone:');
Route::post('phone/sync', [PhoneApi::class, 'sync']);
Route::post('phone/stop', [PhoneApi::class, 'stop']);
Route::post('phone/disconnect', [PhoneApi::class, 'disconnect']);
