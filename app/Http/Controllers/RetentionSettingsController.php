<?php

namespace App\Http\Controllers;

use App\Services\CleanupService;
use App\Services\RetentionService;
use Illuminate\Http\Request;
use Inertia\Inertia;

class RetentionSettingsController extends Controller
{
    public function __construct(
        private RetentionService $retentionService,
        private CleanupService $cleanupService
    ) {}

    public function index(Request $request)
    {
        $expiredBackups = $this->retentionService->getExpiredBackups($request->user())
            ->load(['sourceConnection', 'destinationConnection']);

        return Inertia::render('settings/retention', [
            'settings' => [
                'retention_count' => $this->retentionService->getGlobalSetting($request->user(), 'retention_count'),
                'retention_days' => $this->retentionService->getGlobalSetting($request->user(), 'retention_days'),
            ],
            'expiredBackups' => $expiredBackups,
            'expiredCount' => $expiredBackups->count(),
        ]);
    }

    public function update(Request $request)
    {
        $validated = $request->validate([
            'retention_count' => 'nullable|integer|min:1',
            'retention_days' => 'nullable|integer|min:1',
        ]);

        $this->retentionService->setGlobalSetting($request->user(), 'retention_count', $validated['retention_count'] ?? null);
        $this->retentionService->setGlobalSetting($request->user(), 'retention_days', $validated['retention_days'] ?? null);

        return back()->with('success', 'Retention settings updated');
    }

    public function cleanupPreview(Request $request)
    {
        $expiredBackups = $this->retentionService->getExpiredBackups($request->user())
            ->load(['sourceConnection', 'destinationConnection']);

        return response()->json([
            'backups' => $expiredBackups,
            'count' => $expiredBackups->count(),
        ]);
    }

    public function runCleanup(Request $request)
    {
        $results = $this->cleanupService->runCleanup($request->user());

        if ($results['failed'] > 0) {
            return back()->with('warning', "Cleanup completed with errors. Deleted: {$results['deleted']}, Failed: {$results['failed']}");
        }

        return back()->with('success', "Cleanup completed. Deleted {$results['deleted']} backup(s).");
    }
}
