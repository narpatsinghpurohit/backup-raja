<?php

namespace App\Services\Pairs;

use App\Jobs\RunPairBackup;
use App\Models\BackupPair;
use App\Models\BackupPairFile;
use App\Models\BackupPairRun;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;

/**
 * Runs the backups of a pair, one file at a time, so one broken database never costs the others.
 */
class PairBackupService
{
    public function __construct(
        private PairConnector $connector,
        private PairRetentionService $retention
    ) {}

    public function start(BackupPair $pair): BackupPairRun
    {
        $run = DB::transaction(function () use ($pair) {
            $this->claim($pair);

            return $pair->runs()->create([
                'source_connection_id' => $pair->source_connection_id,
                'destination_connection_id' => $pair->destination_connection_id,
                'status' => 'pending',
                'folder' => $this->freeFolder($pair->folder.'/'.now()->format('Y-m-d_H-i-s')),
            ]);
        });

        RunPairBackup::dispatch($run);

        return $run;
    }

    /**
     * Try the files of an earlier run again that were not saved.
     */
    public function retry(BackupPairRun $run): void
    {
        DB::transaction(function () use ($run) {
            $this->claim($run->pair);

            $run->files()->whereIn('status', ['failed', 'stopped'])
                ->update(['status' => 'waiting', 'error_message' => null, 'started_at' => null, 'completed_at' => null]);

            // Without any files the run did not get as far as listing them
            $run->update([
                'status' => $run->files()->exists() ? 'running' : 'pending',
                'completed_at' => null,
                'error_message' => null,
            ]);
        });

        RunPairBackup::dispatch($run);
    }

    /**
     * The file being copied right now is dropped as soon as the worker notices.
     */
    public function stop(BackupPairRun $run): void
    {
        $stopped = BackupPairRun::whereKey($run->id)->active()->update(['status' => 'stopped', 'completed_at' => now()]);

        if ($stopped) {
            $run->files()->whereIn('status', ['waiting', ...BackupPairFile::IN_PROGRESS])
                ->update(['status' => 'stopped', 'completed_at' => now()]);
        }
    }

    /**
     * Do the next piece of work of a run.
     *
     * @return bool whether there is more to do
     */
    public function step(BackupPairRun $run): bool
    {
        $run->refresh();

        if ($run->status === 'pending' && ! $this->prepare($run)) {
            return false;
        }

        if ($run->status !== 'running') {
            return false;
        }

        if ($file = $run->files()->where('status', 'waiting')->first()) {
            $this->copy($run, $file);
        }

        if ($run->files()->where('status', 'waiting')->exists()) {
            return true;
        }

        $this->finish($run);

        return false;
    }

    /**
     * Pick a run up again after its worker died in the middle of a file.
     *
     * @return bool whether there is more to do
     */
    public function recover(BackupPairRun $run, string $reason): bool
    {
        $run->refresh();

        if (! $run->isActive()) {
            return false;
        }

        foreach ($run->files()->whereIn('status', BackupPairFile::IN_PROGRESS)->get() as $file) {
            File::deleteDirectory($this->temporaryDirectory($file));
            $file->update(['status' => 'failed', 'completed_at' => now(), 'error_message' => $reason]);
        }

        if ($run->status === 'pending') {
            $run->update(['status' => 'failed', 'completed_at' => now(), 'error_message' => $reason]);

            return false;
        }

        if ($run->files()->where('status', 'waiting')->exists()) {
            return true;
        }

        $this->finish($run);

        return false;
    }

    /**
     * Start every pair whose time has come.
     */
    public function startDue(): int
    {
        $started = 0;

        foreach (BackupPair::where('is_scheduled', true)->where('next_run_at', '<=', now())->get() as $pair) {
            // Moved on first, so a pair that cannot start is not tried again every minute
            $pair->update(['next_run_at' => $pair->nextRunDate()]);

            try {
                $this->start($pair);
                $started++;
            } catch (PairBusyException) {
                // The backup that is still running takes the place of this one
            } catch (\Throwable $e) {
                Log::error("Pair {$pair->id} could not be started: {$e->getMessage()}");
            }
        }

        return $started;
    }

