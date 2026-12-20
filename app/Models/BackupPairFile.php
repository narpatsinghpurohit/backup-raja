<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BackupPairFile extends Model
{
    use HasFactory;

    public const IN_PROGRESS = ['copying', 'uploading'];

    protected $fillable = [
        'backup_pair_run_id',
        'name',
        'file_name',
        'status',
        'size',
        'storage_ref',
        'started_at',
        'completed_at',
        'error_message',
    ];

    protected $casts = [
        'size' => 'integer',
        'started_at' => 'datetime',
        'completed_at' => 'datetime',
    ];

    public function run(): BelongsTo
    {
        return $this->belongsTo(BackupPairRun::class, 'backup_pair_run_id');
    }
}
