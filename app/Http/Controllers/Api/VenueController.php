<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\VenueSlotResource;
use App\Http\Resources\VenueSpaceResource;
use App\Http\Traits\apiResponse;
use App\Models\VenueSpace;
use App\Services\Venue\VenueScheduleService;
use Carbon\CarbonImmutable;
use App\Support\Market;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/** Courts rented by the hour. Public: a visitor can browse before signing in. */
class VenueController extends Controller
{
    use apiResponse;

    private const PAGE_SIZE = 10;

    public function __construct(private readonly VenueScheduleService $schedule)
    {
    }

    public function index(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'sport_id' => 'nullable|integer',
            'academy_id' => 'nullable|integer',
            'search' => 'nullable|string|max:100',
            'date' => 'nullable|date_format:Y-m-d',
            'page' => 'nullable|integer|min:1',
        ]);
        if ($validator->fails()) {
            return $this->apiResponse(400, trans('api.validation_error'), $validator->errors());
        }

        $query = VenueSpace::bookable()->with(['venue.academy', 'sport'])
            // Visitors have no country, so they see every court.
            ->when(Market::currencyOf(auth('api')->user()?->country_id), fn ($q, $currency) => $q->whereHas('venue', fn ($venue) => $venue->where('currency', $currency)))
            ->when($request->sport_id, fn ($q, $id) => $q->where('sport_id', $id))
            ->when($request->academy_id, fn ($q, $id) => $q->whereHas('venue', fn ($venue) => $venue->where('academy_id', $id)))
            ->when($request->search, function ($q, $search) {
                $term = '%'.addcslashes(mb_strtolower($search), '%_\\').'%';
                $inName = fn ($builder) => $builder->whereRaw('LOWER(JSON_UNQUOTE(name->"$.en")) LIKE ?', [$term])
                    ->orWhereRaw('LOWER(JSON_UNQUOTE(name->"$.ar")) LIKE ?', [$term]);
                $q->where(fn ($group) => $group->where($inName)
                    ->orWhereHas('venue', fn ($venue) => $venue->where(fn ($v) => $v->where($inName)->orWhere('address', 'like', $term))));
            })
            ->orderBy('venue_id')->orderBy('id');

        $spaces = $query->paginate(self::PAGE_SIZE);
        $items = $spaces->getCollection();
        $date = $request->date ? CarbonImmutable::parse($request->date) : ($items->isNotEmpty() ? $this->schedule->now($items->first()) : CarbonImmutable::now());
        $next = $this->schedule->nextAvailable($items, $date);

        return $this->apiResponse(200, trans('api.venues.list'), null, [
            'spaces' => $items->map(function (VenueSpace $space) use ($next) {
                $resource = new VenueSpaceResource($space);
                $resource->nextSlots = $next[$space->id];

                return $resource;
            }),
            'date' => $date->format('Y-m-d'),
            'total' => $spaces->total(),
            'page' => $spaces->currentPage(),
            'pageSize' => $spaces->perPage(),
            'totalPages' => $spaces->lastPage(),
        ]);
    }

    public function show(int $id)
    {
        $space = VenueSpace::bookable()->with(['venue.academy', 'sport'])->find($id);
        if (! $space) {
            return $this->apiResponse(404, trans('api.venues.space_not_found'));
        }

        return $this->apiResponse(200, trans('api.venues.details'), null, ['space' => new VenueSpaceResource($space)]);
    }

    public function slots(int $id, Request $request)
    {
        $validator = Validator::make($request->all(), ['date' => 'required|date_format:Y-m-d']);
        if ($validator->fails()) {
            return $this->apiResponse(400, trans('api.validation_error'), $validator->errors());
        }
        $space = VenueSpace::bookable()->with('venue')->find($id);
        if (! $space) {
            return $this->apiResponse(404, trans('api.venues.space_not_found'));
        }

        return $this->apiResponse(200, trans('api.venues.slots'), null, [
            'date' => $request->date,
            'today' => $this->schedule->now($space)->format('Y-m-d'),
            'max_days_ahead' => (int) config('venues.max_days_ahead'),
            'slots' => VenueSlotResource::collection($this->schedule->slots($space, CarbonImmutable::parse($request->date))),
        ]);
    }
}
