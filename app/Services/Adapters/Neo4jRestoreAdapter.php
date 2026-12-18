<?php

namespace App\Services\Adapters;

use App\Models\Connection;
use App\Models\RestoreOperation;
use App\Services\LogService;
use App\Services\Neo4j\Neo4jServer;

class Neo4jRestoreAdapter implements RestoreAdapterInterface
{
    private bool $verified = false;

    public function restore(string $archivePath, Connection $destination, array $config, ?RestoreOperation $operation = null): void
    {
        $server = app()->makeWith(Neo4jServer::class, ['credentials' => $destination->credentials]);

        $server->restore($archivePath, function (string $level, string $message) use ($operation) {
            if ($operation) {
                app(LogService::class)->log($operation, $level, $message);
            }
        });

        $this->verified = true;
    }

    public function verify(): bool
    {
        return $this->verified;
    }
}
