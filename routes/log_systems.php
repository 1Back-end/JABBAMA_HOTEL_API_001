<?php

use Illuminate\Support\Facades\Route;
Route::apiResource('log_systems', \App\Http\Controllers\ActivityLogController::class);
