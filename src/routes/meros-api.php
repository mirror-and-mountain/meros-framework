<?php

use Illuminate\Support\Facades\Route;
use MM\Meros\App\Controllers\MerosAPIController;
use MM\Meros\App\Middleware\AuthenticateMerosAPI;

$request = app('request');

if ($request->isMethod('GET') && $request->prefers(['application/json', 'text/html']) === 'text/html') {
    if (preg_match('#^/meros-api(?:/|$)#', $request->getPathInfo())) {
        $started = hrtime(true);
        add_filter('redirect_canonical', fn () => false);

        add_action('wp', function () use ($request, $started): void {
            global $wp_query;

            $wp_query->set_404();
            status_header(404);
            nocache_headers();
            \Illuminate\Support\Facades\Log::channel('meros-api')->warning('Meros API request.', [
                'method' => $request->method(),
                'path' => $request->getPathInfo(),
                'status' => 404,
                'duration_ms' => round((hrtime(true) - $started) / 1_000_000, 2),
            ]);
        });

        add_action('send_headers', function (): void {
            header('X-Robots-Tag: noindex, nofollow, noarchive');
        });
    }

    return;
}

Route::prefix('meros-api')->middleware(AuthenticateMerosAPI::class)->group(function (): void {
    Route::get('posts/{id}', [MerosAPIController::class, 'show'])->whereNumber('id');
    Route::get('posts/{postType}', [MerosAPIController::class, 'index'])->where('postType', '[a-zA-Z0-9_-]+');
    Route::post('posts/{id}', [MerosAPIController::class, 'update'])->whereNumber('id');
    Route::post('posts/{postType}', [MerosAPIController::class, 'store'])->where('postType', '[a-zA-Z0-9_-]+');
});