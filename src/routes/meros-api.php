<?php

use Illuminate\Support\Facades\Route;
use MM\Meros\App\Controllers\MerosAPIController;
use MM\Meros\App\Middleware\AuthenticateMerosAPI;

Route::prefix('meros-api')->middleware(AuthenticateMerosAPI::class)->group(function (): void {
    Route::get('posts/{id}', [MerosAPIController::class, 'show'])->whereNumber('id');
    Route::get('posts/{postType}', [MerosAPIController::class, 'index'])->where('postType', '[a-zA-Z0-9_-]+');
});