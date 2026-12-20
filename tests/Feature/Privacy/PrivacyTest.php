<?php

use App\Http\Middleware\EnsureOwner;
use App\Models\BackupOperation;
use App\Models\BackupPair;
use App\Models\BackupPairFile;
use App\Models\BackupPairRestore;
use App\Models\BackupPairRun;
use App\Models\BackupSchedule;
use App\Models\Connection;
use App\Models\RestoreOperation;
use App\Models\User;
use App\Services\GoogleDriveService;
use App\Services\GoogleOAuthService;
use App\Services\LogService;
use App\Services\UserStorageFolder;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FakeMongoCluster;

/*
 * Anna has one of everything, each with "annas" somewhere in it. Bob has an account and nothing else.
 */
beforeEach(function () {
    FakeMongoCluster::install($this->app);
    Queue::fake();
    Storage::fake('local');

    [$this->anna, $this->bob] = User::factory()->count(2)->create();
    $this->source = Connection::factory()->mongodb()->for($this->anna)->create(['name' => 'annas-source']);
    $this->drive = Connection::factory()->googleDrive()->for($this->anna)->create(['name' => 'annas-drive']);
    $this->destination = Connection::factory()->localStorage()->for($this->anna)->create([
        'name' => 'annas-disk', 'credentials' => ['disk' => 'local', 'path' => UserStorageFolder::root($this->anna).'/annas-folder'],
    ]);
    $ends = ['source_connection_id' => $this->source->id, 'destination_connection_id' => $this->destination->id];

    $schedule = BackupSchedule::factory()->for($this->anna)->create([...$ends, 'name' => 'annas-schedule']);
    $backup = BackupOperation::factory()->completed()->for($this->anna)->create([...$ends, 'archive_path' => '/annas-archive']);
    $restore = RestoreOperation::factory()->for($this->anna)->create(['backup_operation_id' => $backup->id, 'destination_connection_id' => $this->source->id]);
    $pair = BackupPair::factory()->for($this->anna)->create([...$ends, 'name' => 'annas-pair']);
    $run = BackupPairRun::factory()->for($pair, 'pair')->create(['folder' => 'annas-run/1']);
    BackupPairFile::factory()->for($run, 'run')->create(['name' => 'annas-database']);
    $pairRestore = BackupPairRestore::create(['backup_pair_run_id' => $run->id, 'destination_connection_id' => $this->source->id, 'items' => [], 'status' => 'completed']);

    foreach ([$backup, $restore, $pairRestore] as $record) {
        app(LogService::class)->log($record, 'info', 'annas-log');
    }

    $this->records = [
        'connection' => $this->source, 'schedule' => $schedule, 'backup' => $backup, 'pair' => $pair, 'run' => $run,
    ];
    $this->recordFor = fn ($route, $name) => $name === 'restore'
        ? (str_starts_with($route->uri(), 'pairs/') ? $pairRestore : $restore)
        : $this->records[$name] ?? null;
    $this->appRoutes = fn () => collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($route) => str_contains($route->getActionName(), 'App\\Http\\Controllers') || $route->uri() === 'dashboard');
});

it('lets nobody but the owner reach a record, on any route', function () {
    $checked = [];

    foreach (($this->appRoutes)() as $route) {
        $parameters = collect($route->parameterNames())->mapWithKeys(fn ($name) => [$name => ($this->recordFor)($route, $name)]);

        if ($parameters->isEmpty() || $parameters->contains(null)) {
            continue;
        }

        foreach (array_diff($route->methods(), ['HEAD']) as $method) {
            $url = '/'.str_replace(
                $parameters->keys()->map(fn ($name) => "{{$name}}")->all(),
                $parameters->map->getKey()->values()->all(),
                $route->uri()
            );
            $response = $this->actingAs($this->bob)->call($method, $url);
            expect($response->status())->toBe(403, "{$method} {$url}");
            $checked[] = "{$method} {$route->uri()}";
        }
    }

    // Everything with a record in its address, so that a new kind of record cannot be forgotten here
    $unchecked = ($this->appRoutes)()->filter(fn ($route) => $route->parameterNames())
        ->reject(fn ($route) => in_array("{$route->methods()[0]} {$route->uri()}", $checked, true))
        ->map->uri()->values()->all();
    expect($unchecked)->toBe(['api/google-drive/folders/{id}'])->and(count($checked))->toBeGreaterThanOrEqual(35);
});

