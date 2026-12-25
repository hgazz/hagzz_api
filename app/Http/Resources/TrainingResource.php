<?php

namespace App\Http\Resources;

use App\Http\Resources\Concerns\ResolvesTranslations;
use App\Support\Market;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TrainingResource extends JsonResource
{
    use ResolvesTranslations;

    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
//        $locale = app()->getLocale(); // Current locale
//        $academy = $this->academy; // Assuming 'academy' is already an object in the loaded Training model
//        $localizedCommercialName = $academy->getTranslation('app_name', $locale) ?? $academy->getTranslation('app_name', 'en');
        $currency = Market::trainingCurrency($this->resource);

        return [
            'id' => $this->id,
            'name' => $this->translated('name'),
            'price' => $this->price,
            'currency' => $currency ?? 'EGP',
            'payment_method' => Market::paymentMethod($currency),
            'description' => $this->translated('description'),
            'max_players' => $this->max_players,
            'level' => $this->level,
            'gender' => $this->gender,
            'age_group' => $this->age_group,
            'active' => $this->active,
            'sport_id' => $this->sport_id,
            'discount_price' => $this->discount_price != 0 ? $this->price - $this->discount_price : 0,
            'classes_count' => $this->resource->getAttribute('classes_count') ?? $this->classes()->count(),
            'joins_count' => $this->resource->getAttribute('joins_count') ?? $this->joins()->count(),
            'is_fav' => $this->is_fav,
            // Older rows have no date range. Keep the legacy mobile client
            // parseable without changing or inventing values in the database.
            'start_date' => $this->start_date ?: now()->toDateString(),
            'end_date' => $this->end_date ?: now()->addMonth()->toDateString(),
            'start_time' => $this->start_time,
            'end_time' => $this->end_time,
            'classes_days' => $this->classes_days,
            'classes_number' => $this->classes_number,
            'address' => new AddressResource($this->whenLoaded('address')),
            'academy' => new PartnerResource($this->whenLoaded('academy')),
            'sport' => new SportResource($this->whenLoaded('sport')),
            'coach' => new CoachResource($this->whenLoaded('coach')),
            'classes' => TClassResource::collection($this->whenLoaded('classes')),
        ];
    }
}
