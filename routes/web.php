<?php

use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Laravel\Fortify\Features;

Route::get('/', function () {
    return Inertia::render('welcome', [
        'canRegister' => Features::enabled(Features::registration()),
    ]);
})->name('home');

Route::middleware(['auth', 'verified', \App\Http\Middleware\EnsureOwner::class])->group(function () {
    Route::get('dashboard', function (\Illuminate\Http\Request $request) {
        $user = $request->user();
        $connections = $user->connections()->count();
        $recentBackups = $user->backupOperations()->with(['sourceConnection', 'destinationConnection'])
            ->orderBy('created_at', 'desc')
            ->limit(5)
            ->get();
        $stats = [
            'total_backups' => $user->backupOperations()->count(),
            'successful_backups' => $user->backupOperations()->where('status', 'completed')->count(),
            'failed_backups' => $user->backupOperations()->where('status', 'failed')->count(),
            'total_connections' => $connections,
        ];

        return Inertia::render('dashboard', [
            'connections' => $connections,
            'recentBackups' => $recentBackups,
            'stats' => $stats,
        ]);
    })->name('dashboard');

    // Google OAuth Routes
    Route::get('oauth/google/redirect', [\App\Http\Controllers\GoogleOAuthController::class, 'redirect'])->name('oauth.google.redirect');
    Route::get('oauth/google/callback', [\App\Http\Controllers\GoogleOAuthController::class, 'callback'])->name('oauth.google.callback');

    // Google Drive Folder API Routes
    Route::prefix('api/google-drive/folders')->group(function () {
        Route::get('/', [\App\Http\Controllers\GoogleDriveFolderController::class, 'index'])->name('google-drive.folders.index');
        Route::post('/', [\App\Http\Controllers\GoogleDriveFolderController::class, 'store'])->name('google-drive.folders.store');
        Route::get('/search', [\App\Http\Controllers\GoogleDriveFolderController::class, 'search'])->name('google-drive.folders.search');
        Route::get('/{id}', [\App\Http\Controllers\GoogleDriveFolderController::class, 'show'])->name('google-drive.folders.show');
    });

    // Local Storage Folder API Routes
    Route::prefix('api/local-storage/folders')->group(function () {
        Route::get('/', [\App\Http\Controllers\LocalStorageFolderController::class, 'index'])->name('local-storage.folders.index');
        Route::post('/', [\App\Http\Controllers\LocalStorageFolderController::class, 'store'])->name('local-storage.folders.store');
    });

    // Neo4j server identity check
    Route::post('api/neo4j/fingerprint', \App\Http\Controllers\Neo4jFingerprintController::class)->middleware('throttle:20,1')->name('neo4j.fingerprint');

    // Connection Management Routes
    Route::get('connections/create/google-drive', [\App\Http\Controllers\ConnectionController::class, 'createGoogleDrive'])->name('connections.create.google-drive');
    Route::get('connections/{connection}/duplicate', [\App\Http\Controllers\ConnectionController::class, 'duplicate'])->name('connections.duplicate');
    Route::resource('connections', \App\Http\Controllers\ConnectionController::class)->except('show');

    // Backup Management Routes
    Route::resource('backups', \App\Http\Controllers\BackupController::class)->only(['index', 'create', 'store', 'show']);
    Route::post('backups/{backup}/pause', [\App\Http\Controllers\BackupController::class, 'pause'])->name('backups.pause');
    Route::post('backups/{backup}/cancel', [\App\Http\Controllers\BackupController::class, 'cancel'])->name('backups.cancel');
    Route::post('backups/{backup}/resume', [\App\Http\Controllers\BackupController::class, 'resume'])->name('backups.resume');
    Route::post('backups/{backup}/protect', [\App\Http\Controllers\BackupController::class, 'toggleProtection'])->name('backups.protect');

    // Restore Management Routes
    Route::get('backups/{backup}/restore', [\App\Http\Controllers\RestoreController::class, 'create'])->name('restores.create');
    Route::post('backups/{backup}/restore', [\App\Http\Controllers\RestoreController::class, 'store'])->name('restores.store');
    Route::get('restores/{restore}', [\App\Http\Controllers\RestoreController::class, 'show'])->name('restores.show');

    // Schedule Management Routes
    Route::resource('schedules', \App\Http\Controllers\ScheduleController::class);
    Route::post('schedules/{schedule}/toggle', [\App\Http\Controllers\ScheduleController::class, 'toggle'])->name('schedules.toggle');
    Route::post('schedules/{schedule}/run', [\App\Http\Controllers\ScheduleController::class, 'runNow'])->name('schedules.run');

    // Pair Routes: a source and a destination joined once
    Route::get('pairs/sources/{connection}/databases', [\App\Http\Controllers\Pairs\PairSourceController::class, 'databases'])->name('pairs.sources.databases');
    Route::post('pairs/sources', [\App\Http\Controllers\Pairs\PairSourceController::class, 'store'])->name('pairs.sources.store');
    Route::resource('pairs', \App\Http\Controllers\Pairs\PairController::class);
    Route::post('pairs/{pair}/run', [\App\Http\Controllers\Pairs\PairController::class, 'run'])->name('pairs.run');
    Route::post('pairs/{pair}/toggle', [\App\Http\Controllers\Pairs\PairController::class, 'toggle'])->name('pairs.toggle');
    Route::scopeBindings()->group(function () {
        Route::post('pairs/{pair}/runs/{run}/retry', [\App\Http\Controllers\Pairs\PairController::class, 'retry'])->name('pairs.runs.retry');
        Route::post('pairs/{pair}/runs/{run}/stop', [\App\Http\Controllers\Pairs\PairController::class, 'stop'])->name('pairs.runs.stop');
        Route::post('pairs/{pair}/runs/{run}/restores', [\App\Http\Controllers\Pairs\PairRestoreController::class, 'store'])->name('pairs.restores.store');
    });
    Route::get('pairs/{pair}/restores/{restore}', [\App\Http\Controllers\Pairs\PairRestoreController::class, 'show'])->name('pairs.restores.show');

    // Retention Settings Routes
    Route::get('settings/retention', [\App\Http\Controllers\RetentionSettingsController::class, 'index'])->name('settings.retention');
    Route::put('settings/retention', [\App\Http\Controllers\RetentionSettingsController::class, 'update'])->name('settings.retention.update');
    Route::get('settings/cleanup/preview', [\App\Http\Controllers\RetentionSettingsController::class, 'cleanupPreview'])->name('settings.cleanup.preview');
    Route::post('settings/cleanup', [\App\Http\Controllers\RetentionSettingsController::class, 'runCleanup'])->name('settings.cleanup.run');
});

require __DIR__.'/settings.php';