it('puts the owner check on every route that needs a login', function () {
    $open = ($this->appRoutes)()
        ->filter(fn ($route) => in_array('auth', $route->gatherMiddleware(), true) && ! in_array(EnsureOwner::class, $route->gatherMiddleware(), true))
        ->map->uri()->unique()->values()->all();

    // These only ever show the account that is signed in
    expect($open)->toBe(['settings/profile', 'settings/password', 'settings/two-factor']);
});

it('shows nothing of another user on any page', function () {
    $pages = ($this->appRoutes)()
        ->filter(fn ($route) => in_array('GET', $route->methods(), true) && ! $route->parameterNames())
        ->reject(fn ($route) => str_contains($route->uri(), 'google'))
        ->map->uri();

    expect($pages->all())->toContain('dashboard', 'backups', 'connections', 'schedules', 'pairs', 'settings/retention');

    foreach ($pages as $page) {
        $query = $page === 'api/local-storage/folders' ? '?disk=local' : '';
        expect($this->actingAs($this->bob)->get("/{$page}{$query}")->content())->not->toContain('annas', $page);
    }

    // The same pages do show it to Anna, or the check above would prove nothing
    foreach (['dashboard', 'backups', 'connections', 'schedules', 'pairs'] as $page) {
        expect($this->actingAs($this->anna)->get("/{$page}")->content())->toContain('annas');
    }
});

it('counts only your own backups on the dashboard', function () {
    $this->actingAs($this->bob)->get(route('dashboard'))->assertInertia(fn ($page) => $page
        ->where('stats.total_backups', 0)->where('stats.successful_backups', 0)->where('stats.total_connections', 0)->has('recentBackups', 0));
    $this->actingAs($this->anna)->get(route('dashboard'))->assertInertia(fn ($page) => $page
        ->where('stats.total_backups', 1)->where('stats.successful_backups', 1)->where('stats.total_connections', 3)->has('recentBackups', 1));
});

it('still gives owners their own logs', function () {
    $this->actingAs($this->anna);

    $this->getJson("/api/backups/{$this->records['backup']->id}/logs")->assertOk()->assertJsonPath('logs.0.message', 'annas-log');
    $this->getJson("/api/backups/{$this->records['backup']->id}/status")->assertOk();
    $this->getJson('/api/restores/'.RestoreOperation::sole()->id.'/logs')->assertOk()->assertJsonPath('logs.0.message', 'annas-log');
});

describe('Google Drive', function () {
    it('does not open the Drive of another user', function () {
        $this->mock(GoogleDriveService::class)->shouldNotReceive('listFolders', 'searchFolders', 'getFolderDetails', 'createFolder', 'refreshTokenIfExpired');
        $this->actingAs($this->bob);

        $this->getJson("/api/google-drive/folders?connection_id={$this->drive->id}")->assertUnauthorized();
        $this->getJson("/api/google-drive/folders/search?q=a&connection_id={$this->drive->id}")->assertUnauthorized();
        $this->getJson("/api/google-drive/folders/some-id?connection_id={$this->drive->id}")->assertUnauthorized();
        $this->postJson('/api/google-drive/folders', ['name' => 'x', 'connection_id' => $this->drive->id])->assertUnauthorized();
    });

    it('opens your own', function () {
        $service = $this->mock(GoogleDriveService::class);
        $service->shouldReceive('refreshTokenIfExpired')->andReturn(['token_refreshed' => false]);
        $service->shouldReceive('listFolders')->once()->andReturn([]);

        $this->actingAs($this->anna)->getJson("/api/google-drive/folders?connection_id={$this->drive->id}")->assertOk();
    });

    it('never puts your Google login into the connection of another user', function () {
        $oauth = $this->mock(GoogleOAuthService::class);
        $oauth->shouldReceive('isConfigured')->andReturnTrue();
        $oauth->shouldReceive('getAuthorizationUrl')->andReturn('https://accounts.google.com');
        $oauth->shouldReceive('exchangeCodeForTokens')->andReturn(['access_token' => 'new-token', 'refresh_token' => 'new-refresh']);
        $oauth->shouldReceive('getUserEmail')->andReturn('someone@example.com');
        $before = $this->drive->credentials;

        $this->actingAs($this->bob)->get("/oauth/google/redirect?connection_id={$this->drive->id}")->assertNotFound();

        // Even when the number got into the session some other way
        $this->withSession(['google_oauth_state' => 's', 'google_oauth_connection_id' => $this->drive->id])
            ->get('/oauth/google/callback?state=s&code=c');
        expect($this->drive->fresh()->credentials)->toBe($before);

        $this->actingAs($this->anna)->withSession(['google_oauth_state' => 's', 'google_oauth_connection_id' => $this->drive->id])
            ->get('/oauth/google/callback?state=s&code=c');
        expect($this->drive->fresh()->credentials['access_token'])->toBe('new-token');
    });
});

