<?php

namespace App\Models\Ops;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** One run of lab:backup. Instance-wide (a backup holds every company), so there is deliberately no company scope. */
class Backup extends Model
{
    use HasUuids;

    protected $table = 'backups';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'encrypted' => 'boolean', 'size_bytes' => 'integer', 'row_counts' => 'array', 'verify_result' => 'array',
            'started_at' => 'datetime', 'finished_at' => 'datetime', 'verified_at' => 'datetime',
        ];
    }

    /** Succeeded and its file still exists (not pruned). */
    public function scopeUsable($q)
    {
        return $q->where('status', 'succeeded')->whereNotNull('path');
    }
}
