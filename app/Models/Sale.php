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
