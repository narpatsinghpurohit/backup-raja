<?php

namespace Database\Factories;

use App\Models\BackupPair;
use App\Models\BackupPairRun;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<BackupPairRun>
 */
class BackupPairRunFactory extends Factory
{
    protected $model = BackupPairRun::class;

    public function definition(): array
    {
        return [
            'backup_pair_id' => BackupPair::factory(),
            'source_connection_id' => fn (array $attributes) => BackupPair::find($attributes['backup_pair_id'])->source_connection_id,
            'destination_connection_id' => fn (array $attributes) => BackupPair::find($attributes['backup_pair_id'])->destination_connection_id,
            'status' => 'completed',
            'folder' => fn () => 'production-cluster/'.fake()->unique()->uuid(),
            'started_at' => now(),
            'completed_at' => now(),
        ];
    }
}
