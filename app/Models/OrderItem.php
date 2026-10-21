<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class OrderItem extends Model
{
    use HasFactory;

    protected $guarded = [];

    public $timestamps = false;

    protected function casts(): array
    {
        return ['original_price' => 'decimal:2', 'converted_price' => 'decimal:6', 'line_total' => 'decimal:2', 'pv' => 'decimal:2', 'quantity' => 'integer', 'snapshot' => 'array', 'contents' => 'array'];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    #[Scope]
    protected function referencingImage(Builder $query, string $url): void
    {
        $query->where(function (Builder $images) use ($url): void {
            $images->where('image', $url)->orWhereJsonContains('contents', [['image' => $url]])->orWhereJsonContains('snapshot->gallery', [['src' => $url]]);
        });
    }
}
