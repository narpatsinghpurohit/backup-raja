<?php

namespace App\Services\Pairs;

use App\Models\BackupPair;
use Illuminate\Support\Facades\File;

class MongoPairSource implements PairSource
{
    /** MongoDB keeps the users and roles of every database in this one. */
    public const USERS = 'admin';

    public function __construct(
        private MongoCluster $cluster
    ) {}

    public function files(BackupPair $pair): array
    {
        $names = $pair->scope === BackupPair::SCOPE_SELECTED
            ? $pair->databases ?? []
            : array_column($this->cluster->databases(), 'name');

        if (! $names) {
            throw new \RuntimeException("No databases were found on {$this->cluster->host()} that this user can read.");
        }

        if ($pair->include_users && ! $this->cluster->isAtlas()) {
            $names[] = self::USERS;
        }

        return array_map(fn ($name) => ['name' => $name, 'file_name' => "{$name}.tar.gz"], $names);
    }

    public function backup(string $name, string $directory): string
    {
        File::ensureDirectoryExists("{$directory}/dump");
        $this->cluster->dump($name, "{$directory}/dump");
        TarArchive::create("{$directory}/dump", "{$directory}/{$name}.tar.gz");
        File::deleteDirectory("{$directory}/dump");

        return "{$directory}/{$name}.tar.gz";
    }

    public function restore(string $archive, string $directory, string $name, string $target, bool $replace, callable $log): void
    {
        TarArchive::extract($archive, $directory);

        if (! is_dir("{$directory}/{$name}")) {
            throw new \RuntimeException("{$name} is not in this backup file.");
        }

        if ($name === self::USERS) {
            $this->cluster->restore($directory, $name, $name, false);
            $log('info', 'Added the users and roles that were missing. Existing ones keep their passwords.');

            return;
        }

        $result = $this->cluster->restore($directory, $name, $target, $replace);

        $log('info', number_format($result['restored']).' documents restored'
            .($result['skipped'] ? ', '.number_format($result['skipped']).' already existed and were left as they are' : ''));
    }
}
