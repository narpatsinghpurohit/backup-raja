<?php

namespace App\Services\Neo4j;

use App\Services\Ssh\SshConnection;
use App\Services\Ssh\SshConnectionFactory;
use App\Services\Ssh\SshException;
use App\Services\Ssh\SshResult;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;

/**
 * Backs up and restores Neo4j over SSH with Neo4j's own offline dump and load.
 */
class Neo4jServer
{
    /** Leaves time for the transfer within the one hour a job may take. */
    private const MAX_OFFLINE_SECONDS = 3000;

    private const MAX_LOST_CONTACT = 10;

    private SshConnection $ssh;

    private string $sudo;

    private string $database;

    /** @var callable(string, string): void */
    private $log;

    public function __construct(
        #[\SensitiveParameter] private array $credentials,
        SshConnectionFactory $factory
    ) {
        $this->ssh = $factory->make($credentials);
        $this->sudo = $credentials['username'] === 'root' ? '' : 'sudo -n';
        $this->database = $credentials['database'];
        $this->log = function () {};
    }

    /**
     * Check everything a backup needs. Neo4j keeps running.
     */
    public function check(): void
    {
        try {
            $this->version();
            $this->checkService();
            $this->checkDatabaseAndSpace();
        } finally {
            $this->ssh->disconnect();
        }
    }

    /**
     * @param  callable(string, string): void  $log  receives a level and a message
     * @return array{source_database: string, neo4j_version: string}
     */
    public function backup(string $localPath, callable $log): array
    {
        $this->log = $log;

        return $this->exclusively(function () use ($localPath) {
            $version = $this->version();
            $this->info("Connected. Neo4j version: {$version}");

            $work = $this->createWorkDirectory('backup');
            $exitCode = $this->runOnServer('backup', $work);

            if ($exitCode !== 0) {
                // The dump may be the only copy of the data if Neo4j does not start any more
                if ($exitCode !== 30) {
                    $this->remove($work);
                }

                throw new \RuntimeException($this->describeFailure($exitCode, $work));
            }

            $this->info('Downloading the dump...');
            $this->download("{$work}/{$this->database}.dump", $localPath);
            $this->remove($work);
            $this->info('Deleted the dump from the Neo4j server');

            return ['source_database' => $this->database, 'neo4j_version' => $version];
        });
    }

    /**
     * @param  callable(string, string): void  $log  receives a level and a message
     */
    public function restore(string $localPath, callable $log): void
    {
        $this->log = $log;

        $this->exclusively(function () use ($localPath) {
            $this->info('Connected. Neo4j version: '.$this->version());

            $work = $this->createWorkDirectory('restore');

            try {
                $this->mustRun('mkdir '.$this->quote("{$work}/incoming").' '.$this->quote("{$work}/safety"));
                $this->info('Uploading the backup. Neo4j stays online for now...');
                $this->ssh->upload($localPath, "{$work}/incoming/{$this->database}.dump");
            } catch (\Throwable $e) {
                $this->remove($work);

                throw $e;
            }

            $exitCode = $this->runOnServer('restore', $work);

            // After these two, the safety copy in the work directory is still needed
            if (! in_array($exitCode, [15, 30], true)) {
                $this->remove($work);
            }

            if ($exitCode !== 0) {
                throw new \RuntimeException($this->describeFailure($exitCode, $work));
            }
        });
    }

    /**
     * Run the maintenance script detached on the server and follow its log until it finishes.
     */
    private function runOnServer(string $mode, string $work): int
    {
        try {
            $this->ssh->upload(resource_path('scripts/neo4j-maintenance.sh'), "{$work}/run.sh");
        } catch (\Throwable $e) {
            $this->remove($work);

            throw $e;
        }

        $environment = collect([
            'BR_MODE' => $mode,
            'BR_WORK' => $work,
            'BR_DB' => $this->database,
            'BR_SUDO' => $this->sudo,
            'BR_SERVICE' => $this->credentials['service_manager'],
            'BR_SETTLE' => (string) config('services.neo4j.settle_seconds'),
            'BR_CONF' => config('services.neo4j.config_path'),
        ])->map(fn ($value, $name) => $name.'='.$this->quote($value))->implode(' ');

        ($this->log)('warning', 'Neo4j goes offline now');

        try {
            $this->mustRun("cd {$this->quote($work)} && { {$environment} sh run.sh </dev/null >run.log 2>&1 & echo \$! >pid; }");
        } catch (SshException) {
            // It may have started before the connection dropped. follow() finds out.
        }

        return $this->follow($work);
    }

