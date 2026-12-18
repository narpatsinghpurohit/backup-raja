<?php

namespace Tests\Support;

use App\Services\Ssh\SshConnection;
use App\Services\Ssh\SshConnectionFactory;
use App\Services\Ssh\SshException;
use App\Services\Ssh\SshResult;
use Illuminate\Support\Facades\File;

/**
 * A Neo4j server in a temporary folder. Commands really run, in a local shell,
 * so the tests cover the script that is sent to the server.
 */
class FakeNeo4jServer extends SshConnectionFactory
{
    public const FINGERPRINT = 'SHA256:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA';

    public string $path;

    /** @var (callable(string): bool)|null decides whether a command hits a dropped connection */
    public $dropsConnectionFor = null;

    public function __construct()
    {
        $this->path = sys_get_temp_dir().'/fake-neo4j-'.bin2hex(random_bytes(6));
        File::makeDirectory("{$this->path}/data/databases/neo4j", recursive: true);
        File::makeDirectory("{$this->path}/home");
        File::put("{$this->path}/neo4j.conf", "#server.directories.data=/ignored\nserver.directories.data={$this->path}/data\n");
        $this->set('version', '5.26.0');
        $this->set('running');
        $this->storeData('original data');
    }

    public function make(array $credentials): SshConnection
    {
        return new class($credentials, $this) extends SshConnection
        {
            public function __construct(array $credentials, private FakeNeo4jServer $server)
            {
                parent::__construct($credentials);
            }

            public function connect(): void {}

            public function disconnect(): void {}

            public function run(string $command, int $timeout = 60): SshResult
            {
                if ($this->server->dropsConnectionFor && ($this->server->dropsConnectionFor)($command)) {
                    throw new SshException('The connection to the server was lost');
                }

                $process = proc_open(['sh', '-c', $command], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, $this->server->path, [
                    'PATH' => base_path('tests/Fixtures/neo4j/bin').':'.getenv('PATH'),
                    'HOME' => "{$this->server->path}/home",
                    'FAKE_NEO4J' => $this->server->path,
                ]);
                $output = stream_get_contents($pipes[1]);

                return new SshResult(proc_close($process), $output);
            }

            public function upload(string $localPath, string $remotePath): void
            {
                File::copy($localPath, $remotePath);
            }

            public function download(string $remotePath, string $localPath): void
            {
                File::copy($remotePath, $localPath);
            }
        };
    }

    public function fingerprint(string $host, int $port): string
    {
        return self::FINGERPRINT;
    }

    public function set(string $file, string $contents = ''): void
    {
        File::put("{$this->path}/{$file}", $contents);
    }

    public function storeData(string $data): void
    {
        $this->set('data/databases/neo4j/store', $data);
    }

    public function data(): string
    {
        return File::get("{$this->path}/data/databases/neo4j/store");
    }

    public function isRunning(): bool
    {
        return File::exists("{$this->path}/running");
    }

    /**
     * @return list<string> what the commands were called with, without the status checks
     */
    public function calls(): array
    {
        $calls = File::exists("{$this->path}/calls") ? file("{$this->path}/calls", FILE_IGNORE_NEW_LINES) : [];

        return array_values(array_filter($calls, fn ($call) => ! in_array($call, ['neo4j status', 'systemctl is-active'], true)));
    }

    /**
     * @return list<string> files Backup Raja left on the server, relative to its temporary folder
     */
    public function leftovers(): array
    {
        $folder = "{$this->path}/home/dumps";

        return File::isDirectory($folder)
            ? array_values(array_map(fn ($file) => $file->getRelativePathname(), File::allFiles($folder)))
            : [];
    }

    public function destroy(): void
    {
        File::deleteDirectory($this->path);
    }
}
