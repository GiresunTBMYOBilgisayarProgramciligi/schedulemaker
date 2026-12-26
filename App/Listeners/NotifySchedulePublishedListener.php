<?php

namespace App\Listeners;

use App\Enums\OwnerType;
use App\Events\SchedulePublishedEvent;
use App\Models\Schedule;
use App\Models\User;
use App\Notifications\SchedulePublishedNotification;
use App\Services\Notification\NotificationService;

/**
 * Hoca programı yayınlanınca hocaya bildirir (diğer programların bildirimleri: SchedulePublishService).
 */
class NotifySchedulePublishedListener
{
    public function handle(SchedulePublishedEvent $event): void
    {
        /** @var Schedule|null $schedule */
        $schedule = (new Schedule())->get()
            ->where(['id' => $event->scheduleId, 'owner_type' => OwnerType::USER->value])
            ->first();
        /** @var User|null $lecturer */
        $lecturer = $schedule?->owner_id ? (new User())->find($schedule->owner_id) : null;

        if ($lecturer) {
            (new NotificationService())->notify($lecturer, new SchedulePublishedNotification($schedule));
        }
    }
}
