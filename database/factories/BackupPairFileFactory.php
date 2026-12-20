<?php

namespace Database\Factories;

use App\Models\BackupPairFile;
use App\Models\BackupPairRun;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<BackupPairFile>
 */
class BackupPairFileFactory extends Factory
{
    protected $model = BackupPairFile::class;

    public function definition(): array
    {
        return [
            'backup_pair_run_id' => BackupPairRun::factory(),
            'name' => fake()->unique()->word(),
            'file_name' => fn (array $attributes) => "{$attributes['name']}.tar.gz",
            'status' => 'saved',
            'size' => 1024,
            'storage_ref' => fn (array $attributes) => "backups/test/{$attributes['file_name']}",
        ];
    }
}
