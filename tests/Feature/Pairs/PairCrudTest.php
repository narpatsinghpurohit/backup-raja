<?php

use App\Jobs\RunPairBackup;
use App\Models\BackupPair;
use App\Models\BackupPairRun;
use App\Models\Connection;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeMongoCluster;

beforeEach(function () {
    FakeMongoCluster::install($this->app);
    Queue::fake();
    $this->travelTo('2026-12-19 10:24:00');

    $this->user = User::factory()->create();
    $this->source = Connection::factory()->for($this->user)->create([
        'name' => 'Production Cluster',
        'credentials' => ['uri' => 'mongodb://backup:secret@mongo.acme.internal:27017/orders', 'database' => 'orders'],
    ]);
    $this->destination = Connection::factory()->s3Destination()->for($this->user)->create(['name' => 'Backup Bucket']);

    $this->input = [
        'name' => 'Production to Bucket',
        'source_connection_id' => $this->source->id,
        'destination_connection_id' => $this->destination->id,
        'scope' => 'all',
        'databases' => null,
        'include_users' => true,
        'is_scheduled' => true,
        'frequency' => 'daily',
        'time' => '02:30',
        'weekday' => 0,
        'month_day' => 1,
        'cron_expression' => '',
        'retention_count' => 14,
        'retention_days' => null,
        'run_now' => false,
    ];
});

it('redirects guests to the login page', function () {
    $this->get(route('pairs.index'))->assertRedirect(route('login'));
    $this->post(route('pairs.store'), $this->input)->assertRedirect(route('login'));
});

it('lists only the pairs of the user, without credentials', function () {
    $pair = BackupPair::factory()->for($this->user)->create([
        'source_connection_id' => $this->source->id,
        'destination_connection_id' => $this->destination->id,
    ]);
    BackupPair::factory()->create();

    $response = $this->actingAs($this->user)->get(route('pairs.index'))->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Pairs/Index')
            ->has('pairs', 1)
            ->where('pairs.0.id', $pair->id)
            ->where('pairs.0.source.name', 'Production Cluster')
            ->where('pairs.0.source.detail', 'mongo.acme.internal')
            ->where('pairs.0.destination.root', 'backups/')
            ->where('pairs.0.latest_run', null));

    expect($response->getContent())->not->toContain('secret')->not->toContain('backup:');
});

it('offers saved connections and shows each cluster once', function () {
    Connection::factory()->for($this->user)->create([
        'name' => 'Production auth',
        'credentials' => ['uri' => 'mongodb://backup:secret@MONGO.acme.internal/auth?authSource=orders', 'database' => 'auth'],
    ]);
    Connection::factory()->for($this->user)->create([
        'name' => 'Same host, other user',
        'credentials' => ['uri' => 'mongodb://reader:secret@mongo.acme.internal/auth', 'database' => 'auth'],
    ]);
    Connection::factory()->neo4j()->for($this->user)->create(['name' => 'Graph']);
    Connection::factory()->mongodb()->create();

    $this->actingAs($this->user)->get(route('pairs.create'))->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Pairs/Form')
            ->where('pair', null)
            ->has('sources', 3)
            ->where('sources.0.name', 'Graph')
            ->where('sources.1.name', fn ($name) => strtolower($name) === 'mongo.acme.internal')
            ->where('sources.1.connections', ['Production auth', 'Production Cluster'])
            ->where('sources.1.folder', 'mongo-acme-internal')
            ->where('sources.2.name', 'Same host, other user')
            ->has('destinations', 1)
            ->missing('sources.0.credentials'));
});

it('points out a destination that anyone could download from', function () {
    Connection::factory()->localStorage()->for($this->user)->create(['name' => 'Public', 'credentials' => ['disk' => 'public', 'path' => 'backups']]);

    $this->actingAs($this->user)->get(route('pairs.create'))->assertInertia(fn ($page) => $page
        ->where('destinations.0.is_public', false)
        ->where('destinations.1.is_public', true));
});

