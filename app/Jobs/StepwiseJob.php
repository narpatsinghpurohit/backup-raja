<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Facades\Cache;

/**
 * Does one step of a long piece of work and queues itself again for the next,
 * so that only a single database, not the whole cluster, has to fit in one hour.
 */
abstract class StepwiseJob implements ShouldQueue
{
    use Queueable;

    public const TIMEOUT = 3600;

    public int $timeout = self::TIMEOUT;

    /** A step records its own failures and must never be repeated by the queue. */
    public int $tries = 1;

    public bool $deleteWhenMissingModels = true;

    /**
     * @return bool whether there is more to do
     */
    abstract protected function step(): bool;

    /**
     * @return bool whether there is more to do
     */
    abstract protected function recover(string $reason): bool;

    abstract protected function next(): void;

    abstract protected function lockName(): string;

    public function handle(): void
    {
        $lock = Cache::lock($this->lockName(), self::TIMEOUT + 60);

        if (! $lock->get()) {
            return; // Another worker has this one
        }

        try {
            $more = $this->step();
        } finally {
            $lock->release();
        }

        if ($more) {
            $this->next();
        }
    }

    public function failed(?\Throwable $e): void
    {
        $timedOut = $e instanceof TimeoutExceededException;

        // After the queue's retry_after a second worker picks the job up and gives it back,
        // even though the first one is still busy with it
        if ($e instanceof MaxAttemptsExceededException && ! $timedOut && $this->isRunning()) {
            return;
        }

        $this->resume($timedOut
            ? 'Stopped after one hour, the longest a single file may take.'
            : 'The worker stopped in the middle of this file.');
    }

    /**
     * Continue after a worker disappeared without a word.
     */
    public function resume(string $reason): void
    {
        Cache::lock($this->lockName())->forceRelease();

        if ($this->recover($reason)) {
            $this->next();
        }
    }

    private function isRunning(): bool
    {
        $lock = Cache::lock($this->lockName(), 1);

        if ($lock->get()) {
            $lock->release();

            return false;
        }

        return true;
    }
}
