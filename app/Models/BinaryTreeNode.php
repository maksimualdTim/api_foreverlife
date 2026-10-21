<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class BinaryTreeNode extends Model
{
    protected $primaryKey = 'user_id';

    public $incrementing = false;

    protected $keyType = 'int';

    protected $fillable = [
        'user_id',
        'parent_user_id',
        'position',
        'placed_at',
    ];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'parent_user_id' => 'integer',
            'placed_at' => 'immutable_datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(
            User::class,
            'user_id',
        );
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(
            BinaryTreeNode::class,
            'parent_user_id',
            'user_id',
        );
    }

    public function children(): HasMany
    {
        return $this->hasMany(
            BinaryTreeNode::class,
            'parent_user_id',
            'user_id',
        );
    }

    public function leftChild(): HasOne
    {
        return $this
            ->hasOne(
                BinaryTreeNode::class,
                'parent_user_id',
                'user_id',
            )
            ->where('position', 'left');
    }

    public function rightChild(): HasOne
    {
        return $this
            ->hasOne(
                BinaryTreeNode::class,
                'parent_user_id',
                'user_id',
            )
            ->where('position', 'right');
    }

    public function volume(): HasOne
    {
        return $this->hasOne(
            BinaryTreeVolume::class,
            'user_id',
            'user_id',
        );
    }
}
