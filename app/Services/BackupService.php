<?php

namespace App\Services;

use App\Jobs\BackupJob;
use App\Models\BackupOperation;
use App\Models\BackupSchedule;
use App\Models\Connection;
use App\Models\User;

class BackupService
{
    public function initiateBackup(Connection $source, Connection $destination, ?BackupSchedule $schedule = null): BackupOperation
    {
        // Scheduled backups run from cron, where nobody is logged in, so the owner comes from the schedule
        $operation = BackupOperation::create([
            'user_id' => $schedule?->user_id ?? auth()->id(),
            'source_connection_id' => $source->id,
            'destination_connection_id' => $destination->id,
            'backup_schedule_id' => $schedule?->id,
            'status' => 'pending',
        ]);

        // Dispatch backup job
        BackupJob::dispatch($operation);

        return $operation;
    }

    public function pauseBackup(BackupOperation $operation): void
    {
        if ($operation->status !== 'running') {
            throw new \Exception('Can only pause running backups');
        }

        $operation->update(['status' => 'paused']);

        // Log the pause action
        app(LogService::class)->log($operation, 'info', 'Backup paused by user');
    }

    public function cancelBackup(BackupOperation $operation): void
    {
        if (! in_array($operation->status, ['running', 'paused', 'pending'])) {
            throw new \Exception('Can only cancel running, paused, or pending backups');
        }

        $operation->update([
            'status' => 'cancelled',
            'completed_at' => now(),
        ]);

        // Log the cancellation
        app(LogService::class)->log($operation, 'info', 'Backup cancelled by user');

        // Clean up any temporary files if needed
        if ($operation->archive_path && file_exists($operation->archive_path)) {
            unlink($operation->archive_path);
        }
    }

    public function resumeBackup(BackupOperation $operation): void
    {
        if ($operation->status !== 'paused') {
            throw new \Exception('Can only resume paused backups');
        }

        $operation->update(['status' => 'pending']);

        // Re-dispatch the job
        BackupJob::dispatch($operation);

        // Log the resume action
        app(LogService::class)->log($operation, 'info', 'Backup resumed by user');
    }

    public function getBackupHistory(User $user, array $filters = [], int $perPage = 10): \Illuminate\Contracts\Pagination\LengthAwarePaginator
    {
        $query = $user->backupOperations()->with(['sourceConnection', 'destinationConnection'])
            ->orderBy('created_at', 'desc');

        // Handle deleted filter
        if (! empty($filters['show_deleted']) && $filters['show_deleted'] === 'deleted') {
            $query->where('is_deleted', true);
        } else {
            $query->notDeleted();
        }

        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        if (! empty($filters['source_connection_id'])) {
            $query->where('source_connection_id', $filters['source_connection_id']);
        }

        if (! empty($filters['destination_connection_id'])) {
            $query->where('destination_connection_id', $filters['destination_connection_id']);
        }

        if (! empty($filters['date_from'])) {
            $query->where('created_at', '>=', $filters['date_from']);
        }

        if (! empty($filters['date_to'])) {
            $query->where('created_at', '<=', $filters['date_to']);
        }

        return $query->paginate($perPage)->withQueryString();
    }
}
