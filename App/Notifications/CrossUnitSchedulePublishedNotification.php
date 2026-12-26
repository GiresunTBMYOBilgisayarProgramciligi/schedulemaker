<?php

namespace App\Notifications;

use App\Enums\NotificationType;
use App\Mailers\ScheduleMailer;
use App\Models\User;

/**
 * Hocanın kadrosunda olmadığı ama ders verdiği birim, bölüm veya programın programı yayınlandı.
 */
class CrossUnitSchedulePublishedNotification extends Notification
{
    /**
     * @param string[] $lessonNames Hocanın bu kapsamda verdiği dersler
     */
    public function __construct(
        private readonly string $unitName,
        private readonly string $typeLabel,
        private readonly string $semester,
        private readonly string $academicYear,
        private readonly ?string $departmentName,
        private readonly ?string $programName,
        private readonly array $lessonNames
    ) {
    }

    public function type(): NotificationType
    {
        return NotificationType::SCHEDULE_PUBLISHED;
    }

    public function title(): string
    {
        return "Ders verdiğiniz bir programın {$this->typeLabel} programı yayınlandı";
    }

    public function body(): string
    {
        return ($this->programName ?? $this->departmentName ?? $this->unitName) . ", {$this->academicYear} {$this->semester} dönemi";
    }

    public function url(): string
    {
        return '/';
    }

    public function sendMail(User $user): bool
    {
        return (new ScheduleMailer())->queueCrossUnitNotification(
            $user,
            $this->unitName,
            $this->typeLabel,
            $this->semester,
            $this->academicYear,
            $this->departmentName,
            $this->programName,
            $this->lessonNames
        ) > 0;
    }
}
