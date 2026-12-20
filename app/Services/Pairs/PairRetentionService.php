<?php

namespace App\Services\Pairs;

use App\Models\BackupPair;
use App\Models\BackupPairRun;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

class PairRetentionService
{
    public function __construct(
        private PairConnector $connector
    ) {}

    /**
     * Delete the backups of a pair that its "keep" setting no longer covers.
     *
     * @return array{deleted: int, failed: int}
     */
    public function prune(BackupPair $pair): array
    {
        $results = ['deleted' => 0, 'failed' => 0];

        foreach ($this->expired($pair) as $run) {
            try {
                $this->delete($run);
                $results['deleted']++;
            } catch (\Throwable $e) {
                // Kept in the list, so the next cleanup tries it again
                $results['failed']++;
                Log::error("Old pair backup {$run->id} could not be deleted: {$e->getMessage()}");
            }
        }

        return $results;
    }

    public function pruneAll(): array
    {
        $results = ['deleted' => 0, 'failed' => 0];

        foreach (BackupPair::whereNotNull('retention_count')->orWhereNotNull('retention_days')->get() as $pair) {
            foreach ($this->prune($pair) as $key => $count) {
                $results[$key] += $count;
            }
        }

        return $results;
    }

    /**
     * @return Collection<int, BackupPairRun>
     */
    public function expired(BackupPair $pair): Collection
    {
        // Only complete backups count, or a database that keeps failing would push out the last good copy of it
        $complete = $pair->runs()->where('status', 'completed')->latest('id')->get();

        if (! $complete->count() || (! $pair->retention_count && ! $pair->retention_days)) {
            return collect();
        }

        $oldestKept = $complete->first();

        foreach ($complete as $index => $run) {
            $withinCount = ! $pair->retention_count || $index < $pair->retention_count;
            $withinDays = ! $pair->retention_days || $run->created_at->gte(now()->subDays($pair->retention_days));

            if ($withinCount && $withinDays) {
                $oldestKept = $run;
            }
        }

        return $pair->runs()
            ->where('id', '<', $oldestKept->id)
            ->whereNotIn('status', BackupPairRun::ACTIVE)
            ->whereDoesntHave('restores', fn ($query) => $query->active())
            ->get();
    }

    private function delete(BackupPairRun $run): void
    {
        if ($run->folder_ref) {
            $this->connector->storage($run->destinationConnection)
                ->deleteFolder($run->folder_ref, $run->files()->whereNotNull('storage_ref')->pluck('storage_ref')->all());
        }

        $run->delete();
    }
}
