<?php

namespace App\Http\Controllers;

use App\Models\BackupOperation;
use App\Models\Connection;
use App\Services\BackupService;
use Illuminate\Http\Request;
use Inertia\Inertia;

class BackupController extends Controller
{
    public function __construct(
        private BackupService $backupService
    ) {}

    public function index(Request $request)
    {
        $filters = $request->only(['status', 'source_connection_id', 'destination_connection_id', 'date_from', 'date_to', 'show_deleted']);
        $backups = $this->backupService->getBackupHistory($request->user(), $filters, 15);

        $userBackups = $request->user()->backupOperations();
        $stats = [
            'total' => (clone $userBackups)->notDeleted()->count(),
            'successful' => (clone $userBackups)->notDeleted()->where('status', 'completed')->count(),
            'failed' => (clone $userBackups)->notDeleted()->where('status', 'failed')->count(),
            'running' => (clone $userBackups)->notDeleted()->where('status', 'running')->count(),
            'deleted' => (clone $userBackups)->where('is_deleted', true)->count(),
        ];

        // Get user's connections for filter dropdowns
        $sources = $request->user()->connections()->whereIn('type', Connection::SOURCE_TYPES)->get(['id', 'name', 'type']);
        $destinations = $request->user()->connections()->whereIn('type', ['s3_destination', 'google_drive', 'local_storage'])->get(['id', 'name', 'type']);

        return Inertia::render('Backups/Index', [
            'backups' => $backups,
            'stats' => $stats,
            'filters' => $filters,
            'sources' => $sources,
            'destinations' => $destinations,
        ]);
    }

    public function create(Request $request)
    {
        $sources = $request->user()->connections()->whereIn('type', Connection::SOURCE_TYPES)->get();
        $destinations = $request->user()->connections()->whereIn('type', ['s3_destination', 'google_drive', 'local_storage'])->get();

        return Inertia::render('Backups/Create', [
            'sources' => $sources,
            'destinations' => $destinations,
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'source_connection_id' => 'required|exists:connections,id',
            'destination_connection_id' => 'required|exists:connections,id',
        ]);

        try {
            // Ensure user owns these connections
            $source = $request->user()->connections()->findOrFail($validated['source_connection_id']);
            $destination = $request->user()->connections()->findOrFail($validated['destination_connection_id']);

            $operation = $this->backupService->initiateBackup($source, $destination);

            return redirect()->route('backups.show', $operation)
                ->with('success', 'Backup initiated successfully');
        } catch (\Exception $e) {
            return back()->withErrors(['error' => $e->getMessage()]);
        }
    }

    public function show(BackupOperation $backup)
    {
        // Ensure user owns this backup
        if ($backup->user_id !== auth()->id()) {
            abort(403);
        }

        $backup->load(['sourceConnection', 'destinationConnection', 'logs', 'backupSchedule']);

        return Inertia::render('Backups/Show', [
            'backup' => $backup,
        ]);
    }

    public function pause(BackupOperation $backup)
    {
        // Ensure user owns this backup
        if ($backup->user_id !== auth()->id()) {
            abort(403);
        }

        try {
            $this->backupService->pauseBackup($backup);

            return back()->with('success', 'Backup paused');
        } catch (\Exception $e) {
            return back()->withErrors(['error' => $e->getMessage()]);
        }
    }

    public function cancel(BackupOperation $backup)
    {
        // Ensure user owns this backup
        if ($backup->user_id !== auth()->id()) {
            abort(403);
        }

        try {
            $this->backupService->cancelBackup($backup);

            return back()->with('success', 'Backup cancelled');
        } catch (\Exception $e) {
            return back()->withErrors(['error' => $e->getMessage()]);
        }
    }

    public function resume(BackupOperation $backup)
    {
        // Ensure user owns this backup
        if ($backup->user_id !== auth()->id()) {
            abort(403);
        }

        try {
            $this->backupService->resumeBackup($backup);

            return back()->with('success', 'Backup resumed');
        } catch (\Exception $e) {
            return back()->withErrors(['error' => $e->getMessage()]);
        }
    }

    public function toggleProtection(BackupOperation $backup)
    {
        // Ensure user owns this backup
        if ($backup->user_id !== auth()->id()) {
            abort(403);
        }

        $backup->update(['is_protected' => ! $backup->is_protected]);

        $message = $backup->is_protected
            ? 'Backup protected from cleanup'
            : 'Backup protection removed';

        return back()->with('success', $message);
    }
}
