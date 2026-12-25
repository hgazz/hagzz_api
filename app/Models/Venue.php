<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Translatable\HasTranslations;

/** Managed from the partner panel; the API only reads it. */
class Venue extends Model
{
    use HasTranslations;

    public array $translatable = ['name'];
    protected $casts = ['active' => 'boolean'];
    protected $guarded = [];

    public function academy(): BelongsTo
    {
        return $this->belongsTo(Academies::class, 'academy_id');
    }

    public function spaces(): HasMany
    {
        return $this->hasMany(VenueSpace::class);
    }
}
