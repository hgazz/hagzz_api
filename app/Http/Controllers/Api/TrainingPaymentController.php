<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Traits\apiResponse;
use App\Models\Join;
use App\Models\Training;
use App\Models\TrainingPayment;
use App\Services\Booking\TrainingJoinService;
use App\Services\Payment\Geidea;
use App\Services\Payment\TrainingPaymentService;
use App\Support\Market;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class TrainingPaymentController extends Controller
{
    use apiResponse;

    public function __construct(private TrainingPaymentService $payments)
    {
    }

    public function store(Request $request, Geidea $geidea)
    {
        $validator = Validator::make($request->all(), ['training_id' => 'required|integer|exists:trainings,id']);
        if ($validator->fails()) {
            return $this->apiResponse(400, trans('api.validation_error'), $validator->errors());
        }

        $user = auth('api')->user();
        $training = Training::findOrFail($request->training_id);
        $currency = Market::trainingCurrency($training);
        $amount = TrainingJoinService::price($training);
        if (Market::paymentMethod($currency) !== Market::GEIDEA || $amount <= 0) {
            return $this->apiResponse(400, trans('api.payment.unavailable'));
        }

        try {
            // A payment made a moment ago may not be known yet: never charge twice.
            TrainingPayment::where(['user_id' => $user->id, 'training_id' => $training->id, 'status' => 'pending'])
                ->where('created_at', '>', now()->subDay())->latest('id')->limit(5)->get()
                ->each(fn ($payment) => $this->payments->confirm($payment));

            if (Join::where(['user_id' => $user->id, 'training_id' => $training->id])->exists()) {
                return $this->apiResponse(400, trans('api.home.join training already exists'));
            }
            if ($training->joins()->count() >= $training->max_players) {
                return $this->apiResponse(400, trans('api.home.join training is full'));
            }

            $payment = TrainingPayment::create(['reference' => (string) Str::uuid(), 'user_id' => $user->id,
                'training_id' => $training->id, 'amount' => $amount, 'currency' => $currency]);
            $url = $geidea->checkoutUrl($payment->reference, $amount, $currency, app()->getLocale(),
                $this->publicUrl('api/geidea/callback'), $this->publicUrl('api/geidea/return'));
        } catch (\Exception $e) {
            Log::error('Geidea payment could not start', ['message' => $e->getMessage()]);

            return $this->apiResponse(502, trans('api.payment.unavailable'));
        }

        return $this->apiResponse(200, null, null, ['reference' => $payment->reference, 'url' => $url]);
    }

    public function confirm(string $reference)
    {
        $payment = TrainingPayment::where(['reference' => $reference, 'user_id' => auth('api')->id()])->first();
        if (! $payment) {
            return $this->apiResponse(404, trans('api.payment.unavailable'));
        }

        try {
            $payment = $this->payments->confirm($payment);
        } catch (\Exception $e) {
            Log::error('Geidea payment could not be checked', ['reference' => $reference, 'message' => $e->getMessage()]);

            return $this->apiResponse(502, trans('api.payment.unchecked'));
        }

        return $this->apiResponse(200, null, null, ['status' => $payment->status]);
    }

    /**
     * Geidea reports a finished payment here, also when the app was closed.
     * The message is only a hint: what it says is always checked with Geidea.
     */
    public function callback(Request $request)
    {
        $reference = $request->input('order.merchantReferenceId') ?? $request->input('merchantReferenceId');
        $payment = is_string($reference) ? TrainingPayment::where('reference', $reference)->first() : null;
        if ($payment) {
            $this->payments->confirm($payment);
        }

        return response()->noContent();
    }

    private function publicUrl(string $path): string
    {
        // Behind the proxy the app sees http, and Geidea only accepts https.
        return preg_replace('/^http:/', 'https:', url($path));
    }
}
