<?php

namespace App\Services\Pairs;

use App\Models\Connection;
use App\Models\User;
use App\Services\UserStorageFolder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * A user's saved connections the way pairs show them.
 */
class PairConnections
{
    public function __construct(
        private PairConnector $connector
    ) {}

    /**
     * Connections to the same MongoDB cluster become one source, since a pair is about the cluster and not one database.
     *
     * @return Collection<int, array{id: int, name: string, type: string, detail: ?string, folder: string, connections: list<string>, ids: list<int>}>
     */
    public function sources(User $user): Collection
    {
        return $user->connections()
            ->whereIn('type', Connection::SOURCE_TYPES)
            ->latest('updated_at')->latest('id')
            ->get()
            ->groupBy(fn (Connection $connection) => $this->cluster($connection)?->key() ?? "connection {$connection->id}")
            ->map(function (Collection $group) {
                $connection = $group->first(); // The newest has the password that most likely still works
                $name = $group->count() > 1 ? $this->cluster($connection)->host() : $connection->name;

                return [
                    ...$this->describe($connection),
                    'name' => $name,
                    'folder' => Str::limit(Str::slug(str_replace(['.', ':'], '-', $name)), 100, '') ?: 'backup',
                    'connections' => $group->pluck('name')->sort(SORT_NATURAL | SORT_FLAG_CASE)->values()->all(),
                    'ids' => $group->pluck('id')->all(),
                ];
            })
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
            ->values();
    }

    /**
     * The source that a saved connection belongs to.
     */
    public function sourceOf(User $user, int $connectionId): ?array
    {
        return $this->sources($user)->first(fn ($source) => in_array($connectionId, $source['ids'], true));
    }

    /**
     * What a restore goes into: the cluster, not the connection that happens to lead there.
     */
    public function restoreTarget(Connection $connection): array
    {
        return $this->sourceOf($connection->user, $connection->id) ?? $this->describe($connection);
    }

    /**
     * @return Collection<int, array{id: int, name: string, type: string, detail: ?string, root: string, is_public: bool}>
     */
    public function destinations(User $user): Collection
    {
        return $user->connections()
            ->whereIn('type', PairConnector::DESTINATION_TYPES)
            ->get()
            ->map(fn (Connection $connection) => $this->describeDestination($connection))
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
            ->values();
    }

    /**
     * @return array{id: int, name: string, type: string, detail: ?string, root: string, is_public: bool}
     */
    public function describeDestination(Connection $connection): array
    {
        return [
            ...$this->describe($connection),
            // Where pairs put their folders, as far as it can be told without asking the storage
            'root' => match ($connection->type) {
                's3_destination' => S3PairStorage::ROOT.'/',
                'local_storage' => ltrim(trim($connection->credentials['path'] ?? 'backups', '/').'/', '/'),
                default => '',
            },
            'is_public' => $connection->type === 'local_storage' && ($connection->credentials['disk'] ?? 'local') === 'public',
        ];
    }

    /**
     * Places that a backup made from the given type of source can be restored into.
     *
     * @return Collection<int, array{id: int, name: string, type: string, detail: ?string}>
     */
    public function restoreTargets(User $user, string $sourceType): Collection
    {
        if ($sourceType === 'mongodb') {
            return $this->sources($user)->where('type', 'mongodb')->values();
        }

        return $user->connections()
            ->whereIn('type', PairConnector::RESTORE_TYPES[$sourceType] ?? [])
            ->get()
            ->map(fn (Connection $connection) => $this->describe($connection))
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
            ->values();
    }

    /**
     * @return array{id: int, name: string, type: string, detail: ?string}
     */
    public function describe(Connection $connection): array
    {
        $credentials = $connection->credentials;

        return [
            'id' => $connection->id,
            'name' => $connection->name,
            'type' => $connection->type,
            'detail' => match ($connection->type) {
                'mongodb' => $this->cluster($connection)?->host(),
                'neo4j' => $credentials['host'] ?? null,
                's3', 's3_destination' => $credentials['bucket'] ?? null,
                'local_storage' => (UserStorageFolder::toShown($connection->user, $credentials['path'] ?? 'backups') ?: 'main').' folder',
                default => null,
            },
        ];
    }

    private function cluster(Connection $connection): ?MongoCluster
    {
        if ($connection->type !== 'mongodb') {
            return null;
        }

        try {
            return $this->connector->cluster($connection);
        } catch (\InvalidArgumentException) {
            return null;
        }
    }
}
