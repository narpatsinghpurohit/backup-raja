<?php

use App\Jobs\BackupJob;
use App\Models\BackupOperation;
use App\Models\BackupSchedule;
use App\Models\Connection;
use App\Models\RestoreOperation;
use App\Models\User;
use App\Services\Ssh\SshConnectionFactory;
use App\Services\Validators\ConnectionValidatorFactory;
use App\Services\Validators\ConnectionValidatorInterface;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeNeo4jServer;

beforeEach(function () {
    Queue::fake();
    $this->user = User::factory()->create();

    $validator = Mockery::mock(ConnectionValidatorInterface::class);
    $validator->shouldReceive('validate')->andReturnUsing(function (array $credentials) {
        $this->validated = $credentials;

        return true;
    });
    $factory = Mockery::mock(ConnectionValidatorFactory::class);
    $factory->shouldReceive('make')->andReturn($validator);
    $this->app->instance(ConnectionValidatorFactory::class, $factory);

    $this->form = [
        'host' => '203.0.113.10',
        'port' => '22',
        'username' => 'ubuntu',
        'auth_method' => 'key',
        'private_key' => 'SECRET-KEY',
        'passphrase' => '',
        'password' => '',
        'database' => 'neo4j',
        'service_manager' => 'neo4j',
        'remote_path' => 'dumps',
        'host_fingerprint' => FakeNeo4jServer::FINGERPRINT,
        'accepts_downtime' => '1',
    ];
});

it('creates a connection and stores only what it needs', function () {
    $this->actingAs($this->user)
        ->post(route('connections.store'), ['name' => 'Production', 'type' => 'neo4j', 'credentials' => $this->form])
        ->assertRedirect(route('connections.index'))
        ->assertSessionHasNoErrors();

    $stored = $this->user->connections()->sole()->credentials;

    expect($stored)->toMatchArray(['host' => '203.0.113.10', 'port' => 22, 'private_key' => 'SECRET-KEY'])
        ->and($stored)->not->toHaveKeys(['password', 'accepts_downtime'])
        ->and($this->validated)->toEqual($stored);
});

it('rejects incomplete or unsafe input', function (string $field, string $value) {
    $this->actingAs($this->user)
        ->post(route('connections.store'), ['name' => 'x', 'type' => 'neo4j', 'credentials' => [...$this->form, $field => $value]])
        ->assertSessionHasErrors("credentials.{$field}");

    expect(Connection::count())->toBe(0);
})->with([
    ['private_key', ''],
    ['host', 'host; rm -rf /'],
    ['host', '-oProxyCommand=x'],
    ['port', '70000'],
    ['username', 'root$(id)'],
    ['database', 'neo4j; reboot'],
    ['database', '--verbose'],
    ['remote_path', '../../etc'],
    ['remote_path', '-rf'],
    ['remote_path', 'dumps $(id)'],
    ['service_manager', 'sh'],
    ['host_fingerprint', ''],
    ['accepts_downtime', ''],
]);

it('keeps the saved key when an edit leaves it empty', function () {
    $connection = Connection::factory()->neo4j()->for($this->user)->create();

    $this->actingAs($this->user)
        ->put(route('connections.update', $connection), [
            'name' => 'Renamed', 'type' => 'neo4j', 'credentials' => [...$this->form, 'private_key' => ''],
        ])
        ->assertSessionHasNoErrors();

    expect($connection->fresh()->credentials)->toMatchArray(['host' => '203.0.113.10', 'private_key' => 'factory-private-key']);
});

it('asks for a password when an edit switches to password login', function () {
    $connection = Connection::factory()->neo4j()->for($this->user)->create();

    $this->actingAs($this->user)
        ->put(route('connections.update', $connection), [
            'name' => 'x', 'type' => 'neo4j', 'credentials' => [...$this->form, 'auth_method' => 'password'],
        ])
        ->assertSessionHasErrors('error');

    expect($connection->fresh()->credentials['auth_method'])->toBe('key');
});

