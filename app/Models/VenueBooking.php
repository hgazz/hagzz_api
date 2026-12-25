<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class VenueBooking extends Model
{
    public const SOURCE_APP = 'app';

    protected $fillable = [
        'academy_id', 'venue_space_id', 'venue_customer_id', 'reference', 'booking_type', 'title',
        'starts_at', 'ends_at', 'status', 'source', 'total_amount', 'paid_amount', 'payment_method', 'notes',
    ];

    protected $casts = [
        'starts_at' => 'datetime',
        'ends_at' => 'datetime',
        'total_amount' => 'decimal:2',
        'paid_amount' => 'decimal:2',
        'discount_amount' => 'decimal:2',
    ];

    public function space(): BelongsTo
    {
        return $this->belongsTo(VenueSpace::class, 'venue_space_id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(VenueCustomer::class, 'venue_customer_id');
    }

    public function scopeForUser(Builder $query, int $userId): Builder
    {
        return $query->whereHas('customer', fn (Builder $customer) => $customer->where('user_id', $userId));
    }

    public function remainingAmount(): float
    {
        return max(0, round((float) $this->total_amount - (float) $this->paid_amount - (float) $this->discount_amount, 2));
    }
}