    /**
     * List the files this run will make and create the folder for them.
     */
    private function prepare(BackupPairRun $run): bool
    {
        $run->update(['started_at' => $run->started_at ?? now()]);

        try {
            $files = $this->connector->source($run->sourceConnection)->files($run->pair);
            $folder = $this->connector->storage($run->destinationConnection)->createFolder($run->folder);
        } catch (\Throwable $e) {
            BackupPairRun::whereKey($run->id)->active()
                ->update(['status' => 'failed', 'completed_at' => now(), 'error_message' => $this->describe($e)]);

            return false;
        }

        // Nothing is planned when it was stopped in the meantime
        return DB::transaction(function () use ($run, $files, $folder) {
            if (! BackupPairRun::whereKey($run->id)->where('status', 'pending')->update(['status' => 'running', 'folder_ref' => $folder])) {
                return false;
            }

            $run->files()->createMany(array_map(fn ($file) => [...$file, 'status' => 'waiting'], $files));
            $run->refresh();

            return true;
        });
    }

    private function copy(BackupPairRun $run, BackupPairFile $file): void
    {
        $directory = $this->temporaryDirectory($file);

        if (! $this->move($file, ['waiting'], ['status' => 'copying', 'started_at' => now(), 'error_message' => null])) {
            return;
        }

        try {
            File::deleteDirectory($directory);
            File::ensureDirectoryExists($directory, 0700);

            $archive = $this->connector->source($run->sourceConnection)->backup($file->name, $directory);

            if (! $this->move($file, ['copying'], ['status' => 'uploading'])) {
                return;
            }

            $storage = $this->connector->storage($run->destinationConnection);
            $reference = $storage->upload($archive, $run->folder_ref, $file->file_name);

            $saved = $this->move($file, ['uploading'], [
                'status' => 'saved',
                'size' => filesize($archive),
                'storage_ref' => $reference,
                'completed_at' => now(),
            ]);

            if (! $saved) {
                $storage->deleteFile($reference);
            }
        } catch (\Throwable $e) {
            Log::error("Pair backup {$run->id} could not save {$file->name}: {$this->describe($e)}");
            $this->move($file, BackupPairFile::IN_PROGRESS, [
                'status' => 'failed',
                'completed_at' => now(),
                'error_message' => $this->describe($e),
            ]);
        } finally {
            File::deleteDirectory($directory);
        }
    }

    private function finish(BackupPairRun $run): void
    {
        $saved = $run->files()->where('status', 'saved')->count();
        $total = $run->files()->count();

        $finished = BackupPairRun::whereKey($run->id)->active()->update([
            'status' => match ($saved) {
                $total => 'completed',
                0 => 'failed',
                default => 'partial',
            },
            'completed_at' => now(),
        ]);

        if ($finished) {
            $this->retention->prune($run->pair);
        }
    }

    /**
     * Change a file only while it is in one of the given states, so a stop in between is never overwritten.
     */
    private function move(BackupPairFile $file, array $from, array $changes): bool
    {
        if (! BackupPairFile::whereKey($file->id)->whereIn('status', $from)->update($changes)) {
            return false; // Stopped, or the whole pair was deleted
        }

        $file->refresh();

        return true;
    }

    private function claim(BackupPair $pair): void
    {
        BackupPair::whereKey($pair->id)->lockForUpdate()->firstOrFail();

        if ($pair->runs()->active()->exists()) {
            throw new PairBusyException('This pair is already being backed up.');
        }
    }

    private function freeFolder(string $folder): string
    {
        for ($path = $folder, $number = 2; BackupPairRun::where('folder', $path)->exists(); $number++) {
            $path = "{$folder}-{$number}";
        }

        return $path;
    }

    private function temporaryDirectory(BackupPairFile $file): string
    {
        return storage_path("app/temp/pairs/backup-{$file->id}");
    }

    private function describe(\Throwable $e): string
    {
        return mb_strimwidth($e->getMessage(), 0, 1000, '…');
    }
}
