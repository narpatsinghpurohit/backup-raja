<?php

namespace App\Jobs;

use App\Models\BackupPairRestore;
use App\Services\Pairs\PairRestoreService;

class RunPairRestore extends StepwiseJob
{
    public function __construct(
        public BackupPairRestore $restore
    ) {}

    protected function step(): bool
    {
        return app(PairRestoreService::class)->step($this->restore);
    }

    protected function recover(string $reason): bool
    {
        return app(PairRestoreService::class)->recover($this->restore, $reason);
    }

    protected function next(): void
    {
        self::dispatch($this->restore);
    }

    protected function lockName(): string
    {
        return "pair-restore-{$this->restore->id}";
    }
}
