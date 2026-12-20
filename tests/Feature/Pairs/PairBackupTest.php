<?php

use App\Jobs\RunPairBackup;
use App\Models\BackupPair;
use App\Models\BackupPairFile;
use App\Models\BackupPairRun;
use App\Services\Pairs\PairBackupService;
use App\Services\Pairs\PairRetentionService;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FakeMongoCluster;

beforeEach(function () {
    FakeMongoCluster::install($this->app);
    $this->storagePath = sys_get_temp_dir().'/pair-tests-'.uniqid();
    $this->app->useStoragePath($this->storagePath);
    Storage::fake('local');
    $this->travelTo('2026-12-19 02:00:00');

    $this->pair = BackupPair::factory()->create();
    $this->actingAs($this->pair->user);
});

afterEach(fn () => File::deleteDirectory($this->storagePath));

/** @return array<string, string> */
function fileStatuses(BackupPairRun $run): array
{
    return $run->files()->pluck('status', 'name')->all();
}

describe('a backup', function () {
    it('saves every database as its own file in one folder', function () {
        $this->post(route('pairs.run', $this->pair))->assertRedirect(route('pairs.show', $this->pair));

        $run = BackupPairRun::sole();
        expect($run->status)->toBe('completed')
            ->and($run->completed_at)->not->toBeNull()
            ->and(Storage::disk('local')->allFiles())->toBe([
                'backups/production-cluster/2026-12-19_02-00-00/auth.tar.gz',
                'backups/production-cluster/2026-12-19_02-00-00/orders.tar.gz',
                'backups/production-cluster/2026-12-19_02-00-00/payments.tar.gz',
            ])
            ->and(fileStatuses($run))->toBe(['auth' => 'saved', 'orders' => 'saved', 'payments' => 'saved']);

        $orders = $run->files()->where('name', 'orders')->sole();
        $archive = Storage::disk('local')->path($orders->storage_ref);
        expect($orders->size)->toBe(filesize($archive))
            ->and(Process::run(['tar', '-xzOf', $archive, './orders/items.bson.gz'])->output())->toBe('contents of orders')
            ->and(File::allFiles(storage_path('app/temp/pairs')))->toBe([])
            ->and(File::directories(storage_path('app/temp/pairs')))->toBe([]);
    });

    it('includes databases that were added since the last one', function () {
        $service = app(PairBackupService::class);
        $service->start($this->pair);
        FakeMongoCluster::$databases['invoices'] = 10;
        $this->travel(1)->day();

        expect(fileStatuses($service->start($this->pair)))->toHaveKey('invoices', 'saved');
    });

    it('saves only the selected databases, and users when asked', function () {
        $this->pair->update(['scope' => 'selected', 'databases' => ['orders'], 'include_users' => true]);
        $this->pair->sourceConnection->update(['credentials' => ['uri' => 'mongodb://mongo.acme.internal', 'database' => 'x']]);

        expect(fileStatuses(app(PairBackupService::class)->start($this->pair)))->toBe(['orders' => 'saved', 'admin' => 'saved']);
    });

    it('leaves out users on Atlas, which does not hand them over', function () {
        $this->pair->update(['include_users' => true]);

        expect(fileStatuses(app(PairBackupService::class)->start($this->pair)))->not->toHaveKey('admin');
    });

    it('still saves the others when one database fails', function () {
        FakeMongoCluster::$broken = ['orders' => 'The connection dropped.'];
        $run = app(PairBackupService::class)->start($this->pair)->fresh();

        expect($run->status)->toBe('partial')
            ->and(fileStatuses($run))->toBe(['auth' => 'saved', 'orders' => 'failed', 'payments' => 'saved'])
            ->and($run->files()->where('name', 'orders')->value('error_message'))->toBe('The connection dropped.');

        $this->get(route('pairs.show', $this->pair))->assertInertia(fn ($page) => $page
            ->component('Pairs/Show')
            ->where('runs.data.0.status', 'partial')
            ->where('runs.data.0.files.1.error_message', 'The connection dropped.')
            ->missing('runs.data.0.files.0.storage_ref'));
    });

    it('can try only the failed file again', function () {
        FakeMongoCluster::$broken = ['orders' => 'The connection dropped.'];
        $run = app(PairBackupService::class)->start($this->pair);
        FakeMongoCluster::$broken = [];
        $copied = [];
        FakeMongoCluster::$duringDump = function ($database) use (&$copied) {
            $copied[] = $database;
        };

        $this->post(route('pairs.runs.retry', [$this->pair, $run]))->assertRedirect();

        expect($copied)->toBe(['orders'])
            ->and($run->fresh()->status)->toBe('completed')
            ->and($run->files()->whereNotNull('error_message')->exists())->toBeFalse()
            ->and(Storage::disk('local')->exists('backups/production-cluster/2026-12-19_02-00-00/orders.tar.gz'))->toBeTrue();
    });

    it('fails as a whole when the cluster cannot be reached, and can be tried again', function () {
        FakeMongoCluster::$offline = 'Could not connect to mongo.';
        $run = app(PairBackupService::class)->start($this->pair);
        expect($run->fresh()->only(['status', 'error_message']))->toBe(['status' => 'failed', 'error_message' => 'Could not connect to mongo.']);

        FakeMongoCluster::$offline = null;
        $this->post(route('pairs.runs.retry', [$this->pair, $run]));
        expect($run->fresh()->only(['status', 'error_message']))->toBe(['status' => 'completed', 'error_message' => null]);
    });

    it('fails when there is nothing to back up', function () {
        FakeMongoCluster::$databases = [];

        $run = app(PairBackupService::class)->start($this->pair)->fresh();
        expect($run->status)->toBe('failed')->and($run->error_message)->toContain('No databases were found');
    });

    it('refuses to start twice', function () {
        Queue::fake();
        $this->post(route('pairs.run', $this->pair))->assertSessionHasNoErrors();
        $this->post(route('pairs.run', $this->pair))->assertSessionHasErrors('error');

        expect(BackupPairRun::count())->toBe(1);
        Queue::assertPushed(RunPairBackup::class, 1);
    });

    it('gives two pairs that start in the same second their own folders', function () {
        $other = BackupPair::factory()->create(['folder' => $this->pair->folder]);

        expect(app(PairBackupService::class)->start($this->pair)->folder)->toBe('production-cluster/2026-12-19_02-00-00')
            ->and(app(PairBackupService::class)->start($other)->folder)->toBe('production-cluster/2026-12-19_02-00-00-2');
    });
});

