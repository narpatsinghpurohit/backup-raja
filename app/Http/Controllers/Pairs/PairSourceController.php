<?php

namespace App\Http\Controllers\Pairs;

use App\Http\Controllers\Controller;
use App\Models\Connection;
use App\Services\ConnectionService;
use App\Services\Pairs\MongoCluster;
use App\Services\Pairs\PairConnections;
use App\Services\Pairs\PairConnector;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Looks inside MongoDB clusters for the pair form.
 */
class PairSourceController extends Controller
{
    public function databases(Request $request, Connection $connection, PairConnector $connector): JsonResponse
    {
        abort_if($connection->user_id !== $request->user()->id, 403);
        abort_if($connection->type !== 'mongodb', 404);

        return $this->answer(fn () => $this->inspect($connector->cluster($connection)));
    }

    /**
     * Save a cluster that is not under Connections yet. Only a URI is needed, no database name.
     */
    public function store(Request $request, ConnectionService $service, PairConnections $connections): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'uri' => ['required', 'string', 'max:2000'],
        ], [
            'name.required' => 'Enter a name for this cluster.',
            'uri.required' => 'Enter the connection URI.',
        ]);

        return $this->answer(function () use ($validated, $request, $service, $connections) {
            $cluster = app()->makeWith(MongoCluster::class, ['uri' => $validated['uri']]);
            $contents = $this->inspect($cluster);

            $connection = $service->createConnection([
                'name' => $validated['name'],
                'type' => 'mongodb',
                'credentials' => [
                    'uri' => $cluster->uri(),
                    // Pairs ignore this, but a saved connection always has one
                    'database' => $cluster->database() ?: ($contents['databases'][0]['name'] ?? 'admin'),
                ],
            ]);

            return [
                ...$contents,
                'source' => $connections->sourceOf($request->user(), $connection->id),
            ];
        });
    }

    private function inspect(MongoCluster $cluster): array
    {
        return [
            'databases' => $cluster->databases(),
            'complete' => $cluster->seesEveryDatabase(),
            'can_include_users' => ! $cluster->isAtlas(),
        ];
    }

    private function answer(callable $callback): JsonResponse
    {
        try {
            return response()->json($callback());
        } catch (\Exception $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }
}
