<?php

namespace App\Services\Venue;

use App\Models\VenueBooking;
use App\Models\VenueSpace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Works out which slots of a space are free.
 *
 * Bookings are stored as the venue's wall-clock time (this is what the partner
 * panel writes), so every value here is a wall-clock value in one fixed zone.
 * Only "now" has to be converted, using the time zone of the venue.
 */
class VenueScheduleService
{
    public function now(VenueSpace $space): CarbonImmutable
    {
        $local = CarbonImmutable::now($space->venue->timezone ?: 'Africa/Cairo');

        return CarbonImmutable::parse($local->format('Y-m-d H:i:s'));
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} opening and closing of the working day that starts on $date */
    public function window(VenueSpace $space, CarbonImmutable $date): array
    {
        $day = $date->format('Y-m-d');
        $opens = CarbonImmutable::parse("{$day} {$space->opens_at}");
        $closes = CarbonImmutable::parse("{$day} {$space->closes_at}");

        // Closing at or before opening means the space works past midnight.
        return [$opens, $closes->lessThanOrEqualTo($opens) ? $closes->addDay() : $closes];
    }

    /** @return Collection<int, array{starts_at: CarbonImmutable, ends_at: CarbonImmutable, status: string}> */
    public function slots(VenueSpace $space, CarbonImmutable $date, ?Collection $bookings = null): Collection
    {
        [$opens, $closes] = $this->window($space, $date);
        $bookings ??= $this->activeBookings([$space->id], $opens, $closes);
        $now = $this->now($space);
        $slots = collect();

        for ($start = $opens; ($end = $start->addMinutes($space->slot_minutes))->lessThanOrEqualTo($closes); $start = $end) {
            $busy = $bookings->contains(fn (VenueBooking $booking) => $booking->starts_at < $end && $booking->ends_at > $start);
            $slots->push([
                'starts_at' => $start,
                'ends_at' => $end,
                'status' => $start->lessThanOrEqualTo($now) ? 'past' : ($busy ? 'booked' : 'available'),
            ]);
        }

        return $slots;
    }

    /**
     * First free slots of each space on a date, with one query for all of them.
     *
     * @param  Collection<int, VenueSpace>  $spaces
     * @return array<int, Collection> keyed by space id
     */
    public function nextAvailable(Collection $spaces, CarbonImmutable $date, int $limit = 4): array
    {
        $bookings = $this->activeBookings($spaces->pluck('id')->all(), $date->startOfDay(), $date->addDays(2)->startOfDay())
            ->groupBy('venue_space_id');

        return $spaces->mapWithKeys(fn (VenueSpace $space) => [
            $space->id => $this->slots($space, $date, $bookings->get($space->id, collect()))
                ->where('status', 'available')->take($limit)->values(),
        ])->all();
    }

    public function activeBookings(array $spaceIds, CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        return VenueBooking::whereIn('venue_space_id', $spaceIds)
            ->where('status', '!=', 'cancelled')
            ->where('starts_at', '<', $to)
            ->where('ends_at', '>', $from)
            ->get(['id', 'venue_space_id', 'starts_at', 'ends_at']);
    }
}
