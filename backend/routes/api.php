<?php

use App\Http\Controllers\Gateway;
use Illuminate\Support\Facades\Route;

Route::post('gateway/enroll', [Gateway::class, 'enroll'])->middleware('throttle:10,1,enroll:');
Route::post('gateway/heartbeat', [Gateway::class, 'heartbeat'])->middleware('throttle:120,1,heartbeat:');
Route::post('gateway/rotate', [Gateway::class, 'heartbeat'])->middleware('throttle:10,1,rotate:');
use App\Access;
use App\Http\Controllers\Campaigns;
use App\Http\Controllers\Pilot;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

Route::middleware(['auth:sanctum', 'throttle:60,1,external:'])->prefix('v1')->group(function () {
    Route::middleware(Access::class.':tenant,campaigns')->group(function () {
        Route::post('messages', [Campaigns::class, 'submit']);
        Route::get('senders', [Campaigns::class, 'senders']);
        Route::delete('messages/{id}', [Campaigns::class, 'cancel']);
    });
    foreach (['campaigns', 'messages'] as $resource) {
        Route::get($resource.'/{id}', [Campaigns::class, 'show'])->middleware(Access::class.':tenant,reports');
    }
    Route::get('balance', fn (Request $r) => DB::table('tenants')->select('balance', 'free_segments', 'credit_limit', 'price')->find($r->user()->tenant_id))->middleware(Access::class.':tenant,billing');
});
Route::post('gateway/journal', [Gateway::class, 'heartbeat'])->middleware('throttle:120,1,journal:');

Route::post('gateway/pilot/{action}', [Pilot::class, 'device'])
    ->whereIn('action', ['review', 'claim', 'result', 'queue', 'reply', 'stop'])->middleware('throttle:120,1,pilot:');
