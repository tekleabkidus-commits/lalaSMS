<?php
use Illuminate\Support\Facades\Route;
Route::get('/', fn()=>response()->json(['service'=>'LalaSMS','live_sms'=>false]));
