<?php

namespace App\Services\Pairs;

use App\Models\BackupPair;
use App\Services\Neo4j\Neo4jServer;
use Illuminate\Support\Str;

class Neo4jPairSource implements PairSource
{
    public function __construct(
        private Neo4jServer $server
    ) {}

    public function files(BackupPair $pair): array
    {
        $connection = $pair->sourceConnection;

        return [['name' => $connection->name, 'file_name' => (Str::slug($connection->name) ?: 'neo4j').'.dump']];
    }

    public function backup(string $name, string $directory): string
    {
        $this->server->backup("{$directory}/neo4j.dump", fn () => null);

        return "{$directory}/neo4j.dump";
    }

    public function restore(string $archive, string $directory, string $name, string $target, bool $replace, callable $log): void
    {
        $this->server->restore($archive, $log);
    }
}
