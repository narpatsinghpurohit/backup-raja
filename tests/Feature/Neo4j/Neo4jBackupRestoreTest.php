<?php

use App\Jobs\BackupJob;
use App\Jobs\RestoreJob;
use App\Models\BackupOperation;
use App\Models\Connection;
use App\Models\RestoreOperation;
use App\Models\User;
use App\Services\Ssh\SshConnectionFactory;
use App\Services\Validators\Neo4jConnectionValidator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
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

    $this->user = User::factory()->create();
    $this->neo4j = Connection::factory()->neo4j()->for($this->user)->create();
    $this->storage = Connection::factory()->localStorage()->for($this->user)->create([
        'credentials' => ['disk' => 'local', 'path' => 'backups'],
    ]);
});

afterEach(fn () => $this->server->destroy());

function runNeo4jBackup($test, array $attributes = []): BackupOperation
{
    $operation = BackupOperation::factory()->pending()->for($test->user)
        ->for($test->neo4j, 'sourceConnection')
        ->for($test->storage, 'destinationConnection')
        ->create(['metadata' => null, ...$attributes]);

    try {
        app()->call([new BackupJob($operation), 'handle']);
    } catch (Throwable) {
        // The job records the failure on the operation
    }

    return $operation->fresh();
}

function runNeo4jRestore($test, string $contents): RestoreOperation
{
    Storage::disk('local')->put('backups/restore-me.dump', $contents);
    $backup = BackupOperation::factory()->completed()->for($test->user)
        ->for($test->neo4j, 'sourceConnection')
        ->for($test->storage, 'destinationConnection')
        ->create(['archive_path' => Storage::disk('local')->path('backups/restore-me.dump')]);
    $restore = RestoreOperation::factory()->for($test->user)
        ->for($backup, 'backupOperation')
        ->for($test->neo4j, 'destinationConnection')
        ->create(['status' => 'pending', 'destination_config' => []]);

    try {
        app()->call([new RestoreJob($restore), 'handle']);
    } catch (Throwable) {
        // The job records the failure on the operation
    }

    return $restore->fresh();
}

describe('Neo4j backup', function () {
    it('dumps the database, starts Neo4j again and cleans up the server', function (string $serviceManager, string $command) {
        $this->neo4j->update(['credentials' => [...$this->neo4j->credentials, 'service_manager' => $serviceManager]]);

        $backup = runNeo4jBackup($this);

        expect($backup->error_message)->toBeNull()
            ->and($backup->status)->toBe('completed')
            ->and($backup->archive_path)->toEndWith("_{$backup->id}.dump")
            ->and(File::get($backup->archive_path))->toBe('original data')
            ->and($backup->metadata)->toMatchArray(['source_database' => 'neo4j', 'neo4j_version' => '5.26.0', 'source_type' => 'neo4j'])
            ->and($this->server->isRunning())->toBeTrue()
            ->and($this->server->calls())->toContain("{$command} stop", 'neo4j-admin database dump', "{$command} start")
            ->and($this->server->leftovers())->toBe([]);

        $log = $backup->logs->pluck('message');
        expect($log)->toContain('Neo4j goes offline now', 'Neo4j is running again', 'Files: 2/2, data: 100.0%')
            ->and($log)->not->toContain('Files: 1/2, data: 40.0%');
    })->with([['neo4j', 'neo4j'], ['systemctl', 'systemctl']]);

    it('starts Neo4j again when the dump fails', function () {
        $this->server->set('dump-fails');

        $backup = runNeo4jBackup($this);

        expect($backup->status)->toBe('failed')
            ->and($backup->error_message)->toContain('Neo4j is running again')
            ->and($backup->logs->pluck('message'))->toContain('Dump failed: disk error')
            ->and($this->server->isRunning())->toBeTrue()
            ->and($this->server->leftovers())->toBe([]);
    });

    it('does not dump when Neo4j cannot be stopped', function () {
        $this->server->set('refuses-to-stop');

        $backup = runNeo4jBackup($this);

        expect($backup->error_message)->toContain('could not be stopped')
            ->and($this->server->isRunning())->toBeTrue()
            ->and($this->server->calls())->not->toContain('neo4j-admin database dump');
    });

    it('warns and keeps the dump when Neo4j does not start again', function () {
        $this->server->set('refuses-to-start');

        $backup = runNeo4jBackup($this);

        expect($backup->status)->toBe('failed')
            ->and($backup->error_message)->toContain('URGENT')
            ->and(collect($this->server->leftovers())->contains(fn ($file) => str_ends_with($file, '/neo4j.dump')))->toBeTrue();
    });

    it('carries on after a short connection loss', function () {
        $drops = 3;
        $this->server->dropsConnectionFor = function (string $command) use (&$drops) {
            return str_contains($command, 'tail -c') && $drops-- > 0;
        };

        expect(runNeo4jBackup($this)->status)->toBe('completed');
    });

    it('starts Neo4j again by itself when Backup Raja loses contact for good', function () {
        $this->server->set('dump-is-slow');
        $this->server->dropsConnectionFor = function (string $command) {
            for ($i = 0; $i < 50 && $this->server->isRunning(); $i++) {
                usleep(20_000);
            }

            return str_contains($command, 'tail -c');
        };

        $backup = runNeo4jBackup($this);

        expect($backup->error_message)->toContain('Lost contact')
            ->and($this->server->isRunning())->toBeFalse();

        for ($i = 0; $i < 50 && ! $this->server->isRunning(); $i++) {
            usleep(100_000);
        }

        expect($this->server->isRunning())->toBeTrue();
    });

    it('starts Neo4j when the script on the server died', function () {
        $this->server->set('dump-is-slow');
        $killed = false;
        $this->server->dropsConnectionFor = function (string $command) use (&$killed) {
            if (! $killed && str_contains($command, 'tail -c')) {
                for ($i = 0; $i < 50 && $this->server->isRunning(); $i++) {
                    usleep(50_000);
                }
                $pid = (int) File::get(collect(File::glob("{$this->server->path}/home/dumps/*/pid"))->first());
                posix_kill($pid, SIGKILL);
                $killed = true;
            }

            return false;
        };

        $backup = runNeo4jBackup($this);

        expect($backup->error_message)->toContain('stopped unexpectedly')
            ->and($this->server->isRunning())->toBeTrue();
    });

    it('refuses to run twice on the same server at once', function () {
        $key = 'neo4j-server:'.sha1(strtolower($this->neo4j->credentials['host']).':22');
        Cache::lock($key, 60)->get();

        expect(runNeo4jBackup($this)->error_message)->toContain('already running')
            ->and($this->server->calls())->toBe([]);
    });

    it('leaves Neo4j alone when the backup was cancelled in the queue', function () {
        expect(runNeo4jBackup($this, ['status' => 'cancelled'])->status)->toBe('cancelled')
            ->and($this->server->calls())->toBe([]);
    });

    it('is not retried automatically', function () {
        $neo4j = BackupOperation::factory()->for($this->neo4j, 'sourceConnection')->create();
        $mongo = BackupOperation::factory()->create();

        expect((new BackupJob($neo4j))->tries)->toBe(1)
            ->and((new BackupJob($mongo))->tries)->toBe(2);
    });
});

