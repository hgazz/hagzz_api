<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\JoinResource;
use App\Http\Traits\apiResponse;
use App\Models\Academies;
use App\Models\Favorite;
use App\Models\Join;
use App\Models\Training;
use App\Models\User;
use App\Models\Invoice;
use App\Services\Booking\BookingService;
use App\Services\Firebase\NotificationService;
use App\Services\Payment\PaymentService;
use App\Support\Market;
use App\Services\SMSMISR\SmsService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class JoinController extends Controller
{
    use apiResponse;

    private BookingService $bookingService;
    protected $smsService;

    /**
     * @param BookingService $bookingService
     * @param SmsService $smsService
     */
    public function __construct(BookingService $bookingService , SmsService $smsService)
    {
        $this->smsService = $smsService;
        $this->bookingService = $bookingService;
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

        $price = $training->price - $training->discount_price;
        $atAcademy = Market::paymentMethod(Market::trainingCurrency($training)) === Market::AT_ACADEMY;
        if (! $atAcademy && $request->payment_status !== 'Paid') {
            return $this->apiResponse(400, trans('api.payment.required'));
        }

        // Settlements pay academies for "online" invoices, so a training paid
        // for at the academy is an "offline" one that is still unpaid.
        $payment = $atAcademy
            ? ['status' => 'pending', 'payment_status' => 'Pending', 'paid_amount' => 0, 'payment_method' => 'cash', 'user_type' => 'offline']
            : ['status' => 'paid', 'payment_status' => 'Paid', 'payment_order_id' => $request->payment_order_id, 'user_type' => 'online'];

        DB::beginTransaction();
        try {
            $netAmount = $price - (($training->academy->percentage / 100) * $price);

            $invoice = Invoice::create([
                'user_id' => auth('api')->id(),
                'training_id' => $request->training_id,
                'order_number' => $atAcademy ? uniqid() : $request->invoice_id,
                'amount' => $price,
                'net_amount' => $netAmount,
            ] + $payment);

            $join = Join::create([
                'user_id' => auth('api')->id(),
                'invoice_id' => $invoice->id,
                'training_id' => $request->training_id,
                'price' => $price,
                'net_amount' => $netAmount
            ]);

            DB::commit();

            // The booking is saved: a message that cannot be sent must not
            // tell a player who has paid that the booking failed.
            rescue(fn () => $this->sendNotifications($join, $request->header('fcm-token')));
            rescue(fn () => $this->sendNotificationsForSavedTraining($training));

            return $this->apiResponse(200, trans('api.home.joined as training successfully'), null, $join);
        } catch (\Exception $e) {
            DB::rollBack();
            return $this->apiResponse(400, trans('api.validation_error'), $e->getMessage());
        }
    }

    private function sendNotifications($join, $fcmToken)
    {
        $details = [
            'training_id' => $join->training_id,
            'longitude' => $join->training->address->longitude,
            'latitude' => $join->training->address->latitude,
            'training_name' => $join->training->getTranslation('name', 'en'),
        ];

        // Notification to academy
        $academyTitle = 'New Booking';
        $academyDescription = $join->user->name . ' booked ' . $join->training->getTranslation('name', 'en') . ' with you. Please check your bookings';
        NotificationService::dbNotification($join->training->academy_id, Academies::class, 2, $academyTitle, $academyDescription, $join->training->academy->image, $details);
        $this->smsService->sendMessage($join->training->academy->phone, "{$academyTitle} - {$academyDescription}");

        // Notifications to user
        $title = 'Booking Confirmed';
        $body = 'Your booking with ' . $join->training->academy->getTranslation('commercial_name', 'en') . ' is confirmed Training - ' . $join->training->getTranslation('name', 'en');
        $data = [
            'title' => $title,
            'body' => $body,
            'image' => $join->training->academy->image,
            'details' => $details,
            'id' => $join->training_id,
            'page' => 'details',
            'longitude' => $join->training->address->longitude,
            'latitude' => $join->training->address->latitude,
            'class_id' => null
        ];
        NotificationService::firebaseNotification($data, $fcmToken);
        NotificationService::dbNotification($join->user_id, User::class, 2, $title, $body, $join->training->academy->image, $details);
        $this->smsService->sendMessage($join->user->phone, "{$title} - {$body}");
    }

    public function payment(Request $request)
    {
        $training = Training::findOrFail($request->training_id);
        // Charging another currency's price in riyals would take many times
        // the amount shown to the player.
        if (Market::paymentMethod(Market::trainingCurrency($training)) !== Market::ONLINE) {
            $message = trans('api.payment.at_academy');

            return $this->apiResponse(400, $message, ['price' => $message]);
        }
        $amount = $training->price - $training->discount_price;
        if($amount == 0)
        {
            return $this->apiResponse(400,'amount invalid' , ['price' => "price can't be zero"]);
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
    public function sendNotificationsForSavedTraining(Training $training): void
    {
        $favorites = Favorite::with('user')->where([['training_id' , $training->id], ['user_id', '!=', auth('api')->id()]])->get();
        $joinsCount = Join::where('training_id', $training->id)->count();
        $slotsAvailable = $training->max_players - $joinsCount;
        $detail = [
            'training_id' => $training->id,
            'longitude' => $training->address->longitude,
            'latitude' => $training->address->latitude,
            'academy_name' => $training->academy->getTranslation('commercial_name', 'en'),
        ];
        $title = "Last Chance!";
        $body = "Only two slots remaining in a training you saved";
        $data = [
            'title' => $title,
            'body' => $body,
            'details' => $detail,
            'id' => $training->id,
            'page' => 'checkout',
            'longitude' => $training->address->longitude,
            'latitude' => $training->address->latitude,
            'class_id' => null
        ];
        if ($favorites->count() > 0 & $slotsAvailable <= 2) {
            foreach ($favorites as $favorite) {
                NotificationService::firebaseNotification($data, $favorite->user->fcm_token);
            }
        }
    }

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
