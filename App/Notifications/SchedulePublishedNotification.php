<?php

namespace App\Notifications;

use App\Enums\NotificationType;
use App\Enums\OwnerType;
use App\Mailers\ScheduleMailer;
use App\Models\Schedule;
use App\Models\User;
use App\Services\Export\ExporterFactory;

/**
 * Hocanın kendi programı yayınlandı. E-postasına Excel ve takvim dosyası eklenir.
 */
class SchedulePublishedNotification extends Notification
{
    public function __construct(private readonly Schedule $schedule)
    {
    }

    public function type(): NotificationType
    {
        return NotificationType::SCHEDULE_PUBLISHED;
    }

    public function title(): string
    {
        return $this->schedule->getScheduleTypeName() . ' programınız yayınlandı';
    }

    public function body(): string
    {
        return "{$this->schedule->academic_year} {$this->schedule->semester} dönemi programınızı profil sayfanızda görebilirsiniz.";
    }

    public function url(): string
    {
        return '/admin/profile' . ($this->schedule->type === 'lesson' ? '#schedule' : '#exams');
    }

    public function sendMail(User $user): bool
    {
        // E-postadaki tablo program öğelerini de gösterir
        $schedule = (new Schedule())->get()->where(['id' => $this->schedule->id])->with('items')->first();
        $filters = [
            'type'          => $this->schedule->type ?? 'lesson',
            'owner_type'    => OwnerType::USER->value,
            'owner_id'      => $user->id,
            'semester'      => $this->schedule->semester,
            'academic_year' => $this->schedule->academic_year,
        ];
        $showOptions = [
            'show_code'     => true,
            'show_lecturer' => false,
            'show_program'  => true,
            'show_observer' => false,
        ];
        $excel = ExporterFactory::create($filters, 'excel');
        $ics = ExporterFactory::create($filters, 'ics');

        return (new ScheduleMailer())->queueSchedulePublishedNotification(
            $user,
            $schedule,
            $excel->getRawContent($filters, $showOptions),
            $excel->getFileName($filters),
            $ics->getRawContent($filters, $showOptions),
            $ics->getFileName($filters)
        ) > 0;
    }
}
