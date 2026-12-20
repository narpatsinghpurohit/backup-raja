<?php

namespace App\Models;

use Cron\CronExpression;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A source and a destination joined once, so a backup never asks for them again.
 */
class BackupPair extends Model
{
    use HasFactory;

    public const SCOPE_ALL = 'all';

    public const SCOPE_SELECTED = 'selected';

    public const FREQUENCIES = ['hourly', 'daily', 'weekly', 'monthly', 'custom'];

    protected $fillable = [
        'user_id',
        'name',
        'source_connection_id',
        'destination_connection_id',
        'folder',
        'scope',
        'databases',
        'include_users',
        'is_scheduled',
        'frequency',
        'cron_expression',
        'next_run_at',
        'retention_count',
        'retention_days',
    ];

    protected $casts = [
        'databases' => 'array',
        'include_users' => 'boolean',
        'is_scheduled' => 'boolean',
        'next_run_at' => 'datetime',
        'retention_count' => 'integer',
        'retention_days' => 'integer',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function sourceConnection(): BelongsTo
    {
        return $this->belongsTo(Connection::class, 'source_connection_id');
    }

    public function destinationConnection(): BelongsTo
    {
        return $this->belongsTo(Connection::class, 'destination_connection_id');
    }

    public function runs(): HasMany
    {
        return $this->hasMany(BackupPairRun::class);
    }

    public function latestRun(): HasOne
    {
        return $this->hasOne(BackupPairRun::class)->latestOfMany();
    }

    public function nextRunDate(): ?\DateTime
    {
        return $this->is_scheduled && $this->cron_expression
            ? (new CronExpression($this->cron_expression))->getNextRunDate(now()->toDateTime(), 0, false, config('app.timezone'))
            : null;
    }
}