describe('creating', function () {
    it('saves a pair with its schedule and retention', function () {
        $this->actingAs($this->user)->post(route('pairs.store'), $this->input)
            ->assertRedirect(route('pairs.show', BackupPair::sole()));

        $pair = BackupPair::sole();
        expect($pair->user_id)->toBe($this->user->id)
            ->and($pair->folder)->toBe('production-cluster')
            ->and($pair->scope)->toBe('all')
            ->and($pair->databases)->toBeNull()
            ->and($pair->include_users)->toBeTrue()
            ->and($pair->cron_expression)->toBe('30 2 * * *')
            ->and($pair->next_run_at->toDateTimeString())->toBe('2026-12-20 02:30:00')
            ->and($pair->retention_count)->toBe(14);
        Queue::assertNothingPushed();
    });

    it('can start the first backup right away', function () {
        $this->actingAs($this->user)->post(route('pairs.store'), [...$this->input, 'run_now' => true]);

        expect(BackupPairRun::sole()->folder)->toBe('production-cluster/2026-12-19_10-24-00');
        Queue::assertPushed(RunPairBackup::class, 1);
    });

    it('turns each frequency into a cron expression', function (array $input, string $cron, string $next) {
        $this->actingAs($this->user)->post(route('pairs.store'), [...$this->input, ...$input])->assertSessionHasNoErrors();

        expect(BackupPair::sole()->cron_expression)->toBe($cron)
            ->and(BackupPair::sole()->next_run_at->toDateTimeString())->toBe($next);
    })->with([
        'hourly' => [['frequency' => 'hourly'], '0 * * * *', '2026-12-19 11:00:00'],
        'weekly' => [['frequency' => 'weekly', 'weekday' => 3, 'time' => '23:05'], '5 23 * * 3', '2026-12-23 23:05:00'],
        'monthly' => [['frequency' => 'monthly', 'month_day' => 28], '30 2 28 * *', '2026-12-28 02:30:00'],
        'custom' => [['frequency' => 'custom', 'cron_expression' => '0 4 * * 1-5'], '0 4 * * 1-5', '2026-12-21 04:00:00'],
    ]);

    it('keeps the chosen time of a pair that is not scheduled', function () {
        $this->actingAs($this->user)->post(route('pairs.store'), [...$this->input, 'is_scheduled' => false]);

        expect(BackupPair::sole()->next_run_at)->toBeNull()
            ->and(BackupPair::sole()->cron_expression)->toBe('30 2 * * *');
    });

    it('saves only the databases that were ticked', function () {
        $this->actingAs($this->user)->post(route('pairs.store'), [...$this->input, 'scope' => 'selected', 'databases' => ['orders', 'auth']]);

        expect(BackupPair::sole()->databases)->toBe(['orders', 'auth']);
    });

    it('ignores database choices for a source without databases', function () {
        $neo4j = Connection::factory()->neo4j()->for($this->user)->create();

        $this->actingAs($this->user)->post(route('pairs.store'), [...$this->input, 'source_connection_id' => $neo4j->id, 'scope' => 'selected', 'databases' => ['x']]);

        expect(BackupPair::sole()->only(['scope', 'databases', 'include_users']))->toBe(['scope' => 'all', 'databases' => null, 'include_users' => false]);
    });

    it('rejects input that cannot work', function (array $input, string $field) {
        $this->actingAs($this->user)->post(route('pairs.store'), [...$this->input, ...$input])->assertSessionHasErrors($field);

        expect(BackupPair::count())->toBe(0);
    })->with([
        'no name' => [['name' => ''], 'name'],
        'no source' => [['source_connection_id' => null], 'source_connection_id'],
        'no destination' => [['destination_connection_id' => null], 'destination_connection_id'],
        'no database ticked' => [['scope' => 'selected', 'databases' => []], 'databases'],
        'a path as database' => [['scope' => 'selected', 'databases' => ['../etc']], 'databases.0'],
        'a system database' => [['scope' => 'selected', 'databases' => ['local']], 'databases.0'],
        'no frequency' => [['frequency' => null], 'frequency'],
        'no time' => [['time' => ''], 'time'],
        'broken cron' => [['frequency' => 'custom', 'cron_expression' => 'every day'], 'cron_expression'],
        'no cron' => [['frequency' => 'custom', 'cron_expression' => ''], 'cron_expression'],
        'keeping nothing' => [['retention_count' => 0], 'retention_count'],
    ]);

    it('rejects connections of somebody else or on the wrong side', function () {
        $foreignSource = Connection::factory()->mongodb()->create();
        $foreignDestination = Connection::factory()->s3Destination()->create();

        $this->actingAs($this->user);
        $this->post(route('pairs.store'), [...$this->input, 'source_connection_id' => $foreignSource->id])->assertSessionHasErrors('source_connection_id');
        $this->post(route('pairs.store'), [...$this->input, 'destination_connection_id' => $foreignDestination->id])->assertSessionHasErrors('destination_connection_id');
        $this->post(route('pairs.store'), [...$this->input, 'destination_connection_id' => $this->source->id])->assertSessionHasErrors('destination_connection_id');
    });
});