describe('stopping', function () {
    it('drops the file that is being copied and everything after it', function () {
        FakeMongoCluster::$duringDump = function ($database) {
            if ($database === 'orders') {
                $this->post(route('pairs.runs.stop', [$this->pair, BackupPairRun::sole()]))->assertRedirect();
            }
        };
        $run = app(PairBackupService::class)->start($this->pair);

        expect($run->fresh()->status)->toBe('stopped')
            ->and(fileStatuses($run))->toBe(['auth' => 'saved', 'orders' => 'stopped', 'payments' => 'stopped'])
            ->and(Storage::disk('local')->allFiles())->toBe(['backups/production-cluster/2026-12-19_02-00-00/auth.tar.gz'])
            ->and(File::directories(storage_path('app/temp/pairs')))->toBe([]);
    });

    it('survives the pair being deleted in the middle of a file', function () {
        FakeMongoCluster::$duringDump = fn () => $this->pair->delete();
        app(PairBackupService::class)->start($this->pair);

        expect(BackupPairRun::count())->toBe(0)->and(Storage::disk('local')->allFiles())->toBe([]);
    });

    it('does nothing to a backup that is finished', function () {
        $run = app(PairBackupService::class)->start($this->pair);
        app(PairBackupService::class)->stop($run);

        expect($run->fresh()->status)->toBe('completed')->and(fileStatuses($run))->not->toContain('stopped');
    });
});

describe('a lost worker', function () {
    beforeEach(function () {
        $this->run = BackupPairRun::factory()->for($this->pair, 'pair')->create([
            'status' => 'running', 'completed_at' => null, 'folder' => 'production-cluster/x', 'folder_ref' => 'backups/production-cluster/x',
        ]);
        foreach (['auth' => 'saved', 'orders' => 'copying', 'payments' => 'waiting'] as $name => $status) {
            BackupPairFile::factory()->for($this->run, 'run')->create(['name' => $name, 'status' => $status, 'started_at' => now()]);
        }
        $this->lock = "pair-backup-{$this->run->id}";
    });

    it('fails the file it was working on after a timeout and goes on with the rest', function () {
        Cache::lock($this->lock, 3660)->get();
        (new RunPairBackup($this->run))->failed(new TimeoutExceededException);

        expect(fileStatuses($this->run))->toBe(['auth' => 'saved', 'orders' => 'failed', 'payments' => 'saved'])
            ->and($this->run->fresh()->status)->toBe('partial');
    });

    it('is left alone while another worker is still busy with it', function () {
        Cache::lock($this->lock, 3660)->get();
        $job = new RunPairBackup($this->run);
        $job->failed(new MaxAttemptsExceededException);
        $job->handle();

        expect(fileStatuses($this->run))->toBe(['auth' => 'saved', 'orders' => 'copying', 'payments' => 'waiting']);
    });

    it('is noticed by the scheduler after more than an hour', function () {
        Cache::lock($this->lock, 3660)->get();
        $this->artisan('pairs:run-scheduled')->assertSuccessful();
        expect(fileStatuses($this->run))->toHaveKey('orders', 'copying');

        $this->travel(63)->minutes();
        $this->artisan('pairs:run-scheduled')->assertSuccessful();
        expect(fileStatuses($this->run))->toBe(['auth' => 'saved', 'orders' => 'failed', 'payments' => 'saved']);
    });
});

