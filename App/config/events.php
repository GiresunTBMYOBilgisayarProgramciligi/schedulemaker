<?php

use App\Core\EventDispatcher;
use App\Events\UserForgotPasswordEvent;
use App\Listeners\NotifyPasswordResetListener;
use App\Events\ScheduleNoteSavedEvent;
use App\Listeners\NotifyScheduleNoteSavedListener;
use App\Events\ScheduleNoteStatusUpdatedEvent;
use App\Listeners\NotifyScheduleNoteAnsweredListener;
use App\Events\ChairpersonChangedEvent;
use App\Listeners\SyncChairpersonRoleListener;
use App\Events\ScheduleChangesNotifiedEvent;
use App\Listeners\NotifyScheduleChangesListener;
use App\Events\SchedulePublishedEvent;
use App\Listeners\NotifySchedulePublishedListener;
use App\Events\LessonAssignedEvent;
use App\Listeners\SyncLecturerAffiliationsListener;

use App\Events\ScheduleNoteDeletedEvent;
use App\Listeners\NotifyScheduleNoteDeletedListener;

$dispatcher = EventDispatcher::getInstance();

// Tüm olay (event) ve dinleyici (listener) kayıtlarını buraya ekleyebilirsiniz.

$dispatcher->listen(
    UserForgotPasswordEvent::class,
    NotifyPasswordResetListener::class
);

$dispatcher->listen(
    ScheduleNoteSavedEvent::class,
    NotifyScheduleNoteSavedListener::class
);

$dispatcher->listen(
    ScheduleNoteStatusUpdatedEvent::class,
    NotifyScheduleNoteAnsweredListener::class
);

$dispatcher->listen(
    ScheduleNoteDeletedEvent::class,
    NotifyScheduleNoteDeletedListener::class
);

$dispatcher->listen(
    ChairpersonChangedEvent::class,
    SyncChairpersonRoleListener::class
);

$dispatcher->listen(
    ScheduleChangesNotifiedEvent::class,
    NotifyScheduleChangesListener::class
);

$dispatcher->listen(
    SchedulePublishedEvent::class,
    NotifySchedulePublishedListener::class
);

$dispatcher->listen(
    LessonAssignedEvent::class,
    SyncLecturerAffiliationsListener::class
);