it('never sends secrets to the browser', function () {
    $connection = Connection::factory()->neo4j()->for($this->user)->create();
    $storage = Connection::factory()->localStorage()->for($this->user)->create();
    $backup = BackupOperation::factory()->completed()->for($this->user)
        ->for($connection, 'sourceConnection')->for($storage, 'destinationConnection')->create();
    $restore = RestoreOperation::factory()->for($this->user)
        ->for($backup, 'backupOperation')->for($connection, 'destinationConnection')->create();
    $schedule = BackupSchedule::factory()->for($this->user)
        ->for($connection, 'sourceConnection')->for($storage, 'destinationConnection')->create();

    foreach ([
        route('dashboard'), route('connections.index'), route('connections.edit', $connection), route('connections.duplicate', $connection),
        route('backups.index'), route('backups.create'), route('backups.show', $backup), route('restores.create', $backup),
        route('restores.show', $restore), route('schedules.index'), route('schedules.create'), route('schedules.edit', $schedule),
        route('schedules.show', $schedule), route('settings.retention'),
    ] as $url) {
        $this->actingAs($this->user)->get($url)->assertOk()->assertDontSee('factory-private-key');
    }
});

it('shows the server fingerprint', function () {
    $this->app->instance(SshConnectionFactory::class, $server = new FakeNeo4jServer);

    $this->actingAs($this->user)
        ->postJson(route('neo4j.fingerprint'), ['host' => '203.0.113.10', 'port' => 22])
        ->assertOk()
        ->assertExactJson(['fingerprint' => FakeNeo4jServer::FINGERPRINT]);

    $this->actingAs($this->user)
        ->postJson(route('neo4j.fingerprint'), ['host' => 'http://x', 'port' => 22])
        ->assertUnprocessable();

    $server->destroy();
});

it('only restores Neo4j backups to Neo4j, without suggesting a server', function () {
    $neo4j = Connection::factory()->neo4j()->for($this->user)->create();
    $mongo = Connection::factory()->mongodb()->for($this->user)->create();
    $storage = Connection::factory()->localStorage()->for($this->user)->create();
    $backups = collect([$neo4j, $mongo])->map(fn ($source) => BackupOperation::factory()->completed()->for($this->user)
        ->for($source, 'sourceConnection')->for($storage, 'destinationConnection')
        ->create(['metadata' => ['source_database' => 'neo4j']]));

    $this->actingAs($this->user)->get(route('restores.create', $backups[0]))
        ->assertInertia(fn ($page) => $page->has('destinations', 1)
            ->where('destinations.0.id', $neo4j->id)->where('destinations.0.is_match', false));

    foreach ([[$backups[0], $mongo], [$backups[1], $neo4j]] as [$backup, $target]) {
        $this->actingAs($this->user)
            ->post(route('restores.store', $backup), ['destination_connection_id' => $target->id, 'config' => ['database' => 'x']])
            ->assertSessionHasErrors('error');
    }

    expect(RestoreOperation::count())->toBe(0);
});

it('runs scheduled backups from cron for the owner of the schedule', function () {
    $schedule = BackupSchedule::factory()->for($this->user)
        ->for(Connection::factory()->neo4j()->for($this->user), 'sourceConnection')
        ->for(Connection::factory()->localStorage()->for($this->user), 'destinationConnection')
        ->create(['is_active' => true, 'next_run_at' => now()->subMinute()]);

    $this->artisan('backups:run-scheduled')->assertSuccessful();

    $backup = BackupOperation::sole();
    expect($backup->user_id)->toBe($this->user->id)->and($backup->backup_schedule_id)->toBe($schedule->id);
    Queue::assertPushed(BackupJob::class, 1);
});

it('does not let a schedule use the connections of someone else', function () {
    $theirs = Connection::factory()->neo4j()->create();
    $own = Connection::factory()->localStorage()->for($this->user)->create();
    $schedule = BackupSchedule::factory()->for($this->user)->create();
    $form = ['name' => 'x', 'source_connection_id' => $theirs->id, 'destination_connection_id' => $own->id, 'frequency_preset' => 'daily'];

    $this->actingAs($this->user)->post(route('schedules.store'), $form)->assertSessionHasErrors('source_connection_id');
    $this->actingAs($this->user)->put(route('schedules.update', $schedule), $form)->assertSessionHasErrors('source_connection_id');
});
