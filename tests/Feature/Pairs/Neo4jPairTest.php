<?php

use App\Models\BackupPair;
use App\Models\BackupPairRestore;
use App\Models\BackupPairRun;
use App\Models\Connection;
use App\Services\Ssh\SshConnectionFactory;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FakeNeo4jServer;

beforeEach(function () {
    $this->server = new FakeNeo4jServer;
    $this->app->instance(SshConnectionFactory::class, $this->server);
    $this->app->useStoragePath("{$this->server->path}/storage");
    config([
        'services.neo4j.settle_seconds' => 0,
        'services.neo4j.poll_seconds' => 0,
        'services.neo4j.config_path' => "{$this->server->path}/neo4j.conf",
    ]);
    Storage::fake('local');
});

afterEach(fn () => $this->server->destroy());

it('backs a Neo4j server up as one file and restores it', function () {
    $pair = BackupPair::factory()->create(['folder' => 'graph']);
    $neo4j = Connection::factory()->neo4j()->create(['user_id' => $pair->user_id, 'name' => 'Knowledge Graph']);
    $pair->update(['source_connection_id' => $neo4j->id]);
    $this->actingAs($pair->user)->post(route('pairs.run', $pair))->assertSessionHasNoErrors();

    $run = BackupPairRun::sole();
    $file = $run->files()->sole();
    expect($file->error_message)->toBeNull()
        ->and($run->status)->toBe('completed')
        ->and($file->file_name)->toBe('knowledge-graph.dump')
        ->and(Storage::disk('local')->size($file->storage_ref))->toBeGreaterThan(0)
        ->and($this->server->leftovers())->toBe([]);

    $this->post(route('pairs.restores.store', [$pair, $run]), [
        'destination_connection_id' => $neo4j->id, 'replace_existing' => true, 'files' => [['id' => $file->id, 'target' => $file->name]],
    ])->assertSessionHasNoErrors();

    expect(BackupPairRestore::sole()->items[0])->not->toHaveKey('error')
        ->and(BackupPairRestore::sole()->status)->toBe('completed');
});
