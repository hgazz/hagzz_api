<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\JoinResource;
use App\Http\Traits\apiResponse;
use App\Models\Join;
use App\Models\Training;
use App\Services\Booking\BookingService;
use App\Services\Booking\TrainingJoinService;
use App\Services\Payment\PaymentService;
use App\Support\Market;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;

class JoinController extends Controller
{
    use apiResponse;

    public function __construct(private BookingService $bookingService, private TrainingJoinService $joinService)
    {
    }


    public function addJoin(Request $request)
    {
        $validations = Validator::make($request->all(), [
            'training_id' => 'required|exists:trainings,id',
            'payment_status' => 'required|in:Pending,Paid',
            'payment_order_id' => 'required_if:payment_status,Paid'
        ]);

        if ($validations->fails()) {
            return $this->apiResponse(400, trans('api.validation_error'), $validations->errors());
        }

        if (Join::where(['user_id' => auth('api')->id(), 'training_id' => $request->training_id])->exists()) {
            return $this->apiResponse(400, null, trans('api.home.join training already exists'));
        }

        $training = Training::find($request->training_id);
        $count = $training->joins()->count();
        if ($count >= $training->max_players) {
            return $this->apiResponse(400, null, trans('api.home.join training is full'));
        }

        $method = Market::paymentMethod(Market::trainingCurrency($training));
        $atAcademy = $method === Market::AT_ACADEMY;
        // Only the server confirms a Geidea payment, never the app.
        if ($method === Market::GEIDEA || ! $atAcademy && $request->payment_status !== 'Paid') {
            return $this->apiResponse(400, trans($method === Market::GEIDEA ? 'api.payment.update_app' : 'api.payment.required'));
        }

        // Settlements pay academies for "online" invoices, so a training paid
        // for at the academy is an "offline" one that is still unpaid.
        $payment = $atAcademy
            ? ['status' => 'pending', 'payment_status' => 'Pending', 'paid_amount' => 0, 'payment_method' => 'cash', 'user_type' => 'offline']
            : ['status' => 'paid', 'payment_status' => 'Paid', 'payment_order_id' => $request->payment_order_id, 'user_type' => 'online'];

        try {
            $join = $this->joinService->join(auth('api')->user(), $training, $payment + [
                'order_number' => $atAcademy ? uniqid() : $request->invoice_id,
            ], $request->header('fcm-token'));

            return $this->apiResponse(200, trans('api.home.joined as training successfully'), null, $join);
        } catch (\Exception $e) {
            return $this->apiResponse(400, trans('api.validation_error'), $e->getMessage());
        }
    }

    public function payment(Request $request)
    {
        $training = Training::findOrFail($request->training_id);
        // Charging another currency's price in riyals would take many times
        // the amount shown to the player.
        $method = Market::paymentMethod(Market::trainingCurrency($training));
        if ($method !== Market::ONLINE) {
            $message = trans($method === Market::GEIDEA ? 'api.payment.update_app' : 'api.payment.at_academy');

            return $this->apiResponse(400, $message, ['price' => $message]);
        }
        $amount = $training->price - $training->discount_price;
        if($amount == 0)
        {
            return $this->apiResponse(400,'amount invalid' , ['price' => "price can't be zero"]);
        }
        if (! PaymentService::configured()) {
            $message = trans('api.payment.unavailable');

            return $this->apiResponse(400, $message, ['price' => $message]);
        }
        return PaymentService::payment($amount);
    }


    public function join(Request $request)
    {
        $pageSize = 10;
        $page = $request->has('page') ? (int) $request->input('page') : 1;
        $today = Carbon::now()->startOfDay();

        $joins = Join::query()->with([
            'training' => function ($query) {
                $query->select(['id', 'name', 'price', 'classes_days','classes_number', 'start_time', 'end_time', 'max_players', 'level', 'gender', 'age_group', 'address_id', 'academy_id', 'active', 'discount_price', 'sport_id']);
                $query->withCount(['joins', 'classes']);
            },
            'training.academy' => function ($query) {
                    $query->select(['id', 'commercial_name', 'logo']);
                $query->withCount(['follows']);
            },
            'training.address' => function ($query) {
                $query->select(['id', 'address']);
            },
            'training.sport' => function ($query) {
                $query->select(['id', 'name', 'icon']);
            },
        ])->where('user_id', auth('api')->id())->whereHas('training')->latest('id');

        // A training is over once it is closed or its last class has passed.
        $ended = fn ($training) => $training->where(fn ($q) => $q->where('active', false)
            ->orWhere(fn ($q) => $q->whereHas('classes')
                ->whereDoesntHave('classes', fn ($class) => $class->where('date', '>=', $today->toDateString()))));
        $upcomingQuery = (clone $joins)->whereDoesntHave('training', $ended);
        $pastQuery = (clone $joins)->whereHas('training', $ended);

        // Pagination for upcoming trainings
        $upcomingTotal = $upcomingQuery->count();
        $upcomingJoins = $upcomingQuery->skip(($page - 1) * $pageSize)->take($pageSize)->get();

        // Pagination for past trainings
        $pastTotal = $pastQuery->count();
        $pastJoins = $pastQuery->skip(($page - 1) * $pageSize)->take($pageSize)->get();

        $data = [
            'upcoming_joins' => JoinResource::collection($upcomingJoins),
            'past_joins' => JoinResource::collection($pastJoins),
            'total_upcoming' => $upcomingTotal,
            'total_past' => $pastTotal,
            'page' => $page,
            'pageSize' => $pageSize,
            'totalPages_upcoming' => ceil($upcomingTotal / $pageSize),
            'totalPages_past' => ceil($pastTotal / $pageSize),
        ];

        return $this->apiResponse(200, trans('api.home.join by user'), null, $data);
    }

    public function cancelBooking(Request $request)
    {
        $validations = Validator::make($request->all(), [
            'id' => ['required','exists:trainings,id'],
            'reason' => 'required|min:3|max:255',
        ]);

        if ($validations->fails()) {
            return $this->apiResponse(400, trans('api.validation_error'), $validations->errors());
        }

        try {
            $this->bookingService->cancelBooking($request);
            return $this->apiResponse(200, trans('api.home.cancel booking successfully'));
        } catch (\Exception $e) {

            return $this->apiResponse(400, trans('api.error'), $e->getMessage());
        }

    }

    public function callback(Request $request)
    {

    }

    /**
     * @param Training $training
     * @return void
     */
    protected function checkJoinDate(Request $request)
    {
        $join = Join::find($request->id);
        if ($join->created_at->gte(Carbon::now()->subDays(2))) {
            return true; // The join date is within the last 2 days
        } else {
            return false; // The join date is more than 2 days ago
        }
    }
}
