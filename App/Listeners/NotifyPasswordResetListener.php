<?php

namespace App\Listeners;

use App\Events\UserForgotPasswordEvent;
use App\Notifications\PasswordResetNotification;
use App\Services\Notification\NotificationService;

class NotifyPasswordResetListener
{
    public function handle(UserForgotPasswordEvent $event): void
    {
        (new NotificationService())->notify($event->user, new PasswordResetNotification($event->token));
    }
}
