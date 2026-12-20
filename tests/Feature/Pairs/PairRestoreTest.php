<?php

use App\Jobs\RunPairRestore;
use App\Models\BackupPair;
use App\Models\BackupPairRestore;
use App\Models\Connection;
use App\Models\User;
use App\Services\Pairs\PairBackupService;
use App\Services\Pairs\PairRetentionService;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FakeMongoCluster;

beforeEach(function () {
    FakeMongoCluster::install($this->app);
    $this->storagePath = sys_get_temp_dir().'/pair-tests-'.uniqid();
    $this->app->useStoragePath($this->storagePath);
    Storage::fake('local');

    $this->pair = BackupPair::factory()->create(['include_users' => true]);
    $this->pair->sourceConnection->update(['credentials' => ['uri' => 'mongodb://mongo.acme.internal', 'database' => 'x']]);
    $this->run = app(PairBackupService::class)->start($this->pair->fresh());
    $this->staging = Connection::factory()->create([
        'user_id' => $this->pair->user_id, 'name' => 'Staging',
        'credentials' => ['uri' => 'mongodb://staging.acme.internal', 'database' => 'x'],
    ]);
    $this->actingAs($this->pair->user);
});

afterEach(fn () => File::deleteDirectory($this->storagePath));

function restoreInput(array $targets, array $changes = []): array
{
    $ids = test()->run->files()->pluck('id', 'name');

    return [
        'destination_connection_id' => test()->staging->id,
        'replace_existing' => true,
        'files' => array_map(fn ($name, $target) => ['id' => $ids[$name], 'target' => $target], array_keys($targets), $targets),
        ...$changes,
    ];
}

it('restores one database under another name into another cluster', function () {
    $this->post(route('pairs.restores.store', [$this->pair, $this->run]), restoreInput(['orders' => 'orders_copy']))
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('pairs.restores.show', [$this->pair, BackupPairRestore::sole()]));

    expect(FakeMongoCluster::$restored)->toBe([[
        'host' => 'staging.acme.internal', 'database' => 'orders', 'target' => 'orders_copy', 'replace' => true, 'contents' => 'contents of orders',
    ]])
        ->and(BackupPairRestore::sole()->status)->toBe('completed')
        ->and(File::directories(storage_path('app/temp/pairs')))->toBe([]);

    $this->get(route('pairs.restores.show', [$this->pair, BackupPairRestore::sole()]))
        ->assertInertia(fn ($page) => $page->component('Pairs/Restore')
            ->where('restore.items.0.status', 'restored')
            ->where('restore.logs.2.message', 'Restoring orders as orders_copy'));
});

it('restores everything, and never replaces users', function () {
    $this->post(route('pairs.restores.store', [$this->pair, $this->run]), restoreInput(
        ['auth' => 'auth', 'orders' => 'orders', 'payments' => 'payments', 'admin' => 'something'],
    ));

    expect(array_column(FakeMongoCluster::$restored, 'replace', 'target'))
        ->toBe(['auth' => true, 'orders' => true, 'payments' => true, 'admin' => false]);
});

it('goes on when one database cannot be restored', function () {
    FakeMongoCluster::$broken = ['auth' => 'Not allowed.'];
    $this->post(route('pairs.restores.store', [$this->pair, $this->run]), restoreInput(['auth' => 'auth', 'orders' => 'orders'], ['replace_existing' => false]));

    $restore = BackupPairRestore::sole();
    expect($restore->status)->toBe('partial')
        ->and(array_column($restore->items, 'status', 'name'))->toBe(['auth' => 'failed', 'orders' => 'restored'])
        ->and($restore->items[0]['error'])->toBe('Not allowed.')
        ->and(FakeMongoCluster::$restored[0]['replace'])->toBeFalse();
});

it('names the cluster it restores into, not one of the connections to it', function () {
    Connection::factory()->create([
        'user_id' => $this->pair->user_id, 'name' => 'Staging auth',
        'credentials' => ['uri' => 'mongodb://staging.acme.internal/auth', 'database' => 'auth'],
    ]);
    $this->post(route('pairs.restores.store', [$this->pair, $this->run]), restoreInput(['orders' => 'orders']));

    $this->get(route('pairs.restores.show', [$this->pair, BackupPairRestore::sole()]))->assertInertia(fn ($page) => $page
        ->where('restore.destination.name', 'staging.acme.internal')
        ->where('restore.logs.0.message', 'Restoring into staging.acme.internal'));
});

