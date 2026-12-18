<?php

use App\Models\BackupOperation;
use App\Models\BackupSchedule;
use App\Models\Connection;
use App\Models\RetentionSetting;
use App\Models\User;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    $this->user = User::factory()->create();
});

describe('Retention Settings Index', function () {
    it('redirects guests to login page', function () {
        $this->get(route('settings.retention'))
            ->assertRedirect(route('login'));
    });

    it('allows authenticated users to view retention settings', function () {
        $this->actingAs($this->user)
            ->get(route('settings.retention'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('settings/retention'));
    });

    it('displays current retention settings', function () {
        RetentionSetting::factory()->retentionCount(10)->for($this->user)->create();
        RetentionSetting::factory()->retentionDays(30)->for($this->user)->create();

        $this->actingAs($this->user)
            ->get(route('settings.retention'))
            ->assertOk()
            ->assertInertia(
                fn ($page) => $page
                    ->where('settings.retention_count', '10')
                    ->where('settings.retention_days', '30')
            );
    });
});

describe('Retention Settings Update', function () {
    it('updates retention settings', function () {
        $this->actingAs($this->user)
            ->put(route('settings.retention.update'), [
                'retention_count' => 20,
                'retention_days' => 60,
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('retention_settings', [
            'key' => 'retention_count',
            'value' => '20',
        ]);

        $this->assertDatabaseHas('retention_settings', [
            'key' => 'retention_days',
            'value' => '60',
        ]);
    });

    it('can set retention count only', function () {
        $this->actingAs($this->user)
            ->put(route('settings.retention.update'), [
                'retention_count' => 15,
                'retention_days' => null,
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('retention_settings', [
            'key' => 'retention_count',
            'value' => '15',
        ]);
    });

    it('can set retention days only', function () {
        $this->actingAs($this->user)
            ->put(route('settings.retention.update'), [
                'retention_count' => null,
                'retention_days' => 45,
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('retention_settings', [
            'key' => 'retention_days',
            'value' => '45',
        ]);
    });
});

describe('Cleanup', function () {
    beforeEach(function () {
        Storage::fake('local');
        RetentionSetting::factory()->retentionDays(30)->for($this->user)->create();

        $this->backupFor = function (User $user, int $daysOld, array $attributes = []) {
            $path = Storage::disk('local')->path('backups/'.fake()->unique()->uuid().'.tar.gz');
            Storage::disk('local')->put('backups/'.basename($path), 'backup');

            return BackupOperation::factory()->completed()->for($user)
                ->for($this->source[$user->id] ??= Connection::factory()->mongodb()->for($user)->create(), 'sourceConnection')
                ->for($this->storage[$user->id] ??= Connection::factory()->localStorage()->for($user)->create(), 'destinationConnection')
                ->create(['created_at' => now()->subDays($daysOld), 'archive_path' => $path, ...$attributes]);
        };
        $this->source = $this->storage = [];

        $this->old = ($this->backupFor)($this->user, 45);
        $this->recent = ($this->backupFor)($this->user, 5);
        $this->protectedOld = ($this->backupFor)($this->user, 45, ['is_protected' => true]);
    });

    it('previews only what would be deleted', function () {
        $this->actingAs($this->user)
            ->get(route('settings.cleanup.preview'))
            ->assertOk()
            ->assertJson(['count' => 1, 'backups' => [['id' => $this->old->id]]]);
    });

    it('deletes expired backups and keeps recent and protected ones', function () {
        $oldFile = $this->old->archive_path;

        $this->actingAs($this->user)
            ->post(route('settings.cleanup.run'))
            ->assertRedirect()
            ->assertSessionHas('success');

        expect($this->old->fresh()->is_deleted)->toBeTrue()
            ->and(file_exists($oldFile))->toBeFalse()
            ->and($this->recent->fresh()->is_deleted)->toBeFalse()
            ->and($this->protectedOld->fresh()->is_deleted)->toBeFalse()
            ->and(file_exists($this->protectedOld->archive_path))->toBeTrue();
    });

    it('leaves the backups and settings of other users alone', function () {
        $other = User::factory()->create();
        $theirOrphan = ($this->backupFor)($other, 400);
        $theirSchedule = BackupSchedule::factory()->for($other)->create(['retention_days' => 1]);
        $theirScheduled = ($this->backupFor)($other, 400, ['backup_schedule_id' => $theirSchedule->id]);

        $this->actingAs($this->user)->get(route('settings.retention'))
            ->assertInertia(fn ($page) => $page->where('expiredCount', 1)->where('expiredBackups.0.id', $this->old->id));
        $this->actingAs($this->user)->post(route('settings.cleanup.run'));
        $this->actingAs($other)->put(route('settings.retention.update'), ['retention_count' => 3, 'retention_days' => null]);

        expect($theirOrphan->fresh()->is_deleted)->toBeFalse()
            ->and($theirScheduled->fresh()->is_deleted)->toBeFalse()
            ->and($this->user->retentionSettings()->pluck('value', 'key')->all())->toBe(['retention_days' => '30'])
            ->and($other->retentionSettings()->where('key', 'retention_count')->value('value'))->toBe('3');
    });

    it('applies each owner\'s own settings in the nightly cleanup', function () {
        $keepsLonger = User::factory()->create();
        RetentionSetting::factory()->retentionDays(90)->for($keepsLonger)->create();
        $withinTheirs = ($this->backupFor)($keepsLonger, 45);
        $beyondTheirs = ($this->backupFor)($keepsLonger, 100);
        $noSettings = ($this->backupFor)(User::factory()->create(), 400);

        $this->artisan('backups:cleanup')->assertSuccessful();

        expect($this->old->fresh()->is_deleted)->toBeTrue()
            ->and($withinTheirs->fresh()->is_deleted)->toBeFalse()
            ->and($beyondTheirs->fresh()->is_deleted)->toBeTrue()
            ->and($noSettings->fresh()->is_deleted)->toBeFalse();
    });
});
