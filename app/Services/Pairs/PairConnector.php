<?php

namespace App\Services\Pairs;

use App\Models\Connection;
use App\Services\Neo4j\Neo4jServer;
use Aws\S3\S3Client;
use Google\Client as GoogleClient;
use Google\Service\Drive;
use Illuminate\Support\Facades\Storage;

/**
 * Turns saved connections into things a pair can read from and write to.
 */
class PairConnector
{
    public const DESTINATION_TYPES = ['s3_destination', 'google_drive', 'local_storage'];

    /** Which connections a backup of each source can be restored into. */
    public const RESTORE_TYPES = [
        'mongodb' => ['mongodb'],
        'neo4j' => ['neo4j'],
        's3' => ['s3', 's3_destination'],
    ];

    public function cluster(Connection $connection): MongoCluster
    {
        return app()->makeWith(MongoCluster::class, ['uri' => $connection->credentials['uri']]);
    }

    public function source(Connection $connection): PairSource
    {
        return match ($connection->type) {
            'mongodb' => new MongoPairSource($this->cluster($connection)),
            'neo4j' => new Neo4jPairSource(app()->makeWith(Neo4jServer::class, ['credentials' => $connection->credentials])),
            's3', 's3_destination' => new S3PairSource($this->s3($connection), $connection->credentials['bucket']),
            default => throw new \InvalidArgumentException("{$connection->type} cannot be backed up."),
        };
    }

    public function storage(Connection $connection): PairStorage
    {
        $credentials = $connection->credentials;

        return match ($connection->type) {
            's3_destination' => new S3PairStorage($this->s3($connection), $credentials['bucket']),
            'google_drive' => $this->googleDrive($connection),
            'local_storage' => new LocalPairStorage(Storage::disk($credentials['disk'] ?? 'local'), $credentials['path'] ?? 'backups'),
            default => throw new \InvalidArgumentException("Backups cannot be saved to {$connection->type}."),
        };
    }

    protected function s3(Connection $connection): S3Client
    {
        $credentials = $connection->credentials;

        return new S3Client([
            'version' => 'latest',
            'region' => $credentials['region'],
            'credentials' => ['key' => $credentials['access_key'], 'secret' => $credentials['secret_key']],
        ]);
    }

    protected function googleDrive(Connection $connection): GoogleDrivePairStorage
    {
        $credentials = $connection->credentials;

        $client = new GoogleClient;
        $client->setClientId(config('services.google.client_id'));
        $client->setClientSecret(config('services.google.client_secret'));
        $client->setAccessToken($credentials['access_token']);

        if (! empty($credentials['refresh_token'])) {
            // A saved token has no expiry date with it, so get a fresh one that lasts through a long upload
            $token = $client->fetchAccessTokenWithRefreshToken($credentials['refresh_token']);

            if (empty($token['access_token'])) {
                throw new \RuntimeException("Google Drive no longer accepts the sign-in for {$connection->name}. Connect it again under Connections.");
            }
        }

        return new GoogleDrivePairStorage($client, new Drive($client), ($credentials['folder_id'] ?? '') ?: 'root');
    }
}
