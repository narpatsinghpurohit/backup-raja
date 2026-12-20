<?php

namespace App\Console\Commands;

use App\Jobs\RunPairBackup;
use App\Jobs\RunPairRestore;
use App\Jobs\StepwiseJob;
use App\Models\BackupPairFile;
use App\Models\BackupPairRestore;
use App\Models\BackupPairRun;
use App\Services\Pairs\PairBackupService;
use Illuminate\Console\Command;

class RunScheduledPairs extends Command
{
    protected $signature = 'pairs:run-scheduled';

    protected $description = 'Back up every pair that is due, and continue those whose worker disappeared';

    public function handle(PairBackupService $backups): int
    {
        $this->continueAbandoned();

        $this->info("Started {$backups->startDue()} pair backup(s)");

        return Command::SUCCESS;
    }

    private function continueAbandoned(): void
    {
        // No step may take this long, so whoever was working on it is gone
        $cutoff = now()->subSeconds(StepwiseJob::TIMEOUT + 120);
        $reason = 'The worker stopped in the middle of this file.';

        BackupPairRun::where('status', 'running')
            ->whereHas('files', fn ($query) => $query->whereIn('status', BackupPairFile::IN_PROGRESS)->where('started_at', '<', $cutoff))
            ->get()
            ->each(fn ($run) => (new RunPairBackup($run))->resume($reason));

        BackupPairRestore::where('status', 'running')->where('updated_at', '<', $cutoff)
            ->get()
            ->each(fn ($restore) => (new RunPairRestore($restore))->resume($reason));
    }
}
