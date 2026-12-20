<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One backup of a pair: a folder at the destination with one file per database.
 */
class BackupPairRun extends Model
{
    use HasFactory;

    public const ACTIVE = ['pending', 'running'];

    protected $fillable = [
        'backup_pair_id',
        'source_connection_id',
        'destination_connection_id',
        'status',
        'folder',
        'folder_ref',
        'started_at',
        'completed_at',
        'error_message',
    ];

    protected $casts = [
        'started_at' => 'datetime',
        'completed_at' => 'datetime',
    ];

    public function pair(): BelongsTo
    {
        return $this->belongsTo(BackupPair::class, 'backup_pair_id');
    }

    public function sourceConnection(): BelongsTo
    {
        return $this->belongsTo(Connection::class, 'source_connection_id');
    }

    public function destinationConnection(): BelongsTo
    {
        return $this->belongsTo(Connection::class, 'destination_connection_id');
    }

    public function files(): HasMany
    {
        return $this->hasMany(BackupPairFile::class)->orderBy('id');
    }

    public function restores(): HasMany
    {
        return $this->hasMany(BackupPairRestore::class);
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
