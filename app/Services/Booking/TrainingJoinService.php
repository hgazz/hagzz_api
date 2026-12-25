<?php

namespace App\Services\Booking;

use App\Models\Academies;
use App\Models\Favorite;
use App\Models\Invoice;
use App\Models\Join;
use App\Models\Training;
use App\Models\User;
use App\Services\Firebase\NotificationService;
use App\Services\SMSMISR\SmsService;
use Illuminate\Support\Facades\DB;

class TrainingJoinService
{
    public function __construct(private SmsService $smsService)
    {
    }

    public static function price(Training $training): float
    {
        return (float) ($training->price - $training->discount_price);
    }

    /** @param array $payment how the invoice is paid; "amount" when it was charged before */
    public function join(User $user, Training $training, array $payment, ?string $fcmToken): Join
    {
        $price = $payment['amount'] ?? self::price($training);
        $netAmount = $price - (($training->academy->percentage / 100) * $price);

        $join = DB::transaction(function () use ($user, $training, $payment, $price, $netAmount) {
            $invoice = Invoice::create($payment + [
                'user_id' => $user->id,
                'training_id' => $training->id,
                'amount' => $price,
                'net_amount' => $netAmount,
            ]);

            return Join::create([
                'user_id' => $user->id,
                'invoice_id' => $invoice->id,
                'training_id' => $training->id,
                'price' => $price,
                'net_amount' => $netAmount,
            ]);
        });

        // The booking is saved: a message that cannot be sent must not tell a
        // player who has paid that the booking failed. Inside a payment it
        // waits until that is saved too.
        DB::afterCommit(function () use ($join, $training, $user, $fcmToken) {
            rescue(fn () => $this->sendNotifications($join, $fcmToken));
            rescue(fn () => $this->sendNotificationsForSavedTraining($training, $user->id));
        });

        return $join;
    }

    private function sendNotifications(Join $join, ?string $fcmToken): void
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

    private function sendNotificationsForSavedTraining(Training $training, int $userId): void
    {
        $favorites = Favorite::with('user')->where([['training_id' , $training->id], ['user_id', '!=', $userId]])->get();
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
}
