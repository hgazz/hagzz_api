<?php

namespace App\Services\Venue;

use App\Exceptions\VenueBookingException;
use App\Models\User;
use App\Models\VenueBooking;
use App\Models\VenueCustomer;
use App\Models\VenueSpace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class VenueBookingService
{
    public function __construct(private readonly VenueScheduleService $schedule)
    {
    }

    /**
     * Books a space for a player. The price is always worked out here and the
     * booking is recorded as unpaid: it is settled at the venue.
     */
    public function book(User $user, int $spaceId, CarbonImmutable $startsAt, int $durationMinutes, ?string $notes = null): VenueBooking
    {
        return DB::transaction(function () use ($user, $spaceId, $startsAt, $durationMinutes, $notes) {
            // The row lock makes simultaneous requests for one space wait for each other.
            $space = VenueSpace::bookable()->with('venue')->lockForUpdate()->find($spaceId)
                ?? throw new VenueBookingException('space_not_found', 404);
            $endsAt = $startsAt->addMinutes($durationMinutes);
            $now = $this->schedule->now($space);

            if ($startsAt->lessThanOrEqualTo($now)) {
                throw new VenueBookingException('in_the_past');
            }
            if ($startsAt->greaterThan($now->addDays((int) config('venues.max_days_ahead')))) {
                throw new VenueBookingException('too_far_ahead', 400, ['days' => config('venues.max_days_ahead')]);
            }
            if ($durationMinutes < $space->slot_minutes || $durationMinutes % $space->slot_minutes !== 0) {
                throw new VenueBookingException('invalid_duration', 400, ['minutes' => $space->slot_minutes]);
            }
            if (! $this->fitsSchedule($space, $startsAt, $endsAt)) {
                throw new VenueBookingException('outside_hours');
            }
            if ($this->schedule->activeBookings([$space->id], $startsAt, $endsAt)->isNotEmpty()) {
                throw new VenueBookingException('slot_taken', 409);
            }

            // Locking the player keeps the limit true for parallel requests on different spaces.
            User::whereKey($user->id)->lockForUpdate()->first();
            $open = VenueBooking::forUser($user->id)->where('source', VenueBooking::SOURCE_APP)
                ->whereIn('status', ['pending', 'confirmed'])->where('paid_amount', '<=', 0)
                ->where('starts_at', '>', $now)->count();
            if ($open >= (int) config('venues.max_open_bookings')) {
                throw new VenueBookingException('too_many_bookings', 400, ['count' => config('venues.max_open_bookings')]);
            }

            return VenueBooking::create([
                'academy_id' => $space->venue->academy_id,
                'venue_space_id' => $space->id,
                'venue_customer_id' => $this->customerFor($user, $space->venue->academy_id)->id,
                'reference' => 'V-'.now()->format('ymd').'-'.strtoupper(bin2hex(random_bytes(3))),
                'booking_type' => 'individual',
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'status' => 'confirmed',
                'source' => VenueBooking::SOURCE_APP,
                'total_amount' => round($durationMinutes / 60 * (float) $space->hourly_price, 2),
                'paid_amount' => 0,
                'payment_method' => 'cash',
                'notes' => $notes,
            ]);
        });
    }

    public function cancel(User $user, int $bookingId): VenueBooking
    {
        return DB::transaction(function () use ($user, $bookingId) {
            $booking = VenueBooking::forUser($user->id)->with('space.venue')->lockForUpdate()->find($bookingId)
                ?? throw new VenueBookingException('booking_not_found', 404);

            if (! $this->canCancel($booking)) {
                // A paid booking needs a refund, which only the venue can make.
                throw new VenueBookingException((float) $booking->paid_amount > 0 ? 'paid_cannot_cancel' : 'cannot_cancel');
            }
            $booking->update(['status' => 'cancelled']);

            return $booking;
        });
    }

    public function canCancel(VenueBooking $booking): bool
    {
        return in_array($booking->status, ['pending', 'confirmed'], true)
            && (float) $booking->paid_amount <= 0
            && $booking->starts_at->greaterThan($this->schedule->now($booking->space));
    }

    /** The working day may have started the evening before, so both days are tried. */
    private function fitsSchedule(VenueSpace $space, CarbonImmutable $startsAt, CarbonImmutable $endsAt): bool
    {
        foreach ([$startsAt, $startsAt->subDay()] as $day) {
            [$opens, $closes] = $this->schedule->window($space, $day);
            if ($startsAt->greaterThanOrEqualTo($opens) && $endsAt->lessThanOrEqualTo($closes)) {
                return $opens->diffInSeconds($startsAt) % ($space->slot_minutes * 60) === 0;
            }
        }

        return false;
    }

    private function customerFor(User $user, int $academyId): VenueCustomer
    {
        $customer = VenueCustomer::where('academy_id', $academyId)->where('user_id', $user->id)->first()
            // A customer the venue registered by phone keeps the name the venue gave them.
            ?? VenueCustomer::firstOrCreate(['academy_id' => $academyId, 'phone' => $user->phone], ['name' => $user->name]);

        if ((int) $customer->user_id !== (int) $user->id) {
            $customer->update(['user_id' => $user->id]);
        }

        return $customer;
    }
}
