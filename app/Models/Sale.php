<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Sale extends Model
{
    protected $guarded = ['id'];

    public function items(){
        return $this->hasMany(SaleItem::class);
    }

    public function user(){
        return $this->belongsTo(User::class);
    }

    public function calculateTotal(): float|int
    {
        return $this->items->reduce(function ($carry, $item) {
            $subtotal = ($item->price - ($item->discount ?? 0)) * $item->qty;
            return $carry + ($item->type === 'Sell' ? $subtotal : -$subtotal);
        }, 0) - ($this->discount ?? 0);
    }

    public static function nextQueueNumber(string $date, ?int $excludeSaleId = null): int
    {
        $maxQueue = static::where('date', $date)
            ->when($excludeSaleId, fn ($q) => $q->where('id', '!=', $excludeSaleId))
            ->pluck('queue_number')
            ->map(fn ($n) => (int) $n)
            ->max();

        return ($maxQueue ?? 0) + 1;
    }
}