it('says so when a file has disappeared from the storage', function () {
    Storage::disk('local')->deleteDirectory('backups');
    $this->post(route('pairs.restores.store', [$this->pair, $this->run]), restoreInput(['orders' => 'orders']));

    expect(BackupPairRestore::sole()->status)->toBe('failed')
        ->and(BackupPairRestore::sole()->items[0]['error'])->toContain('is no longer on the server');
});

it('refuses targets that would do damage', function (Closure $input) {
    Queue::fake();
    $this->post(route('pairs.restores.store', [$this->pair, $this->run]), $input())->assertSessionHasErrors();

    expect(BackupPairRestore::count())->toBe(0);
})->with([
    'two databases into one' => [fn () => restoreInput(['auth' => 'same', 'orders' => 'Same'])],
    'a system database' => [fn () => restoreInput(['orders' => 'admin'])],
    'a pattern' => [fn () => restoreInput(['orders' => 'x*'])],
    'no name' => [fn () => restoreInput(['orders' => ''])],
    'nothing chosen' => [fn () => restoreInput([])],
    'a file of another backup' => [fn () => restoreInput([], ['files' => [['id' => 99999, 'target' => 'x']]])],
    'no destination' => [fn () => restoreInput(['orders' => 'orders'], ['destination_connection_id' => null])],
    'a destination of somebody else' => [fn () => restoreInput(['orders' => 'orders'], ['destination_connection_id' => Connection::factory()->mongodb()->create()->id])],
    'a destination of another kind' => [fn () => restoreInput(['orders' => 'orders'], ['destination_connection_id' => Connection::factory()->neo4j()->create(['user_id' => test()->pair->user_id])->id])],
]);

it('is closed to other users and other pairs', function () {
    $restore = BackupPairRestore::create([
        'backup_pair_run_id' => $this->run->id, 'destination_connection_id' => $this->staging->id, 'items' => [], 'status' => 'completed',
    ]);
    $otherPair = BackupPair::factory()->create(['user_id' => $this->pair->user_id]);
    $this->get(route('pairs.restores.show', [$otherPair, $restore]))->assertNotFound();

    $this->actingAs(User::factory()->create())->get(route('pairs.restores.show', [$this->pair, $restore]))->assertForbidden();
});

it('keeps a backup that is being restored from the cleanup and from deletion', function () {
    Queue::fake();
    $this->post(route('pairs.restores.store', [$this->pair, $this->run]), restoreInput(['orders' => 'orders']));
    $newer = $this->run->fresh()->replicate()->fill(['folder' => 'production-cluster/newer']);
    $newer->save();
    $this->pair->update(['retention_count' => 1]);

    expect(app(PairRetentionService::class)->expired($this->pair)->all())->toBe([]);
    $this->delete(route('pairs.destroy', $this->pair))->assertSessionHasErrors('error');

    BackupPairRestore::sole()->update(['status' => 'completed']);
    expect(app(PairRetentionService::class)->expired($this->pair)->modelKeys())->toBe([$this->run->id]);
});

it('goes on with the rest when a worker times out', function () {
    $files = $this->run->files()->pluck('id', 'name');
    $restore = BackupPairRestore::create([
        'backup_pair_run_id' => $this->run->id, 'destination_connection_id' => $this->staging->id, 'status' => 'running',
        'items' => [
            ['file_id' => $files['auth'], 'name' => 'auth', 'target' => 'auth', 'status' => 'restoring'],
            ['file_id' => $files['orders'], 'name' => 'orders', 'target' => 'orders', 'status' => 'waiting'],
        ],
    ]);
    (new RunPairRestore($restore))->failed(new TimeoutExceededException);

    expect(array_column($restore->fresh()->items, 'status', 'name'))->toBe(['auth' => 'failed', 'orders' => 'restored'])
        ->and($restore->fresh()->status)->toBe('partial');
});
