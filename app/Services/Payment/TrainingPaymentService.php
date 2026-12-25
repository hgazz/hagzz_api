<?php

namespace App\Services\Payment;

use App\Models\Join;
use App\Models\TrainingPayment;
use App\Services\Booking\TrainingJoinService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class TrainingPaymentService
{
    public function __construct(private Geidea $geidea, private TrainingJoinService $joins)
    {
    }

    /** Books the training if Geidea says it is paid. Safe to call repeatedly. */
    public function confirm(TrainingPayment $payment): TrainingPayment
    {
        if ($payment->status !== 'pending') {
            return $payment;
        }
        $order = $this->geidea->paidOrder($payment->reference, (float) $payment->amount, $payment->currency);
        if (! $order) {
            return $payment;
        }

        return DB::transaction(function () use ($payment, $order) {
            // The app and Geidea's callback can arrive at the same moment.
            $payment = TrainingPayment::whereKey($payment->id)->lockForUpdate()->first();
            if ($payment->status !== 'pending') {
                return $payment;
            }

            $user = $payment->user;
            $training = $payment->training;
            if (! $user || ! $training || Join::where(['user_id' => $payment->user_id, 'training_id' => $payment->training_id])->exists()) {
                Log::critical('Geidea payment has to be refunded: the player cannot be booked', ['reference' => $payment->reference, 'order_id' => $order['orderId']]);
                $payment->update(['status' => 'refund_due', 'order_id' => $order['orderId']]);

                return $payment;
            }

            // Booked even if the last seat went while the player was paying.
            $join = $this->joins->join($user, $training, [
                'status' => 'paid', 'payment_status' => 'Paid', 'user_type' => 'online',
                'amount' => (float) $payment->amount,
                'order_number' => $payment->reference, 'payment_order_id' => $order['orderId'],
            ], $user->fcm_token);
            $payment->update(['status' => 'paid', 'order_id' => $order['orderId'], 'invoice_id' => $join->invoice_id]);

            return $payment;
        });
    }
}
