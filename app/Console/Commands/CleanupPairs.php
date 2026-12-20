<?php

namespace App\Console\Commands;

use App\Services\Pairs\PairRetentionService;
use Illuminate\Console\Command;

class CleanupPairs extends Command
{
    protected $signature = 'pairs:cleanup';

    protected $description = 'Delete pair backups that are past what their pair keeps';

    public function handle(PairRetentionService $retention): int
    {
        $results = $retention->pruneAll();

        $this->info("Deleted: {$results['deleted']}, failed: {$results['failed']}");

        return $results['failed'] > 0 ? Command::FAILURE : Command::SUCCESS;
    }
}
