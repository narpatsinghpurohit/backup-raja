<?php

namespace Database\Factories;

use App\Models\BackupPair;
use App\Models\Connection;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<BackupPair>
 */
class BackupPairFactory extends Factory
{
    protected $model = BackupPair::class;

    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'name' => fake()->words(3, true),
            'source_connection_id' => fn (array $attributes) => Connection::factory()->mongodb()->create(['user_id' => $attributes['user_id']]),
            'destination_connection_id' => fn (array $attributes) => Connection::factory()->localStorage()->create([
                'user_id' => $attributes['user_id'],
                'credentials' => ['disk' => 'local', 'path' => 'backups'],
            ]),
            'folder' => 'production-cluster',
            'scope' => BackupPair::SCOPE_ALL,
            'databases' => null,
            'include_users' => false,
            'is_scheduled' => false,
            'frequency' => null,
            'cron_expression' => null,
            'next_run_at' => null,
            'retention_count' => null,
            'retention_days' => null,
        ];
    }

    public function daily(): static
    {
        return $this->state([
            'is_scheduled' => true,
            'frequency' => 'daily',
            'cron_expression' => '0 2 * * *',
            'next_run_at' => now()->addDay()->setTime(2, 0),
        ]);
    }
}
