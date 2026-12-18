<?php

namespace App\Services\Adapters;

use App\Models\BackupOperation;
use App\Models\Connection;
use App\Services\LogService;
use App\Services\Neo4j\Neo4jServer;

class Neo4jBackupAdapter implements BackupAdapterInterface
{
    public function backup(Connection $source, string $tempPath, BackupOperation $operation, LogService $logService): string
    {
        $database = $source->credentials['database'];
        $archivePath = "{$tempPath}/neo4j_{$database}_".now()->format('Ymd_His')."_{$operation->id}.dump";

        $server = app()->makeWith(Neo4jServer::class, ['credentials' => $source->credentials]);

        try {
            $details = $server->backup(
                $archivePath,
                fn (string $level, string $message) => $logService->log($operation, $level, $message)
            );
        } catch (\Throwable $e) {
            if (file_exists($archivePath)) {
                unlink($archivePath);
            }

            throw $e;
        }

        $operation->update(['metadata' => array_merge($operation->metadata ?? [], $details)]);

        return $archivePath;
    }

    public function canPause(): bool
    {
        return false; // Neo4j is offline during the dump, so it has to finish
    }

    public function pause(): void
    {
        // Not supported
    }

    public function resume(): void
    {
        // Not supported
    }
}