describe('folders on the server', function () {
    beforeEach(function () {
        $this->input = fn (string $path, string $disk = 'local') => [
            'name' => 'Disk', 'type' => 'local_storage', 'credentials' => ['disk' => $disk, 'path' => $path],
        ];
    });

    it('shows and creates only folders of your own', function () {
        Storage::disk('local')->makeDirectory('backups/old');
        Storage::disk('local')->makeDirectory(UserStorageFolder::root($this->anna).'/annas-folder/deep');

        $this->actingAs($this->bob)->getJson('/api/local-storage/folders?disk=local')->assertOk()->assertExactJson(['folders' => []]);
        $this->postJson('/api/local-storage/folders', ['disk' => 'local', 'path' => '', 'name' => 'mine'])->assertCreated()
            ->assertJsonPath('folder.path', '/mine');
        Storage::disk('local')->assertExists(UserStorageFolder::root($this->bob).'/mine');
        $this->getJson('/api/local-storage/folders?disk=local')->assertJsonCount(1, 'folders')->assertJsonPath('folders.0.id', 'mine');

        $this->actingAs($this->anna)->getJson('/api/local-storage/folders?disk=local&path=annas-folder')
            ->assertJsonPath('folders.0.id', 'annas-folder/deep')->assertJsonPath('folders.0.parentPath', 'annas-folder');
    });

    it('does not leave that folder', function (string $path) {
        $this->actingAs($this->bob)->getJson('/api/local-storage/folders?disk=local&path='.urlencode($path))->assertStatus(400);
        $this->post(route('connections.store'), ($this->input)($path))->assertSessionHasErrors('error');

        expect($this->bob->connections()->count())->toBe(0);
    })->with(['../1', '..', 'a/../../1', './a', 'a\\..\\b']);

    it('keeps two users with the same path apart', function () {
        foreach ([$this->anna, $this->bob] as $user) {
            $this->actingAs($user)->post(route('connections.store'), ($this->input)('/backups/'))->assertSessionHasNoErrors();
            expect($user->connections()->latest('id')->first()->credentials['path'])->toBe("users/{$user->id}/backups");
        }

        // Asking for the folder of another user by its full path makes a folder of your own
        $this->post(route('connections.store'), ($this->input)("users/{$this->anna->id}/backups"));
        expect($this->bob->connections()->latest('id')->first()->credentials['path'])->toBe("users/{$this->bob->id}/users/{$this->anna->id}/backups");
    });

    it('shows the short path and leaves existing folders where they are', function () {
        $old = Connection::factory()->localStorage()->for($this->bob)->create(['credentials' => ['disk' => 'local', 'path' => 'backups']]);
        $this->actingAs($this->anna)->get(route('connections.edit', $this->destination))
            ->assertInertia(fn ($page) => $page->where('connection.credentials.path', 'annas-folder'));
        $this->put(route('connections.update', $this->destination), ($this->input)('annas-folder'))->assertSessionHasNoErrors();
        expect($this->destination->fresh()->credentials['path'])->toBe("users/{$this->anna->id}/annas-folder");

        $this->actingAs($this->bob)->put(route('connections.update', $old), ($this->input)('backups'))->assertSessionHasNoErrors();
        expect($old->fresh()->credentials['path'])->toBe('backups');

        $this->put(route('connections.update', $old), ($this->input)('backups/new'));
        expect($old->fresh()->credentials['path'])->toBe("users/{$this->bob->id}/backups/new");
    });
});

it('does not give away the schedule names of other users', function () {
    $mine = fn () => ['name' => 'annas-schedule', 'frequency_preset' => 'daily',
        'source_connection_id' => Connection::factory()->mongodb()->for($this->bob)->create()->id,
        'destination_connection_id' => Connection::factory()->s3Destination()->for($this->bob)->create()->id];

    $this->actingAs($this->bob)->post(route('schedules.store'), $mine())->assertSessionHasNoErrors();
    $this->post(route('schedules.store'), $mine())->assertSessionHasErrors('name');
    $this->put(route('schedules.update', $this->bob->backupSchedules()->sole()), $mine())->assertSessionHasNoErrors();
});
