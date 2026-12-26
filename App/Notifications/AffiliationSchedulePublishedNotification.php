<?php

namespace App\Notifications;

use App\Enums\NotificationType;
use App\Mailers\ScheduleMailer;
use App\Models\User;

/**
 * Hocanın kadrosunda olduğu birim, bölüm veya programın programı yayınlandı.
 */
class AffiliationSchedulePublishedNotification extends Notification
{
    /**
     * @param string $scope unit | department | program
     */
    public function __construct(
        private readonly string $scope,
        private readonly string $typeLabel,
        private readonly string $semester,
        private readonly string $academicYear,
        private readonly string $unitName,
        private readonly ?string $departmentName,
        private readonly ?string $programName
    ) {
    }

    public function type(): NotificationType
    {
        return NotificationType::SCHEDULE_PUBLISHED;
    }

    public function title(): string
    {
        $scopeLabel = match ($this->scope) {
            'program'    => 'Programınızın',
            'department' => 'Bölümünüzün',
            default      => 'Biriminizin',
        };

        return "$scopeLabel {$this->typeLabel} programı yayınlandı";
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
        return (new ScheduleMailer())->queueAffiliationPublishedNotification(
            $user,
            $this->scope,
            $this->typeLabel,
            $this->semester,
            $this->academicYear,
            $this->unitName,
            $this->departmentName,
            $this->programName
        ) > 0;
    }
}
