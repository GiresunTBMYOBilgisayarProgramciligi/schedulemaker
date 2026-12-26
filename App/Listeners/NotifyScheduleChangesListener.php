<?php

namespace App\Listeners;

use App\Events\ScheduleChangesNotifiedEvent;
use App\Models\User;
use App\Notifications\ScheduleChangedNotification;
use App\Services\Notification\NotificationService;

class NotifyScheduleChangesListener
{
    public function handle(ScheduleChangesNotifiedEvent $event): void
    {
        $lecturer = (new User())->find($event->lecturer_id);
        if ($lecturer) {
            (new NotificationService())->notify($lecturer, new ScheduleChangedNotification($event->changes));
        }
    }
}
