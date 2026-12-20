<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;

class BackupPairRestore extends Model
{
    use HasFactory;

    public const ACTIVE = ['pending', 'running'];

    protected $fillable = [
        'backup_pair_run_id',
        'destination_connection_id',
        'items',
        'replace_existing',
        'status',
        'started_at',
        'completed_at',
    ];

    protected $casts = [
        'items' => 'array',
        'replace_existing' => 'boolean',
        'started_at' => 'datetime',
        'completed_at' => 'datetime',
    ];

    public function run(): BelongsTo
    {
        return $this->belongsTo(BackupPairRun::class, 'backup_pair_run_id');
    }

    public function destinationConnection(): BelongsTo
    {
        return $this->belongsTo(Connection::class, 'destination_connection_id');
    }

    public function logs(): MorphMany
    {
        return $this->morphMany(JobLog::class, 'loggable')->orderBy('id');
    }

    public function scopeActive($query)
    {
        return $query->whereIn('status', self::ACTIVE);
    }

    public function isActive(): bool
    {
        return in_array($this->status, self::ACTIVE, true);
    }
}