describe('editing', function () {
    beforeEach(function () {
        $this->pair = BackupPair::factory()->daily()->for($this->user)->create([
            'source_connection_id' => $this->source->id,
            'destination_connection_id' => $this->destination->id,
        ]);
    });

    it('shows the saved schedule', function () {
        $this->pair->update(['frequency' => 'weekly', 'cron_expression' => '5 23 * * 3']);

        $this->actingAs($this->user)->get(route('pairs.edit', $this->pair))
            ->assertInertia(fn ($page) => $page->component('Pairs/Form')
                ->where('pair.time', '23:05')->where('pair.weekday', 3)->where('pair.month_day', null));
    });

    it('keeps the folder for another connection to the same cluster and changes it for another cluster', function () {
        $sameCluster = Connection::factory()->for($this->user)->create([
            'credentials' => ['uri' => 'mongodb://backup:secret@mongo.acme.internal/auth?authSource=orders', 'database' => 'auth'],
        ]);
        $other = Connection::factory()->for($this->user)->create([
            'name' => 'Staging', 'credentials' => ['uri' => 'mongodb://staging.acme.internal', 'database' => 'auth'],
        ]);
        $this->actingAs($this->user);

        $this->put(route('pairs.update', $this->pair), [...$this->input, 'source_connection_id' => $sameCluster->id])->assertRedirect(route('pairs.show', $this->pair));
        expect($this->pair->fresh()->folder)->toBe('production-cluster');

        $this->put(route('pairs.update', $this->pair), [...$this->input, 'source_connection_id' => $other->id]);
        expect($this->pair->fresh()->folder)->toBe('staging');
    });

    it('pauses and resumes the schedule', function () {
        $this->actingAs($this->user)->post(route('pairs.toggle', $this->pair));
        expect($this->pair->fresh()->is_scheduled)->toBeFalse()->and($this->pair->fresh()->next_run_at)->toBeNull();

        $this->post(route('pairs.toggle', $this->pair));
        expect($this->pair->fresh()->is_scheduled)->toBeTrue()
            ->and($this->pair->fresh()->next_run_at->toDateTimeString())->toBe('2026-12-20 02:00:00');
    });

    it('asks for a schedule when there is none to turn on', function () {
        $this->pair->update(['is_scheduled' => false, 'cron_expression' => null]);

        $this->actingAs($this->user)->post(route('pairs.toggle', $this->pair))->assertRedirect(route('pairs.edit', $this->pair));
    });

    it('deletes a pair, but not while it is running', function () {
        $run = BackupPairRun::factory()->for($this->pair, 'pair')->create(['status' => 'running']);

        $this->actingAs($this->user)->delete(route('pairs.destroy', $this->pair))->assertSessionHasErrors('error');
        expect($this->pair->fresh())->not->toBeNull();

        $run->update(['status' => 'completed']);
        $this->delete(route('pairs.destroy', $this->pair))->assertRedirect(route('pairs.index'));
        expect(BackupPair::count())->toBe(0)->and(BackupPairRun::count())->toBe(0);
    });

    it('is closed to other users', function () {
        $run = BackupPairRun::factory()->for($this->pair, 'pair')->create();
        $this->actingAs(User::factory()->create());

        $this->get(route('pairs.show', $this->pair))->assertForbidden();
        $this->get(route('pairs.edit', $this->pair))->assertForbidden();
        $this->put(route('pairs.update', $this->pair), $this->input)->assertForbidden();
        $this->delete(route('pairs.destroy', $this->pair))->assertForbidden();
        $this->post(route('pairs.run', $this->pair))->assertForbidden();
        $this->post(route('pairs.toggle', $this->pair))->assertForbidden();
        $this->post(route('pairs.runs.retry', [$this->pair, $run]))->assertForbidden();
        $this->post(route('pairs.runs.stop', [$this->pair, $run]))->assertForbidden();
        $this->post(route('pairs.restores.store', [$this->pair, $run]))->assertForbidden();
        $this->getJson(route('pairs.sources.databases', $this->source))->assertForbidden();
    });

    it('does not reach a run through another pair', function () {
        $foreignRun = BackupPairRun::factory()->create(['status' => 'running']);

        $this->actingAs($this->user)->post(route('pairs.runs.stop', [$this->pair, $foreignRun]))->assertNotFound();
        expect($foreignRun->fresh()->status)->toBe('running');
    });

    it('protects the connections it uses', function () {
        $this->actingAs($this->user)->delete(route('connections.destroy', $this->source))->assertSessionHasErrors('error');
        $this->delete(route('connections.destroy', $this->destination))->assertSessionHasErrors('error');
        expect($this->source->fresh())->not->toBeNull()->and($this->destination->fresh())->not->toBeNull();

        $unused = Connection::factory()->for($this->user)->create();
        $this->delete(route('connections.destroy', $unused))->assertSessionHasNoErrors();
        expect($unused->fresh())->toBeNull();
    });
});