describe('Neo4j restore', function () {
    it('loads the backup and keeps a safety copy of the old data', function () {
        $restore = runNeo4jRestore($this, 'restored data');

        expect($restore->error_message)->toBeNull()
            ->and($restore->status)->toBe('completed')
            ->and($this->server->data())->toBe('restored data')
            ->and($this->server->isRunning())->toBeTrue()
            ->and($this->server->leftovers())->toBe(['backup-raja-safety-copy/neo4j.dump'])
            ->and(File::get("{$this->server->path}/home/dumps/backup-raja-safety-copy/neo4j.dump"))->toBe('original data');
    });

    it('puts the previous data back when the backup cannot be used', function (string $contents, string $message) {
        $restore = runNeo4jRestore($this, $contents);

        expect($restore->status)->toBe('failed')
            ->and($restore->error_message)->toContain($message, 'previous data was put back')
            ->and($this->server->data())->toBe('original data')
            ->and($this->server->isRunning())->toBeTrue()
            ->and($this->server->leftovers())->toBe([]);
    })->with([
        'it does not load' => ['corrupt', 'could not be loaded'],
        'Neo4j does not start with it' => ['unstartable', 'did not start with the restored data'],
    ]);

    it('changes nothing when the safety copy fails', function () {
        $this->server->set('dump-fails');

        expect(runNeo4jRestore($this, 'restored data')->error_message)->toContain('nothing was restored')
            ->and($this->server->data())->toBe('original data')
            ->and($this->server->isRunning())->toBeTrue();
    });

    it('keeps the safety copy when the previous data cannot be put back', function () {
        $this->server->set('every-load-fails');

        $restore = runNeo4jRestore($this, 'restored data');

        expect($restore->error_message)->toContain('URGENT', '/safety')
            ->and(collect($this->server->leftovers())->contains(fn ($file) => str_ends_with($file, '/safety/neo4j.dump')))->toBeTrue();
    });
});

describe('Neo4j connection check', function () {
    it('passes without stopping Neo4j', function () {
        expect((new Neo4jConnectionValidator)->validate($this->neo4j->credentials))->toBeTrue()
            ->and($this->server->calls())->toBe([]);
    });

    it('explains what is wrong', function (callable $break, string $message) {
        $credentials = $break($this->server, $this->neo4j->credentials) ?? $this->neo4j->credentials;

        expect(fn () => (new Neo4jConnectionValidator)->validate($credentials))->toThrow(RuntimeException::class, $message);
    })->with([
        'sudo asks for a password' => [fn ($server) => $server->set('sudo-needs-password'), 'sudo access without a password'],
        'old version' => [fn ($server) => $server->set('version', 'neo4j-admin 4.4.30'), 'not supported'],
        'no neo4j-admin' => [fn ($server) => $server->set('version', 'command not found'), 'was not found'],
        'wrong database' => [fn ($server, $credentials) => [...$credentials, 'database' => 'other'], "no database called 'other'"],
        'no systemd service' => [function ($server, $credentials) {
            $server->set('no-service');

            return [...$credentials, 'service_manager' => 'systemctl'];
        }, 'systemctl does not manage'],
    ]);
});
