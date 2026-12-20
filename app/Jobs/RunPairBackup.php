<?php

namespace App\Jobs;

use App\Models\BackupPairRun;
use App\Services\Pairs\PairBackupService;

class RunPairBackup extends StepwiseJob
{
    public function __construct(
        public BackupPairRun $run
    ) {}

    protected function step(): bool
    {
        return app(PairBackupService::class)->step($this->run);
    }

    protected function recover(string $reason): bool
    {
        return app(PairBackupService::class)->recover($this->run, $reason);
    }

    protected function next(): void
    {
        self::dispatch($this->run);
    }

    protected function lockName(): string
    {
        return "pair-backup-{$this->run->id}";
    }
}
