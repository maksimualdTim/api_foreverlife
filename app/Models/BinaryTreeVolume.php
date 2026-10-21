<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BinaryTreeVolume extends Model
{
    protected $primaryKey = 'user_id';

    public $incrementing = false;

    protected $keyType = 'int';

    public const CREATED_AT = null;

    public const UPDATED_AT = 'updated_at';

    protected $fillable = [
        'user_id',

        'left_volume_without_upgrade',
        'right_volume_without_upgrade',

        'left_volume_with_upgrade',
        'right_volume_with_upgrade',

        'consumed_volume_without_upgrade',
    ];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',

            'left_volume_without_upgrade' => 'decimal:2',
            'right_volume_without_upgrade' => 'decimal:2',

            'left_volume_with_upgrade' => 'decimal:2',
            'right_volume_with_upgrade' => 'decimal:2',

            'consumed_volume_without_upgrade' => 'decimal:2',

            'updated_at' => 'immutable_datetime',
        ];
    }

    public function node(): BelongsTo
    {
        return $this->belongsTo(
            BinaryTreeNode::class,
            'user_id',
            'user_id',
        );
    }
}
