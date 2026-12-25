<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Translatable\HasTranslations;

/** A court, pitch or room rented by the hour. Managed from the partner panel. */
class VenueSpace extends Model
{
    use HasTranslations;

    public array $translatable = ['name', 'description'];
    protected $casts = ['active' => 'boolean', 'hourly_price' => 'decimal:2'];
    protected $guarded = [];

    public function venue(): BelongsTo
    {
        return $this->belongsTo(Venue::class);
    }

    public function sport(): BelongsTo
    {
        return $this->belongsTo(Sport::class);
    }

    public function bookings(): HasMany
    {
        return $this->hasMany(VenueBooking::class);
    }

    /** Spaces a player may see and book. */
    public function scopeBookable(Builder $query): Builder
    {
        return $query->where('active', true)
            ->where('slot_minutes', '>', 0)
            ->whereHas('venue', fn (Builder $venue) => $venue->where('active', true)
                ->whereHas('academy', fn (Builder $academy) => $academy->where('status', '!=', 'inactive')));
    }
}