    private function follow(string $work): int
    {
        $offset = 0;
        $lostContact = 0;
        $startedAt = now();

        while (true) {
            Sleep::for(config('services.neo4j.poll_seconds'))->seconds();

            try {
                [$state, $output] = $this->readProgress($work, $offset);
                $lostContact = 0;
            } catch (SshException $e) {
                if (++$lostContact >= self::MAX_LOST_CONTACT) {
                    throw new \RuntimeException("Lost contact with the Neo4j server. The script on the server starts Neo4j again by itself, but please check it. Its files are in {$work}. Last error: {$e->getMessage()}");
                }

                continue;
            }

            $finished = $state !== 'running';
            $lastLineEnd = strrpos($output, "\n");
            $complete = $finished ? $output : substr($output, 0, $lastLineEnd === false ? 0 : $lastLineEnd + 1);
            $offset += strlen($complete);
            $this->logOutput($complete);

            if ($state === 'gone') {
                $this->startAfterCrash();

                throw new \RuntimeException("The script on the Neo4j server stopped unexpectedly, for example because the server was restarted. Check that Neo4j is running. Its files are in {$work}.");
            }

            if ($finished) {
                return (int) $state;
            }

            if ($startedAt->diffInSeconds(now()) > self::MAX_OFFLINE_SECONDS) {
                throw new \RuntimeException('This is taking longer than '.(self::MAX_OFFLINE_SECONDS / 60)." minutes, so Backup Raja stopped waiting. The script on the server keeps going and starts Neo4j again when it is done. Its files are in {$work}.");
            }
        }
    }

    /**
     * @return array{0: string, 1: string} "running", "gone" or the exit code, and the new log output
     */
    private function readProgress(string $work, int $offset): array
    {
        $result = $this->mustRun(
            "cd {$this->quote($work)} && "
            .'state=$(cat exit 2>/dev/null) || { if kill -0 "$(cat pid)" 2>/dev/null; then state=running; else sleep 1; state=$(cat exit 2>/dev/null) || state=gone; fi; }; '
            .'echo "$state"; tail -c +'.($offset + 1).' run.log'
        );

        return array_pad(explode("\n", $result->output, 2), 2, '');
    }

    private function startAfterCrash(): void
    {
        $command = $this->credentials['service_manager'] === 'systemctl' ? 'systemctl start neo4j' : 'neo4j start';

        try {
            $this->ssh->run("{$this->sudo} {$command} </dev/null >/dev/null 2>&1", 180);
        } catch (SshException) {
            // The caller reports that Neo4j has to be checked
        }
    }

    private function version(): string
    {
        $result = $this->ssh->run("{$this->sudo} neo4j-admin --version 2>&1", 90);

        if (preg_match('/password is required|terminal is required|not in the sudoers|not allowed to (run|execute)/i', $result->output)) {
            throw new \RuntimeException("'{$this->credentials['username']}' needs sudo access without a password prompt to stop Neo4j and run neo4j-admin.");
        }

        if (! $result->successful() || ! preg_match('/^(?:neo4j-admin\s+)?((\d+)\.\d+\S*)/m', $result->output, $match)) {
            throw new \RuntimeException('neo4j-admin was not found on the server, or could not run.'.$this->detail($result));
        }

        if ((int) $match[2] < 5) {
            throw new \RuntimeException("Neo4j {$match[1]} is not supported. Version 5 or newer is needed.");
        }

        return $match[1];
    }

    private function checkService(): void
    {
        if ($this->credentials['service_manager'] === 'systemctl') {
            $result = $this->ssh->run("{$this->sudo} systemctl cat neo4j 2>&1");

            if (! $result->successful()) {
                throw new \RuntimeException("systemctl does not manage a 'neo4j' service on this server. Choose 'neo4j stop / start' instead.");
            }

            return;
        }

        // 0 means running, 3 means stopped
        $result = $this->ssh->run("{$this->sudo} neo4j status 2>&1");

        if (! in_array($result->exitCode, [0, 3], true)) {
            throw new \RuntimeException("The 'neo4j' command did not work on the server.".$this->detail($result));
        }
    }

    private function checkDatabaseAndSpace(): void
    {
        $config = $this->quote(config('services.neo4j.config_path'));
        $result = $this->mustRun(
            "cd && mkdir -p {$this->quote($this->credentials['remote_path'])} && cd {$this->quote($this->credentials['remote_path'])} && test -w . || exit 40; "
            ."dir=\$({$this->sudo} sed -n 's/^[[:space:]]*server\\.directories\\.data=//p' {$config} 2>/dev/null | tail -n 1); "
            .'[ -n "$dir" ] || dir=/var/lib/neo4j/data; '
            ."{$this->sudo} test -d \"\$dir/databases\" || exit 0; "
            ."{$this->sudo} test -d \"\$dir/databases/{$this->database}\" || exit 41; "
            ."size=\$({$this->sudo} du -sk \"\$dir/databases/{$this->database}\" | awk '{print \$1}'); "
            ."free=\$(df -Pk . | awk 'NR==2 {print \$4}'); "
            .'[ "${free:-0}" -ge "${size:-0}" ] || exit 42',
            [40, 41, 42]
        );

        match ($result->exitCode) {
            40 => throw new \RuntimeException("The temporary folder '{$this->credentials['remote_path']}' could not be created or is not writable."),
            41 => throw new \RuntimeException("There is no database called '{$this->database}' on this server."),
            42 => throw new \RuntimeException('There is not enough free disk space on the Neo4j server for a dump.'),
            default => null,
        };
    }

