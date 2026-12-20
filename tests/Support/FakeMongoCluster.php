<?php

namespace Tests\Support;

use App\Services\Pairs\MongoCluster;
use Illuminate\Support\Facades\File;

/**
 * A MongoDB cluster without a server. Dumps are small files that say which database they came from.
 */
class FakeMongoCluster extends MongoCluster
{
    /** @var array<string, int> database names and sizes */
    public static array $databases = [];

    /** @var array<string, string> databases that cannot be copied, and why */
    public static array $broken = [];

    /** @var list<array{host: string, database: string, target: string, replace: bool, contents: string}> */
    public static array $restored = [];

    public static bool $complete = true;

    public static ?string $offline = null;

    /** @var ?callable(string): void runs in the middle of each dump */
    public static $duringDump = null;

    public static function install($app): void
    {
        self::$databases = ['auth' => 100, 'orders' => 2000, 'payments' => 300];
        self::$broken = [];
        self::$restored = [];
        self::$complete = true;
        self::$offline = null;
        self::$duringDump = null;

        $app->bind(MongoCluster::class, fn ($app, array $parameters) => new self($parameters['uri']));
    }

    public function databases(): array
    {
        if (self::$offline) {
            throw new \RuntimeException(self::$offline);
        }

        return array_map(fn ($name, $size) => compact('name', 'size'), array_keys(self::$databases), self::$databases);
    }

    public function seesEveryDatabase(): bool
    {
        return self::$complete;
    }

    public function dump(string $database, string $directory): void
    {
        if (self::$duringDump) {
            (self::$duringDump)($database);
        }

        if (isset(self::$broken[$database])) {
            throw new \RuntimeException(self::$broken[$database]);
        }

        File::ensureDirectoryExists("{$directory}/{$database}");
        File::put("{$directory}/{$database}/items.bson.gz", "contents of {$database}");
    }

    public function restore(string $directory, string $database, string $target, bool $replace): array
    {
        if (isset(self::$broken[$database])) {
            throw new \RuntimeException(self::$broken[$database]);
        }

        self::$restored[] = [
            'host' => $this->host(),
            'database' => $database,
            'target' => $target,
            'replace' => $replace,
            'contents' => File::get("{$directory}/{$database}/items.bson.gz"),
        ];

        return ['restored' => 5, 'skipped' => 0];
    }
}
