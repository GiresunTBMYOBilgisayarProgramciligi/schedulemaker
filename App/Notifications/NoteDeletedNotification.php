<?php

namespace App\Notifications;

use App\Enums\NotificationType;
use App\Mailers\ScheduleNoteMailer;
use App\Models\ScheduleNote;
use App\Models\User;

/**
 * Hocanın program notu silindi.
 */
class NoteDeletedNotification extends Notification
{
    public function __construct(private readonly ScheduleNote $note, private readonly User $deletedBy)
    {
    }

    public function type(): NotificationType
    {
        return NotificationType::NOTE_ANSWERED;
    }

    public function title(): string
    {
        return 'Program notunuz silindi';
    }

    public function body(): string
    {
        return "{$this->note->getContextLabel()} notunuz {$this->deletedBy->getFullName()} tarafından silindi.";
    }

    public function url(): string
    {
        return '/admin/profile#notes';
    }

    public function sendMail(User $user): bool
    {
        return (new ScheduleNoteMailer())->sendNoteDeletedEmail($this->note, $user, $this->deletedBy);
    }
}