    private function createWorkDirectory(string $mode): string
    {
        $base = $this->quote($this->credentials['remote_path']);
        $name = $this->quote("backup-raja-{$mode}-".now()->format('YmdHis').'-'.Str::lower(Str::random(6)));
        $result = $this->mustRun("cd && mkdir -p {$base} && cd {$base} && mkdir -m 700 {$name} && cd {$name} && pwd");
        $path = Str::afterLast(trim($result->output), "\n");

        if (! preg_match('#^/.+/backup-raja-[a-z]+-\d+-[a-z0-9]+$#D', $path)) {
            throw new \RuntimeException('The temporary folder could not be created on the Neo4j server.'.$this->detail($result));
        }

        return $path;
    }

    private function remove(string $work): void
    {
        try {
            $this->mustRun('rm -rf '.$this->quote($work));
        } catch (\Throwable) {
            ($this->log)('warning', "Could not delete {$work} on the Neo4j server. Please delete it yourself.");
        }
    }

    private function download(string $remotePath, string $localPath): void
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                $this->ssh->download($remotePath, $localPath);

                return;
            } catch (SshException $e) {
                if ($attempt === 3) {
                    throw new \RuntimeException("The dump was made, but downloading it failed. It is still on the Neo4j server: {$remotePath}. {$e->getMessage()}");
                }

                ($this->log)('warning', 'The download was interrupted, trying again...');
            }
        }
    }

    /**
     * Two runs on one server would stop and start Neo4j underneath each other.
     */
    private function exclusively(callable $callback): mixed
    {
        $lock = Cache::lock('neo4j-server:'.sha1(Str::lower($this->credentials['host']).':'.$this->credentials['port']), 3900);

        if (! $lock->get()) {
            throw new \RuntimeException('Another backup or restore is already running on this Neo4j server.');
        }

        try {
            return $callback();
        } finally {
            $this->ssh->disconnect();
            $lock->release();
        }
    }

    private function mustRun(string $command, array $allowedExitCodes = []): SshResult
    {
        $result = $this->ssh->run($command);

        if (! $result->successful() && ! in_array($result->exitCode, $allowedExitCodes, true)) {
            throw new SshException('A command on the Neo4j server failed.'.$this->detail($result));
        }

        return $result;
    }

    private function describeFailure(int $exitCode, string $work): string
    {
        return match ($exitCode) {
            10 => 'There is not enough free disk space on the Neo4j server. Neo4j was not stopped.',
            11 => 'Neo4j could not be stopped, so nothing was done. It is running.',
            12 => 'Neo4j could not dump the database. Neo4j is running again. See the log for the reason.',
            13 => 'The safety copy failed, so nothing was restored. Neo4j is running again with its data unchanged.',
            14 => 'The backup could not be loaded. The previous data was put back and Neo4j is running again.',
            16 => 'Neo4j did not start with the restored data. The previous data was put back and Neo4j is running again.',
            15 => "URGENT: the backup could not be loaded, and putting the previous data back failed too. The previous data is in {$work}/safety on the Neo4j server.",
            30 => "URGENT: Neo4j did not start again. Please start it on the server. The dumped data is kept in {$work} on the Neo4j server.",
            default => "The script on the Neo4j server failed with exit code {$exitCode}. Check that Neo4j is running.",
        };
    }

    private function logOutput(string $output): void
    {
        foreach (preg_split('/\r\n|\r|\n/', $output) as $line) {
            $line = trim($line);

            // neo4j-admin prints a progress line for every few percent
            if ($line === '' || (preg_match('/\d%/', $line) && ! str_contains($line, '100'))) {
                continue;
            }

            ($this->log)(str_starts_with($line, 'ERROR') ? 'error' : 'info', mb_scrub($line));
        }
    }

    private function info(string $message): void
    {
        ($this->log)('info', $message);
    }

    private function detail(SshResult $result): string
    {
        $output = trim(mb_scrub($result->output));

        return $output === '' ? '' : ' The server said: '.Str::limit($output, 300);
    }

    private function quote(string $value): string
    {
        return SshConnection::quote($value);
    }
}
