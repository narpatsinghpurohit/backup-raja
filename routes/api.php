<?php

use App\Http\Controllers\Api\BackupLogController;
use App\Http\Middleware\EnsureOwner;
use Illuminate\Support\Facades\Route;

// Use web middleware for session-based authentication with Inertia
Route::middleware(['web', 'auth', EnsureOwner::class])->group(function () {
    Route::get('/backups/{backup}/logs', [BackupLogController::class, 'index']);
    Route::get('/backups/{backup}/status', [BackupLogController::class, 'status']);
    Route::get('/restores/{restore}/logs', [BackupLogController::class, 'restoreLogs']);
});
