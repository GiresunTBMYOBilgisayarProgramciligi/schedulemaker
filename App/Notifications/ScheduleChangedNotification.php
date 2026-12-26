<?php

namespace App\Notifications;

use App\Enums\NotificationType;
use App\Mailers\ScheduleMailer;
use App\Models\ScheduleChangeQueue;
use App\Models\User;

/**
 * Hocanın yayınlanmış programında değişiklik yapıldı.
 */
class ScheduleChangedNotification extends Notification
{
    public function __construct(private readonly array $changes)
    {
    }

    public function type(): NotificationType
    {
        return NotificationType::SCHEDULE_CHANGED;
    }

    public function title(): string
    {
        return 'Programınızda değişiklik yapıldı';
    }

    public function body(): string
    {
        return 'Ders/sınav programınızda ' . count($this->changes) . ' değişiklik var. Güncel programınızı kontrol edin.';
    }

    public function url(): string
    {
        $first = $this->changes[0] ?? null;
        $type = $first instanceof ScheduleChangeQueue ? $first->schedule?->type : null;

        return '/admin/profile' . ($type === null || $type === 'lesson' ? '#schedule' : '#exams');
    }

    public function sendMail(User $user): bool
    {
        return (new ScheduleMailer())->sendScheduleChangesNotification($user, $this->changes);
    }
}