describe('the schedule', function () {
    it('starts pairs that are due, once', function () {
        $due = BackupPair::factory()->daily()->create(['next_run_at' => now()]);
        $later = BackupPair::factory()->daily()->create(['next_run_at' => now()->addMinute()]);
        $paused = BackupPair::factory()->daily()->create(['next_run_at' => now(), 'is_scheduled' => false]);
        auth()->logout();

        $this->artisan('pairs:run-scheduled')->expectsOutput('Started 1 pair backup(s)');
        $this->artisan('pairs:run-scheduled')->expectsOutput('Started 0 pair backup(s)');

        expect($due->runs()->sole()->status)->toBe('completed')
            ->and($due->fresh()->next_run_at->toDateTimeString())->toBe('2026-12-20 02:00:00')
            ->and($later->runs()->count() + $paused->runs()->count())->toBe(0);
    });

    it('skips a pair that is still running', function () {
        $pair = BackupPair::factory()->daily()->create(['next_run_at' => now()]);
        BackupPairRun::factory()->for($pair, 'pair')->create(['status' => 'pending']);

        $this->artisan('pairs:run-scheduled')->assertSuccessful();

        expect($pair->runs()->count())->toBe(1)->and($pair->fresh()->next_run_at->isFuture())->toBeTrue();
    });

    it('runs every minute, next to the existing one', function () {
        $this->artisan('schedule:list')->expectsOutputToContain('pairs:run-scheduled')->assertSuccessful();
        $this->artisan('schedule:list')->expectsOutputToContain('backups:run-scheduled')->assertSuccessful();
    });
});

describe('keeping backups', function () {
    /** Back up once a day, the last time today. */
    function backUpDaily(BackupPair $pair, int $days, array $brokenDays = []): void
    {
        foreach (range($days - 1, 0) as $daysAgo) {
            test()->travelTo(now()->parse('2026-12-19 02:00:00')->subDays($daysAgo));
            FakeMongoCluster::$broken = in_array($daysAgo, $brokenDays, true) ? ['orders' => 'Broken'] : [];
            app(PairBackupService::class)->start($pair);
        }
    }

    function keptFolders(): array
    {
        return array_map('basename', Storage::disk('local')->directories('backups/production-cluster'));
    }

    it('deletes whole folders beyond the latest ones', function () {
        $this->pair->update(['retention_count' => 2]);
        backUpDaily($this->pair, 4);

        expect(keptFolders())->toBe(['2026-12-18_02-00-00', '2026-12-19_02-00-00'])
            ->and($this->pair->runs()->count())->toBe(2);
    });

    it('never lets incomplete backups push out complete ones', function () {
        $this->pair->update(['retention_count' => 1]);
        backUpDaily($this->pair, 4, brokenDays: [2, 1, 0]);

        expect(keptFolders())->toContain('2026-12-16_02-00-00')->toHaveCount(4);

        $this->travel(1)->day();
        FakeMongoCluster::$broken = [];
        app(PairBackupService::class)->start($this->pair);
        expect(keptFolders())->toBe(['2026-12-20_02-00-00']);
    });

    it('deletes old backups by age each night, but not the last complete one', function () {
        $this->pair->update(['retention_days' => 7]);
        backUpDaily($this->pair, 3);
        $this->travel(6)->days();
        $this->artisan('pairs:cleanup')->expectsOutput('Deleted: 1, failed: 0');
        expect(keptFolders())->toBe(['2026-12-18_02-00-00', '2026-12-19_02-00-00']);

        $this->travel(60)->days();
        $this->artisan('pairs:cleanup')->assertSuccessful();
        expect(keptFolders())->toBe(['2026-12-19_02-00-00']);
    });

    it('keeps everything when asked to', function () {
        backUpDaily($this->pair, 3);

        expect(app(PairRetentionService::class)->pruneAll())->toBe(['deleted' => 0, 'failed' => 0])->and(keptFolders())->toHaveCount(3);
    });

    it('leaves files in the folder that it did not put there', function () {
        $this->pair->update(['retention_count' => 1]);
        backUpDaily($this->pair, 1);
        Storage::disk('local')->put('backups/production-cluster/2026-12-19_02-00-00/notes.txt', 'mine');
        $this->travel(1)->day();
        app(PairBackupService::class)->start($this->pair);

        expect(Storage::disk('local')->files('backups/production-cluster/2026-12-19_02-00-00'))->toBe(['backups/production-cluster/2026-12-19_02-00-00/notes.txt']);
    });

    it('is not touched by the cleanup and history of the Backups page', function () {
        $this->pair->user->retentionSettings()->create(['key' => 'retention_count', 'value' => '1']);
        backUpDaily($this->pair, 3);
        $this->artisan('backups:cleanup')->assertSuccessful();

        expect(keptFolders())->toHaveCount(3);
        $this->get(route('backups.index'))->assertInertia(fn ($page) => $page->has('backups.data', 0));
    });
});
