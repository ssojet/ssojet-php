<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use SSOJet\Laravel\Http\Controllers\AuthController;

/** @var array{prefix: string, middleware: list<string>, login: string, callback: string, logout: string} $routes */
$routes = config('ssojet.routes');

Route::group(['prefix' => $routes['prefix'], 'middleware' => $routes['middleware']], static function () use ($routes): void {
    Route::get($routes['login'], [AuthController::class, 'login'])->name('ssojet.login');
    Route::get($routes['callback'], [AuthController::class, 'callback'])->name('ssojet.callback');
    // POST only: a GET logout can be triggered cross-site by an <img> tag.
    Route::post($routes['logout'], [AuthController::class, 'logout'])->name('ssojet.logout');
});
