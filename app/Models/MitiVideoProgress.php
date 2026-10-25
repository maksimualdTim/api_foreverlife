<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** How far a partner has watched a video. It only grows. */
final class MitiVideoProgress extends Model
{
    protected $table = 'miti_video_progress';

    protected $fillable = ['user_id', 'video_id', 'watched_seconds', 'completed', 'completed_at', 'last_played_at'];

    protected function casts(): array
    {
        return [
            'watched_seconds' => 'integer',
            'completed' => 'boolean',
            'completed_at' => 'immutable_datetime',
            'last_played_at' => 'immutable_datetime',
        ];
    }

    public function video(): BelongsTo
    {
        return $this->belongsTo(MitiVideo::class, 'video_id')->withTrashed();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function percent(int $duration): int
    {
        if ($this->completed) {
            return 100;
        }

        return $duration > 0 ? min(99, intdiv($this->watched_seconds * 100, $duration)) : 0;
    }
}