describe('looking into a cluster', function () {
    it('lists the databases', function () {
        FakeMongoCluster::$complete = false;

        $this->actingAs($this->user)->getJson(route('pairs.sources.databases', $this->source))->assertOk()
            ->assertExactJson([
                'databases' => [['name' => 'auth', 'size' => 100], ['name' => 'orders', 'size' => 2000], ['name' => 'payments', 'size' => 300]],
                'complete' => false,
                'can_include_users' => true,
            ]);
    });

    it('explains why a cluster cannot be reached', function () {
        FakeMongoCluster::$offline = 'Could not connect to mongo.acme.internal.';

        $this->actingAs($this->user)->getJson(route('pairs.sources.databases', $this->source))
            ->assertStatus(422)->assertJson(['message' => 'Could not connect to mongo.acme.internal.']);
    });

    it('does not save a cluster it cannot reach', function () {
        FakeMongoCluster::$offline = 'Could not connect to billing.acme.internal.';

        $this->actingAs($this->user)->postJson(route('pairs.sources.store'), ['name' => 'Billing', 'uri' => 'mongodb://billing.acme.internal'])->assertStatus(422);
        $this->postJson(route('pairs.sources.store'), ['name' => 'Billing', 'uri' => 'billing.acme.internal'])
            ->assertStatus(422)->assertJson(['message' => 'The URI must start with mongodb:// or mongodb+srv:// and include a host.']);
        expect(Connection::where('name', 'Billing')->exists())->toBeFalse();
    });
});
