<?php

namespace App\Services\Pairs;

use App\Models\BackupPair;
use App\Models\BackupPairFile;
use App\Models\BackupPairRestore;
use App\Models\BackupPairRun;
use Illuminate\Support\Collection;

/**
 * What the browser gets to see of pairs. Never credentials or storage references.
 */
class PairPresenter
{
    public function __construct(
        private PairConnections $connections
    ) {}

    /**
     * @param  Collection  $sources  the owner's sources, from PairConnections
     */
    public function pair(BackupPair $pair, Collection $sources): array
    {
        $source = $sources->first(fn ($source) => in_array($pair->source_connection_id, $source['ids'], true))
            ?? $this->connections->describe($pair->sourceConnection);

        return [
            'id' => $pair->id,
            'name' => $pair->name,
            'source' => $source,
            'destination' => $this->connections->describeDestination($pair->destinationConnection),
            'folder' => $pair->folder,
            'scope' => $pair->scope,
            'databases' => $pair->databases ?? [],
            'database_count' => $this->databaseCount($pair),
            'include_users' => $pair->include_users,
            'is_scheduled' => $pair->is_scheduled,
            'frequency' => $pair->frequency,
            'cron_expression' => $pair->cron_expression,
            ...$this->cronParts($pair),
            'next_run_at' => $pair->is_scheduled ? $pair->next_run_at?->toIso8601String() : null,
            'retention_count' => $pair->retention_count,
            'retention_days' => $pair->retention_days,
        ];
    }

    public function run(BackupPairRun $run): array
    {
        return [
            'id' => $run->id,
            'status' => $run->status,
            'folder' => basename($run->folder),
            'created_at' => $run->created_at->toIso8601String(),
            'started_at' => $run->started_at?->toIso8601String(),
            'completed_at' => $run->completed_at?->toIso8601String(),
            'error_message' => $run->error_message,
            'files' => $run->files->map(fn (BackupPairFile $file) => [
                'id' => $file->id,
                'name' => $file->name,
                'file_name' => $file->file_name,
                'status' => $file->status,
                'size' => $file->size,
                'error_message' => $file->error_message,
            ])->all(),
        ];
    }

    public function restore(BackupPairRestore $restore): array
    {
        return [
            'id' => $restore->id,
            'status' => $restore->status,
            'destination' => $this->connections->restoreTarget($restore->destinationConnection),
            'replace_existing' => $restore->replace_existing,
            'backup_taken_at' => $restore->run->created_at->toIso8601String(),
            'completed_at' => $restore->completed_at?->toIso8601String(),
            'items' => $restore->items,
            'logs' => $restore->logs->map(fn ($log) => [
                'id' => $log->id,
                'level' => $log->level,
                'message' => $log->message,
                'created_at' => $log->created_at->toIso8601String(),
            ])->all(),
        ];
    }

    /**
     * How many databases the last backup found, which is the only thing known about a cluster without asking it.
     */
    private function databaseCount(BackupPair $pair): ?int
    {
        if ($pair->scope === BackupPair::SCOPE_SELECTED) {
            return count($pair->databases ?? []);
        }

        return $pair->latestRun?->files->where('name', '!=', MongoPairSource::USERS)->count() ?: null;
    }

    private function cronParts(BackupPair $pair): array
    {
        $parts = explode(' ', $pair->cron_expression ?? '');

        if (count($parts) !== 5 || in_array($pair->frequency, [null, 'hourly', 'custom'], true)) {
            return ['time' => null, 'weekday' => null, 'month_day' => null];
        }

        return [
            'time' => sprintf('%02d:%02d', $parts[1], $parts[0]),
            'weekday' => $pair->frequency === 'weekly' ? (int) $parts[4] : null,
            'month_day' => $pair->frequency === 'monthly' ? (int) $parts[2] : null,
        ];
    }
}
