<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** Times are the venue's wall clock, sent without an offset so a phone shows them unchanged. */
class VenueSlotResource extends JsonResource
{
    public const FORMAT = 'Y-m-d\TH:i:s';

    public function toArray(Request $request): array
    {
        return [
            'starts_at' => $this->resource['starts_at']->format(self::FORMAT),
            'ends_at' => $this->resource['ends_at']->format(self::FORMAT),
            'status' => $this->resource['status'],
        ];
    }
}
