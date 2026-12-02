<?php

namespace App\Listeners;

use App\Events\LessonAssignedEvent;
use App\Repositories\UserAffiliationRepository;

/**
 * Ders ataması yapıldığında hocanın (ve hoca değiştiyse önceki hocanın) o dönemdeki
 * bağlantılarını ders atamalarından yeniden hesaplar.
 */
class SyncLecturerAffiliationsListener
{
    public function handle(LessonAssignedEvent $event): void
    {
        $assignment = $event->assignment;
        (new UserAffiliationRepository())->rebuild(
            array_filter([(int) $assignment->lecturer_id, $event->previousLecturerId]),
            $assignment->semester,
            $assignment->academic_year
        );
    }
}
