<?php

namespace App\Listeners;

use App\Events\ScheduleNoteDeletedEvent;
use App\Notifications\NoteDeletedNotification;
use App\Services\Notification\NotificationService;

class NotifyScheduleNoteDeletedListener
{
    public function handle(ScheduleNoteDeletedEvent $event): void
    {
        (new NotificationService())->notify($event->lecturer, new NoteDeletedNotification($event->note, $event->deletedBy));
    }
}
