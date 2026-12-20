<?php

namespace App\Services\Pairs;

use App\Services\Validators\MongoConnectionValidator;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\Process;
use MongoDB\Client;
use MongoDB\Driver\Exception\AuthenticationException;

/**
 * A whole MongoDB cluster, reached through a connection that was saved for one of its databases.
 */
class MongoCluster
{
    private const SYSTEM_DATABASES = ['admin', 'config', 'local'];

    /** Leaves time for the upload within the one hour a job may take. */
    private const TIMEOUT_SECONDS = 3000;

    private string $scheme;

    private string $username = '';

    private string $credentials = '';

    private string $hosts;

    private string $database;

    /** @var array<string, string> */
    private array $options = [];

    public function __construct(#[\SensitiveParameter] string $uri)
    {
        if (! preg_match('#^(mongodb(?:\+srv)?)://(.+)$#s', trim($uri), $match)) {
            throw new \InvalidArgumentException('The URI must start with mongodb:// or mongodb+srv:// and include a host.');
        }

        [, $this->scheme, $rest] = $match;

        // A password typed without encoding can contain @, so the last one is where the hosts begin
        if (($at = strrpos($rest, '@')) !== false) {
            [$username, $password] = array_pad(explode(':', substr($rest, 0, $at), 2), 2, null);
            $this->username = rawurldecode($username);
            $this->credentials = rawurlencode($this->username)
                .($password === null ? '' : ':'.rawurlencode(rawurldecode($password)));
            $rest = substr($rest, $at + 1);
        }

        [$location, $query] = array_pad(explode('?', $rest, 2), 2, '');
        [$this->hosts, $database] = array_pad(explode('/', $location, 2), 2, '');
        $this->database = rawurldecode($database);

        foreach (array_filter(explode('&', $query)) as $option) {
            [$key, $value] = array_pad(explode('=', $option, 2), 2, '');
            $this->options[$key] = $value;
        }

        if ($this->hosts === '') {
            throw new \InvalidArgumentException('The URI must start with mongodb:// or mongodb+srv:// and include a host.');
        }

        // The database is dropped from the URI, and mongodump would otherwise log in against the one it dumps
        if ($this->credentials !== '' && ! $this->hasOption('authSource') && ! $this->hasOption('authMechanism')) {
            $this->options['authSource'] = rawurlencode($this->database === '' || $this->isAtlas() ? 'admin' : $this->database);
        }
    }

    /**
     * The URI of the cluster itself, without the database the connection was saved for.
     */
    public function uri(): string
    {
        $options = implode('&', array_map(fn ($key, $value) => "{$key}={$value}", array_keys($this->options), $this->options));

        return "{$this->scheme}://".($this->credentials === '' ? '' : "{$this->credentials}@")
            ."{$this->hosts}/".($options === '' ? '' : "?{$options}");
    }

    /**
     * The database the URI points to, if it names one.
     */
    public function database(): string
    {
        return $this->database;
    }

    /**
     * Equal for connections that reach the same cluster as the same user.
     */
    public function key(): string
    {
        $hosts = explode(',', strtolower(str_replace(':27017', '', $this->hosts)));
        sort($hosts);

        return implode('|', [implode(',', $hosts), $this->username, $this->option('authSource')]);
    }

    public function host(): string
    {
        $hosts = explode(',', str_replace(':27017', '', $this->hosts));

        return $hosts[0].(count($hosts) > 1 ? ' and '.(count($hosts) - 1).' more' : '');
    }

    public function isAtlas(): bool
    {
        return (bool) preg_match('/\.mongodb(gov)?\.net(:\d+)?$/i', explode(',', $this->hosts)[0]);
    }

    /**
     * @return list<array{name: string, size: int}> every database this user can see, without MongoDB's own
     */
    public function databases(): array
    {
        $databases = [];

        foreach ($this->connected(fn (Client $client) => $client->listDatabases()) as $database) {
            if (! in_array($database->getName(), self::SYSTEM_DATABASES, true)) {
                $databases[] = ['name' => $database->getName(), 'size' => (int) $database->getSizeOnDisk()];
            }
        }

        usort($databases, fn ($a, $b) => strnatcasecmp($a['name'], $b['name']));

        return $databases;
    }

    /**
     * Whether the list of databases is complete. MongoDB leaves out, without a word, what a user has no rights to.
     */
    public function seesEveryDatabase(): bool
    {
        try {
            $status = $this->connected(fn (Client $client) => $client->selectDatabase('admin')
                ->command(['connectionStatus' => 1, 'showPrivileges' => true], ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']])
                ->toArray()[0]);
        } catch (\Throwable) {
            return false;
        }

        if (empty($status['authInfo']['authenticatedUsers'])) {
            return true; // No login needed, so nothing is hidden
        }

        foreach ($status['authInfo']['authenticatedUserPrivileges'] ?? [] as $privilege) {
            $resource = $privilege['resource'] ?? [];

            if ((! empty($resource['cluster']) || ! empty($resource['anyResource'])) && in_array('listDatabases', $privilege['actions'] ?? [], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Copy one database into a folder of that name inside the given directory.
     */
    public function dump(string $database, string $directory): void
    {
        $this->run(['mongodump', '--gzip', "--db={$database}", "--out={$directory}"]);

        // mongodump also reports success when there was nothing to copy
        if (! is_dir("{$directory}/{$database}")) {
            throw new \RuntimeException("{$database} was not found on {$this->host()}. It may have been deleted, or this user cannot see it.");
        }
    }

    /**
     * Load one database from a directory made by dump().
     *
     * @param  bool  $replace  drop each collection that is in the backup before loading it
     * @return array{restored: int, skipped: int}
     */
    public function restore(string $directory, string $database, string $target, bool $replace): array
    {
        $command = ['mongorestore', '--gzip', "--nsInclude={$database}.*"];

        if ($database !== $target) {
            array_push($command, "--nsFrom={$database}.*", "--nsTo={$target}.*");
        }

        // Dropping users would also remove the one that is doing the restore
        if ($replace && $database !== 'admin') {
            $command[] = '--drop';
        }

        $restored = $skipped = 0;
        $problem = null;

        $this->run([...$command, $directory], function (string $line) use (&$restored, &$skipped, &$problem) {
            if (preg_match('/(\d+) document\(s\) restored successfully\. (\d+) document\(s\) failed/', $line, $match)) {
                [$restored, $skipped] = [(int) $match[1], (int) $match[2]];
            } elseif (str_contains($line, 'continuing through error') && ! str_contains($line, 'E11000')) {
                $problem ??= $line;
            }
        });

        // Documents that already exist are expected when merging, anything else is lost data
        if ($skipped > 0 && ($replace || $problem)) {
            throw new \RuntimeException("{$skipped} documents could not be restored".($problem ? ': '.$this->readable($problem) : '.'));
        }

        return ['restored' => $restored, 'skipped' => $skipped];
    }

    /**
     * @param  list<string>  $command
     */
    protected function run(array $command, ?callable $onLine = null): void
    {
        // Other users of the server can read command lines, so the URI goes into a private file
        $config = tempnam(sys_get_temp_dir(), 'pair');
        chmod($config, 0600);
        file_put_contents($config, 'uri: '.json_encode($this->uri(), JSON_UNESCAPED_SLASHES)."\n");

        $program = array_shift($command);
        $buffer = '';
        $lastLines = [];

        $read = function (string $line) use (&$lastLines, $onLine) {
            $lastLines = [...array_slice($lastLines, -19), $line];
            $onLine && $onLine($line);
        };

        try {
            // Restoring can print a line per document, so the output is read as it comes and not kept
            $result = Process::timeout(self::TIMEOUT_SECONDS)->quietly()->run(
                [$program, "--config={$config}", ...$command],
                function (string $type, string $chunk) use (&$buffer, $read) {
                    $lines = explode("\n", $buffer.$chunk);
                    $buffer = array_pop($lines);
                    array_walk($lines, fn ($line) => $read($line));
                }
            );
        } catch (ProcessTimedOutException) {
            throw new \RuntimeException('Stopped after '.(self::TIMEOUT_SECONDS / 60).' minutes, the longest a single database may take.');
        } finally {
            unlink($config);
        }

        if ($buffer !== '') {
            $read($buffer);
        }

        if ($result->exitCode() === 127) {
            throw new \RuntimeException("{$program} is not installed on the Backup Raja server.");
        }

        if ($result->failed()) {
            $reason = collect($lastLines)->last(fn ($line) => preg_match('/failed|error/i', $line)) ?? end($lastLines);

            throw new \RuntimeException($this->readable($reason ?: "{$program} failed with exit code {$result->exitCode()}."));
        }
    }

    /**
     * @template T
     *
     * @param  callable(Client): T  $callback
     * @return T
     */
    private function connected(callable $callback): mixed
    {
        $options = ['serverSelectionTimeoutMS' => 8000, 'connectTimeoutMS' => 8000];

        if ($this->scheme === 'mongodb+srv' && ! $this->hasOption('tlsCAFile') && $bundle = MongoConnectionValidator::findCaBundle()) {
            $options['tlsCAFile'] = $bundle;
        }

        try {
            return $callback(new Client($this->uri(), $options));
        } catch (AuthenticationException) {
            throw new \RuntimeException("{$this->host()} did not accept this username and password.");
        } catch (\Throwable $e) {
            throw new \RuntimeException("Could not connect to {$this->host()}. ".$this->readable($e->getMessage()));
        }
    }

    private function readable(string $message): string
    {
        $message = preg_replace('/^\d{4}-\d\d-\d\dT\S+\s+(Failed: )?/', '', trim($message));

        if (preg_match('/not authorized on (\S+) to execute/', $message, $match)) {
            return "This MongoDB user does not have the rights it needs on {$match[1]}.";
        }

        return mb_strimwidth(preg_replace('#(mongodb(?:\+srv)?://[^:/@\s]*):\S*@#', '$1:****@', $message), 0, 500, '…');
    }

    private function option(string $name): string
    {
        return array_change_key_case($this->options)[strtolower($name)] ?? '';
    }

    private function hasOption(string $name): bool
    {
        return $this->option($name) !== '';
    }
}
