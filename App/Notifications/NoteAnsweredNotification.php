<?php

namespace App\Notifications;

use App\Enums\NotificationType;
use App\Mailers\ScheduleNoteMailer;
use App\Models\ScheduleNote;
use App\Models\User;

/**
 * Düzenleyici, hocanın program notunun durumunu güncelledi.
 */
class NoteAnsweredNotification extends Notification
{
    public function __construct(private readonly ScheduleNote $note, private readonly User $editor)
    {
    }

    public function type(): NotificationType
    {
        return NotificationType::NOTE_ANSWERED;
    }

    public function title(): string
    {
        return 'Program notunuz: ' . $this->note->getStatusEnum()->getLabel();
    }

    public function body(): string
    {
        return "{$this->editor->getFullName()}, {$this->note->getContextLabel()} notunuzu yanıtladı.";
    }

    public function url(): string
    {
        return '/admin/profile#notes';
    }

    public function sendMail(User $user): bool
    {
        return (new ScheduleNoteMailer())->sendStatusFeedbackEmail($this->note, $user, $this->editor);
    }
}
