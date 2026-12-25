<?php

namespace App\Http\Resources;

use App\Http\Resources\Concerns\ResolvesTranslations;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class VenueSpaceResource extends JsonResource
{
    use ResolvesTranslations;

    /** @var iterable|null first free slots, when the list asked for them */
    public ?iterable $nextSlots = null;

    public function toArray(Request $request): array
    {
        $venue = $this->venue;

        return [
            'id' => $this->id,
            'name' => $this->translated('name'),
            'description' => $this->translated('description'),
            'space_type' => $this->space_type,
            'capacity' => $this->capacity,
            'slot_minutes' => (int) $this->slot_minutes,
            'hourly_price' => (float) $this->hourly_price,
            'currency' => $venue->currency,
            'opens_at' => substr($this->opens_at, 0, 5),
            'closes_at' => substr($this->closes_at, 0, 5),
            'sport' => $this->sport ? new SportResource($this->sport) : null,
            'venue' => [
                'id' => $venue->id,
                'name' => $venue->name,
                'address' => $venue->address,
                'phone' => $venue->phone,
            ],
            'academy' => [
                'id' => $venue->academy->id,
                'commercial_name' => $venue->academy->commercial_name,
                'logo' => $venue->academy->logo,
            ],
            'next_slots' => $this->when($this->nextSlots !== null, fn () => VenueSlotResource::collection($this->nextSlots)),
        ];
    }
}
