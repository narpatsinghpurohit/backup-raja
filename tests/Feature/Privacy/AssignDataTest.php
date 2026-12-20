<?php

use App\Models\BackupOperation;
use App\Models\BackupPair;
use App\Models\BackupSchedule;
use App\Models\Connection;
use App\Models\RestoreOperation;
use App\Models\User;
use Illuminate\Support\Facades\Hash;

beforeEach(function () {
    $this->owner = User::factory()->create(['email' => 'owner@example.org']);
    $this->first = User::factory()->create(['email' => 'first@example.org']);
    $this->second = User::factory()->create(['email' => 'second@example.org']);

    $this->connection = Connection::factory()->for($this->first)->create();
    $ends = ['source_connection_id' => $this->connection->id, 'destination_connection_id' => $this->connection->id];
    BackupSchedule::factory()->for($this->first)->create($ends);
    $this->backups = BackupOperation::factory()->completed()->count(3)->for($this->first)->create($ends);
    RestoreOperation::factory()->for($this->first)->create(['backup_operation_id' => $this->backups[0]->id, 'destination_connection_id' => $this->connection->id]);
    BackupPair::factory()->for($this->second)->create();
    Connection::factory()->for($this->owner)->create();

    $this->ownedBy = fn (User $user) => [
        $user->connections()->count(), $user->backupSchedules()->count(), $user->backupOperations()->count(),
        $user->restoreOperations()->count(), $user->backupPairs()->count(),
    ];
});

it('moves the data of everybody to one account', function () {
    $this->artisan('data:assign', ['email' => 'Owner@Example.org'])
        ->expectsTable(['Now owned by', 'Connections', 'Schedules', 'Backups', 'Restores', 'Pairs'], [
            ['first@example.org', 1, 1, 3, 1, 0],
            ['second@example.org', 2, 0, 0, 0, 1],
        ])
        ->expectsConfirmation('Move them? This cannot be undone, because who owned what is not kept.', 'yes')
        ->assertSuccessful();

    expect(($this->ownedBy)($this->owner))->toBe([4, 1, 3, 1, 1])
        ->and(($this->ownedBy)($this->first))->toBe([0, 0, 0, 0, 0])
        ->and(User::count())->toBe(3);
    $this->actingAs($this->owner)->get(route('backups.show', $this->backups[0]))->assertOk();
    $this->actingAs($this->first)->get(route('backups.show', $this->backups[0]))->assertForbidden();

    $this->artisan('data:assign', ['email' => 'owner@example.org'])->expectsOutput('owner@example.org already owns everything.')->assertSuccessful();
});

it('moves nothing without a yes', function (array $options, bool $asks) {
    $command = $this->artisan('data:assign', ['email' => 'owner@example.org', ...$options]);

    if ($asks) {
        $command->expectsConfirmation('Move them? This cannot be undone, because who owned what is not kept.', 'no');
    }

    $command->assertSuccessful()->execute();
    expect(($this->ownedBy)($this->first))->toBe([1, 1, 3, 1, 0]);
})->with(['dry run' => [['--dry-run' => true], false], 'answered no' => [[], true]]);

it('moves nothing to an account that does not exist', function () {
    $this->artisan('data:assign', ['email' => 'typo@example.org', '--force' => true])->assertFailed();

    expect(($this->ownedBy)($this->first))->toBe([1, 1, 3, 1, 0]);
});

it('warns before the cleanup settings of the new owner would delete backups', function () {
    $this->owner->retentionSettings()->create(['key' => 'retention_count', 'value' => '1']);

    $this->artisan('data:assign', ['email' => 'owner@example.org', '--dry-run' => true])
        ->expectsOutputToContain('2 of these backups would be deleted by the next nightly cleanup')->assertSuccessful();
    expect(($this->ownedBy)($this->first))->toBe([1, 1, 3, 1, 0]);
});

it('points out the account that everybody knows the password of', function () {
    $admin = User::factory()->create(['email' => 'admin@example.com', 'password' => Hash::make('password')]);
    $this->artisan('data:assign', ['email' => 'owner@example.org', '--force' => true])->expectsOutputToContain('anyone can sign in')->assertSuccessful();

    $admin->update(['password' => 'something else entirely']);
    $this->artisan('data:assign', ['email' => 'owner@example.org'])->doesntExpectOutputToContain('anyone can sign in')->assertSuccessful();
});
