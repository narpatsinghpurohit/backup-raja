<?php

namespace App\Services\Pairs;

use App\Jobs\RunPairRestore;
use App\Models\BackupPairFile;
use App\Models\BackupPairRestore;
use App\Models\BackupPairRun;
use App\Models\Connection;
use App\Services\LogService;
use Illuminate\Support\Facades\File;

/**
 * Restores files of a pair backup one after another.
 */
class PairRestoreService
{
    public function __construct(
        private PairConnector $connector,
        private PairConnections $connections,
        private LogService $logs
    ) {}

    /**
     * @param  array<int, string>  $targets  the database name to restore each file as, by file id
     */
    public function start(BackupPairRun $run, Connection $destination, array $targets, bool $replace): BackupPairRestore
    {
        $files = $run->files()->where('status', 'saved')->whereKey(array_keys($targets))->get();

        $restore = $run->restores()->create([
            'destination_connection_id' => $destination->id,
            'items' => $files->map(fn (BackupPairFile $file) => [
                'file_id' => $file->id,
                'name' => $file->name,
                'target' => $targets[$file->id],
                'status' => 'waiting',
            ])->all(),
            'replace_existing' => $replace,
            'status' => 'pending',
        ]);

        RunPairRestore::dispatch($restore);

        return $restore;
    }

    /**
     * Restore the next file.
     *
     * @return bool whether there is more to do
     */
    public function step(BackupPairRestore $restore): bool
    {
        $restore->refresh();

        if (! $restore->isActive()) {
            return false;
        }

        if ($restore->status === 'pending') {
            $restore->update(['status' => 'running', 'started_at' => now()]);
            $this->log($restore, 'info', 'Restoring into '.$this->connections->restoreTarget($restore->destinationConnection)['name']);
        }

        $index = $this->next($restore);

        if ($index !== null) {
            $this->restoreItem($restore, $index);
        }

        if ($this->next($restore) !== null) {
            return true;
        }

        $this->finish($restore);

        return false;
    }

    /**
     * Pick a restore up again after its worker died in the middle of a file.
     *
     * @return bool whether there is more to do
     */
    public function recover(BackupPairRestore $restore, string $reason): bool
    {
        $restore->refresh();

        if (! $restore->isActive()) {
            return false;
        }

        foreach ($restore->items as $index => $item) {
            if ($item['status'] === 'restoring') {
                File::deleteDirectory($this->temporaryDirectory($restore, $index));
                $this->log($restore, 'error', "{$item['name']}: {$reason}");
                $this->setItem($restore, $index, ['status' => 'failed', 'error' => $reason]);
            }
        }

        if ($this->next($restore) !== null) {
            return true;
        }

        $this->finish($restore);

        return false;
    }

    private function restoreItem(BackupPairRestore $restore, int $index): void
    {
        $item = $restore->items[$index];
        $directory = $this->temporaryDirectory($restore, $index);
        $label = $item['name'] === $item['target'] ? $item['name'] : "{$item['name']} as {$item['target']}";

        $this->setItem($restore, $index, ['status' => 'restoring']);

        try {
            File::deleteDirectory($directory);
            File::ensureDirectoryExists("{$directory}/files", 0700);

            $file = BackupPairFile::findOrFail($item['file_id']);
            $this->log($restore, 'info', "Downloading {$file->file_name}");
            $this->connector->storage($restore->run->destinationConnection)->download($file->storage_ref, "{$directory}/archive");

            $this->log($restore, 'info', "Restoring {$label}");
            $this->connector->source($restore->destinationConnection)->restore(
                "{$directory}/archive",
                "{$directory}/files",
                $item['name'],
                $item['target'],
                $restore->replace_existing,
                fn (string $level, string $message) => $this->log($restore, $level, $message)
            );

            $this->setItem($restore, $index, ['status' => 'restored']);
        } catch (\Throwable $e) {
            $message = mb_strimwidth($e->getMessage(), 0, 1000, '…');
            $this->log($restore, 'error', "{$label}: {$message}");
            $this->setItem($restore, $index, ['status' => 'failed', 'error' => $message]);
        } finally {
            File::deleteDirectory($directory);
        }
    }

    private function finish(BackupPairRestore $restore): void
    {
        $restored = count(array_filter($restore->items, fn ($item) => $item['status'] === 'restored'));
        $total = count($restore->items);

        $restore->update([
            'status' => match ($restored) {
                $total => 'completed',
                0 => 'failed',
                default => 'partial',
            },
            'completed_at' => now(),
        ]);

        $this->log($restore, $restored === $total ? 'info' : 'error', $restored === $total
            ? 'Restore completed'
            : "{$restored} of {$total} restored");
    }

    private function next(BackupPairRestore $restore): ?int
    {
        foreach ($restore->items as $index => $item) {
            if ($item['status'] === 'waiting') {
                return $index;
            }
        }

        return null;
    }

    private function setItem(BackupPairRestore $restore, int $index, array $changes): void
    {
        $items = $restore->items;
        $items[$index] = [...$items[$index], ...$changes];
        $restore->update(['items' => $items]);
    }

    private function log(BackupPairRestore $restore, string $level, string $message): void
    {
        $this->logs->log($restore, $level, $message);
    }

    private function temporaryDirectory(BackupPairRestore $restore, int $index): string
    {
        return storage_path("app/temp/pairs/restore-{$restore->id}-{$index}");
    }
}
