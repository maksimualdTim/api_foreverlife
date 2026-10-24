<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Audit record of one run of the legacy MITI importer. */
final class MitiImportRun extends Model
{
    public $timestamps = false;

    protected $fillable = ['dry_run', 'status', 'options', 'report', 'error', 'started_at', 'finished_at'];

    protected function casts(): array
    {
        return ['dry_run' => 'boolean', 'options' => 'array', 'report' => 'array', 'started_at' => 'immutable_datetime', 'finished_at' => 'immutable_datetime'];
    }
}
