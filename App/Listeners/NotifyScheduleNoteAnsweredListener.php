<?php

namespace App\Listeners;

use App\Enums\ScheduleNoteStatus;
use App\Events\ScheduleNoteStatusUpdatedEvent;
use App\Notifications\NoteAnsweredNotification;
use App\Services\Notification\NotificationService;

class NotifyScheduleNoteAnsweredListener
{
    public function handle(ScheduleNoteStatusUpdatedEvent $event): void
    {
        // 'Görüldü' ve 'Beklemede' bir yanıt değildir
        if (in_array($event->note->status, [ScheduleNoteStatus::READ->value, ScheduleNoteStatus::PENDING->value], true)) {
            return;
        }

        (new NotificationService())->notify($event->lecturer, new NoteAnsweredNotification($event->note, $event->editor));
    }
}
