<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\VenueBookingException;
use App\Http\Controllers\Controller;
use App\Http\Resources\VenueBookingResource;
use App\Http\Traits\apiResponse;
use App\Models\VenueBooking;
use App\Services\Venue\VenueBookingService;
use App\Services\Venue\VenueScheduleService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/** A signed-in player's court bookings. */
class VenueBookingController extends Controller
{
    use apiResponse;

    private const RELATIONS = ['space.venue.academy', 'space.sport'];

    public function __construct(private readonly VenueBookingService $bookings)
    {
    }

    public function index(VenueScheduleService $schedule)
    {
        // A booking that is still running stays in the upcoming list until it ends.
        [$upcoming, $past] = VenueBooking::forUser(auth('api')->id())->with(self::RELATIONS)
            ->orderByDesc('starts_at')->limit(100)->get()
            ->partition(fn (VenueBooking $booking) => $booking->ends_at->greaterThan($schedule->now($booking->space))
                && in_array($booking->status, ['pending', 'confirmed', 'checked_in'], true));

        return $this->apiResponse(200, trans('api.venues.my_bookings'), null, [
            'upcoming' => VenueBookingResource::collection($upcoming->sortBy('starts_at')->values()),
            'past' => VenueBookingResource::collection($past->values()),
        ]);
    }

    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'venue_space_id' => 'required|integer',
            'starts_at' => 'required|date_format:Y-m-d\TH:i:s',
            'duration_minutes' => 'required|integer|min:1|max:1440',
            'notes' => 'nullable|string|max:500',
        ]);
        if ($validator->fails()) {
            return $this->apiResponse(400, trans('api.validation_error'), $validator->errors());
        }

        try {
            $booking = $this->bookings->book(auth('api')->user(), (int) $request->venue_space_id,
                CarbonImmutable::parse($request->starts_at), (int) $request->duration_minutes, $request->notes);
        } catch (VenueBookingException $e) {
            return $this->apiResponse($e->httpStatus, $e->getMessage(), ['reason' => $e->reason]);
        }

        return $this->apiResponse(200, trans('api.venues.booked'), null, ['booking' => new VenueBookingResource($booking->load(self::RELATIONS))]);
    }

    public function cancel(int $id)
    {
        try {
            $booking = $this->bookings->cancel(auth('api')->user(), $id);
        } catch (VenueBookingException $e) {
            return $this->apiResponse($e->httpStatus, $e->getMessage(), ['reason' => $e->reason]);
        }

        return $this->apiResponse(200, trans('api.venues.cancelled'), null, ['booking' => new VenueBookingResource($booking->load(self::RELATIONS))]);
    }
}
