<?php

namespace App\Services\Booking;

use App\Models\CanceledBooking;
use App\Models\Join;
use App\Models\User;
use App\Notifications\CancelBookingNotifications;
use App\Services\Firebase\NotificationService;
use App\Services\SMSMISR\SmsService;
use Illuminate\Support\Facades\DB;

class BookingService
{
    protected $smsService;

    public function __construct(SmsService $smsService)
    {
        $this->smsService = $smsService;
    }

    public function cancelBooking($request)
    {
        $join = Join::where(['training_id' => $request->id, 'user_id' => auth('api')->id()])->firstOrFail();

        DB::beginTransaction();
        $join->invoice()->update(['is_canceled' => true]);

        CanceledBooking::create([
            'invoice_id' => $join->invoice_id,
            'user_id' => auth()->id(),
            'reason' => $request->reason
        ]);

        $join->delete();
        DB::commit();

        // Already cancelled: a message that cannot be sent must not undo it.
        rescue(fn () => $this->notifyCancelled($join));
    }

    private function notifyCancelled(Join $join): void
    {
        $details = [
            'training_id' => $join->training_id,
            'longitude' => $join->training->address->longitude,
            'latitude' => $join->training->address->latitude,
            'academy_name' => $join->training->academy->getTranslation('commercial_name', 'en'),
        ];
        $title = "Booking Cancelled";
        $body = "Your booking with {$join->training->academy->getTranslation('commercial_name', 'en')} was Cancelled. Your refund will be processed within 7-14 working days.";
        $this->smsService->sendMessage($join->user->phone, "{$title} - {$body}");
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
        NotificationService::firebaseNotification($data, $join->user->fcm_token);
    }
}
