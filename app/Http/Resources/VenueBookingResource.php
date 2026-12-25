<?php

namespace App\Http\Resources;

use App\Services\Venue\VenueBookingService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class VenueBookingResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'reference' => $this->reference,
            'status' => $this->status,
            'starts_at' => $this->starts_at->format(VenueSlotResource::FORMAT),
            'ends_at' => $this->ends_at->format(VenueSlotResource::FORMAT),
            'total_amount' => (float) $this->total_amount,
            'paid_amount' => (float) $this->paid_amount,
            'remaining_amount' => $this->resource->remainingAmount(),
            'can_cancel' => app(VenueBookingService::class)->canCancel($this->resource),
            'space' => new VenueSpaceResource($this->space),
        ];
    }
}
