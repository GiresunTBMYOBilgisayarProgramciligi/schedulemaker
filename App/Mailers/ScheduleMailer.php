<?php

namespace App\Mailers;

use App\Core\Mailer;
use App\Core\View;
use function App\Helpers\getSettingValue;
use App\Models\Department;
use App\Models\Lesson;
use App\Models\LessonAssignment;
use App\Models\Program;
use App\Models\Schedule;
use App\Models\Unit;
use App\Models\User;
use App\Services\MailQueueService;
use Exception;

class ScheduleMailer extends Mailer
{
    public function __construct()
    {
        parent::__construct();
    }

    /**
     * @param User $lecturer
     * @param array $changes
     * @return bool
     */
    public function sendScheduleChangesNotification(User $lecturer, array $changes): bool
    {
        try {
            if (empty($lecturer->mail)) {
                return false;
            }

            $this->resetMailerState();
            $this->mailer->addAddress($lecturer->mail, $lecturer->getFullName());
            $this->mailer->Subject = 'Ders/Sınav Programınızda Değişiklik Yapıldı';

            $body = View::renderEmail('schedule_changes', [
                'lecturer' => $lecturer,
                'changes'  => $changes,
                'appUrl'   => $this->getAppUrl()
            ]);

            $this->mailer->Body = $body;
            $this->mailer->AltBody = strip_tags(str_replace(['<br>', '</li>', '</p>'], "\n", $body));

            return $this->send();
        } catch (Exception $e) {
            return false;
        }
    }

    /**
     * @param User $lecturer
     * @param Schedule $schedule
     * @param string $excelContent
     * @param string $excelFileName
     * @param string $icsContent
     * @param string $icsFileName
     * @param array $scopeInfo
     * @return bool
     */
    public function sendSchedulePublishedNotification(
        User $lecturer,
        Schedule $schedule,
        string $excelContent,
        string $excelFileName,
        string $icsContent,
        string $icsFileName,
        array $scopeInfo = []
    ): bool {
        try {
            if (empty($lecturer->mail)) {
                return false;
            }

            $this->resetMailerState();
            $this->mailer->addAddress($lecturer->mail, $lecturer->getFullName());
            $academicYear = htmlspecialchars($schedule->academic_year ?? '');
            $semester     = htmlspecialchars($schedule->semester ?? '');
            $typeLabel    = $schedule->getScheduleTypeName();

            if (empty($scopeInfo)) {
                $scopeInfo = $this->resolveUserScopeInfo($lecturer, $schedule);
            }

            $unitPrefix = !empty($scopeInfo['unitName']) ? "{$scopeInfo['unitName']} " : "";
            $this->mailer->Subject = "{$academicYear} {$semester} Dönemi {$unitPrefix}{$typeLabel} Programınız Yayınlandı";

            // Excel Eki
            if (!empty($excelContent)) {
                $this->mailer->addStringAttachment(
                    $excelContent,
                    $excelFileName,
                    'base64',
                    'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
                );
            }

            // ICS Eki
            if (!empty($icsContent)) {
                $this->mailer->addStringAttachment(
                    $icsContent,
                    $icsFileName,
                    'base64',
                    'text/calendar; charset=utf-8'
                );
            }

            $body = View::renderEmail('schedule_published', [
                'lecturer'       => $lecturer,
                'schedule'       => $schedule,
                'unitName'       => $scopeInfo['unitName'] ?? null,
                'departmentName' => $scopeInfo['departmentName'] ?? null,
                'programName'    => $scopeInfo['programName'] ?? null,
                'appUrl'         => $this->getAppUrl()
            ]);

            $this->mailer->Body = $body;
            $this->mailer->AltBody = strip_tags(str_replace(['<br>', '</li>', '</p>', '</tr>'], "\n", $body));

            return $this->send();
        } catch (Exception $e) {
            return false;
        }
    }

    /**
     * @param User $lecturer
     * @param string $unitName
     * @param string $scheduleType
     * @param string $semester
     * @param string $academicYear
     * @param string|null $departmentName
     * @param string|null $programName
     * @param array $lessonNames
     * @return bool
     */
    public function sendCrossUnitNotification(
        User $lecturer,
        string $unitName,
        string $scheduleType,
        string $semester,
        string $academicYear,
        ?string $departmentName = null,
        ?string $programName = null,
        array $lessonNames = []
    ): bool {
        try {
            if (empty($lecturer->mail)) {
                return false;
            }

            $this->resetMailerState();
            $this->mailer->addAddress($lecturer->mail, $lecturer->getFullName());
            $this->mailer->Subject = "{$academicYear} {$semester} Dönemi {$unitName} {$scheduleType} Yayınlandı";

            // Hocanın asıl kadro/bağlılık adını bul (users tablosu öncelikli)
            $ownAffNames = [];
            if ($lecturer->program_id) {
                $p = (new Program())->find($lecturer->program_id);
                if ($p) $ownAffNames[] = $p->name . " Programı";
            } elseif ($lecturer->department_id) {
                $d = (new Department())->find($lecturer->department_id);
                if ($d) $ownAffNames[] = $d->name . " Bölümü";
            } elseif ($lecturer->unit_id) {
                $u = (new Unit())->find($lecturer->unit_id);
                if ($u) $ownAffNames[] = $u->name;
            }
            $ownAffiliationName = !empty($ownAffNames) ? implode(', ', array_unique($ownAffNames)) : null;

            $body = View::renderEmail('schedule_cross_unit_published', [
                'lecturer'           => $lecturer,
                'unitName'           => $unitName,
                'scheduleType'       => $scheduleType,
                'semester'           => $semester,
                'academicYear'       => $academicYear,
                'departmentName'     => $departmentName,
                'programName'        => $programName,
                'lessonNames'        => $lessonNames,
                'ownAffiliationName' => $ownAffiliationName,
                'appUrl'             => $this->getAppUrl()
            ]);

            $this->mailer->Body = $body;
            $this->mailer->AltBody = strip_tags(str_replace(['<br>', '</li>', '</p>'], "\n", $body));

            return $this->send();
        } catch (Exception $e) {
            return false;
        }
    }

    /**
     * @param User $lecturer
     * @param Schedule $schedule
     * @param string $excelContent
     * @param string $excelFileName
     * @param string $icsContent
     * @param string $icsFileName
     * @param array $scopeInfo
     * @return int Eklenen kuyruk ID'si veya 0
     */
    public function queueSchedulePublishedNotification(
        User $lecturer,
        Schedule $schedule,
        string $excelContent,
        string $excelFileName,
        string $icsContent,
        string $icsFileName,
        array $scopeInfo = []
    ): int {
        try {
            if (empty($lecturer->mail)) {
                return 0;
            }

            $academicYear = htmlspecialchars($schedule->academic_year ?? '');
            $semester     = htmlspecialchars($schedule->semester ?? '');
            $typeLabel    = $schedule->getScheduleTypeName();

            if (empty($scopeInfo)) {
                $scopeInfo = $this->resolveUserScopeInfo($lecturer, $schedule);
            }

            $unitPrefix = !empty($scopeInfo['unitName']) ? "{$scopeInfo['unitName']} " : "";
            $subject    = "{$academicYear} {$semester} Dönemi {$unitPrefix}{$typeLabel} Programınız Yayınlandı";

            $attachments = [];
            if (!empty($excelContent)) {
                $attachments[] = [
                    'name'     => $excelFileName,
                    'content'  => base64_encode($excelContent),
                    'encoding' => 'base64',
                    'type'     => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
                ];
            }

            if (!empty($icsContent)) {
                $attachments[] = [
                    'name'     => $icsFileName,
                    'content'  => base64_encode($icsContent),
                    'encoding' => 'base64',
                    'type'     => 'text/calendar; charset=utf-8'
                ];
            }

            $body = View::renderEmail('schedule_published', [
                'lecturer'       => $lecturer,
                'schedule'       => $schedule,
                'unitName'       => $scopeInfo['unitName'] ?? null,
                'departmentName' => $scopeInfo['departmentName'] ?? null,
                'programName'    => $scopeInfo['programName'] ?? null,
                'appUrl'         => $this->getAppUrl()
            ]);

            return $this->enqueueForLecturer($lecturer, $subject, $body, $attachments);
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /**
     * @param User $lecturer
     * @param string $unitName
     * @param string $scheduleType
     * @param string $semester
     * @param string $academicYear
     * @param string|null $departmentName
     * @param string|null $programName
     * @param array $lessonNames
     * @return int Eklenen kuyruk ID'si veya 0
     */
    public function queueCrossUnitNotification(
        User $lecturer,
        string $unitName,
        string $scheduleType,
        string $semester,
        string $academicYear,
        ?string $departmentName = null,
        ?string $programName = null,
        array $lessonNames = []
    ): int {
        try {
            if (empty($lecturer->mail)) {
                return 0;
            }

            $subject = "{$academicYear} {$semester} Dönemi {$unitName} {$scheduleType} Yayınlandı";

            $ownAffNames = [];
            if ($lecturer->program_id) {
                $p = (new Program())->find($lecturer->program_id);
                if ($p) $ownAffNames[] = $p->name . " Programı";
            } elseif ($lecturer->department_id) {
                $d = (new Department())->find($lecturer->department_id);
                if ($d) $ownAffNames[] = $d->name . " Bölümü";
            } elseif ($lecturer->unit_id) {
                $u = (new Unit())->find($lecturer->unit_id);
                if ($u) $ownAffNames[] = $u->name;
            }
            $ownAffiliationName = !empty($ownAffNames) ? implode(', ', array_unique($ownAffNames)) : null;

            $body = View::renderEmail('schedule_cross_unit_published', [
                'lecturer'           => $lecturer,
                'unitName'           => $unitName,
                'scheduleType'       => $scheduleType,
                'semester'           => $semester,
                'academicYear'       => $academicYear,
                'departmentName'     => $departmentName,
                'programName'        => $programName,
                'lessonNames'        => $lessonNames,
                'ownAffiliationName' => $ownAffiliationName,
                'appUrl'             => $this->getAppUrl()
            ]);

            return $this->enqueueForLecturer($lecturer, $subject, $body);
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /**
     * Kadrolu olunan birim/bölüm/program programı yayınlandığında hocaya ek içermeyen bilgilendirme e-postası kuyruğa ekler.
     *
     * @param string $scope Yayınlama kapsamı: unit | department | program
     * @return int Kuyruk kaydı ID'si (gönderilemezse 0)
     */
    public function queueAffiliationPublishedNotification(
        User $lecturer,
        string $scope,
        string $scheduleType,
        string $semester,
        string $academicYear,
        string $unitName,
        ?string $departmentName = null,
        ?string $programName = null
    ): int {
        try {
            if (empty($lecturer->mail)) {
                return 0;
            }

            [$scopeLabel, $scopeName] = match ($scope) {
                'program'    => ['Programınızın', (string)$programName],
                'department' => ['Bölümünüzün', (string)$departmentName],
                default      => ['Biriminizin', $unitName],
            };

            $subject = "{$academicYear} {$semester} Dönemi {$scopeName} {$scheduleType} Programı Yayınlandı";

            $body = View::renderEmail('schedule_affiliation_published', [
                'lecturer'       => $lecturer,
                'scopeLabel'     => $scopeLabel,
                'scopeName'      => $scopeName,
                'scheduleType'   => $scheduleType,
                'semester'       => $semester,
                'academicYear'   => $academicYear,
                'unitName'       => $unitName,
                'departmentName' => $departmentName,
                'programName'    => $programName,
                'appUrl'         => $this->getAppUrl()
            ]);

            return $this->enqueueForLecturer($lecturer, $subject, $body);
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /**
     * E-postayı hocaya gönderilmek üzere kuyruğa ekler (test ortamında gönderilen e-posta olarak da kaydeder).
     *
     * @return int Kuyruk kaydı ID'si
     */
    private function enqueueForLecturer(User $lecturer, string $subject, string $body, array $attachments = []): int
    {
        $altBody = strip_tags(str_replace(['<br>', '</li>', '</p>', '</tr>'], "\n", $body));

        self::recordSentMailInFake(
            toAddresses: [[$lecturer->mail, $lecturer->getFullName()]],
            subject: $subject,
            body: $body,
            altBody: $altBody,
            attachments: $attachments,
            mailerClass: static::class
        );

        return (new MailQueueService())->enqueue(
            toEmail: $lecturer->mail,
            toName: $lecturer->getFullName(),
            subject: $subject,
            body: $body,
            altBody: $altBody,
            attachments: $attachments
        );
    }

    /**
     * Hoca ve program verisinden Birim, Bölüm ve Program isimlerini çözümler
     */
    public function resolveUserScopeInfo(User $lecturer, Schedule $schedule): array
    {
        $units = [];
        $departments = [];
        $programs = [];

        // 1. Bu dönem hocanın DERS VERDİĞİ programları tespit et (Öncelikli)
        $assignments = (new LessonAssignment())->get()->where([
            'lecturer_id'   => $lecturer->id,
            'semester'      => $schedule->semester,
            'academic_year' => $schedule->academic_year
        ])->all();

        if (!empty($assignments)) {
            $lessonIds = array_unique(array_filter(array_map(fn($a) => $a->lesson_id, $assignments)));
            if (!empty($lessonIds)) {
                $lessons = (new Lesson())->get()->where(['id' => ['in' => $lessonIds]])->all();
                foreach ($lessons as $lesson) {
                    if ($lesson->program_id && !isset($programs[$lesson->program_id])) {
                        $prog = (new Program())->find($lesson->program_id);
                        if ($prog) {
                            $programs[$prog->id] = $prog->name;
                            if ($prog->department_id && !isset($departments[$prog->department_id])) {
                                $dept = (new Department())->find($prog->department_id);
                                if ($dept) {
                                    $departments[$dept->id] = $dept->name;
                                    if ($dept->unit_id && !isset($units[$dept->unit_id])) {
                                        $u = (new Unit())->find($dept->unit_id);
                                        if ($u) $units[$u->id] = $u->name;
                                    }
                                }
                            }
                        }
                    }
                }
            }
        }

        // 2. Eğer bu dönem hocaya atanmış aktif ders yoksa asıl kadro bilgilerini kullan
        if (empty($programs) && $lecturer->program_id) {
            $p = (new Program())->find($lecturer->program_id);
            if ($p) $programs[$p->id] = $p->name;
        }
        if (empty($departments) && $lecturer->department_id) {
            $d = (new Department())->find($lecturer->department_id);
            if ($d) $departments[$d->id] = $d->name;
        }
        if (empty($units) && $lecturer->unit_id) {
            $u = (new Unit())->find($lecturer->unit_id);
            if ($u) $units[$u->id] = $u->name;
        }

        return [
            'unitName'       => !empty($units) ? implode(', ', array_unique($units)) : null,
            'departmentName' => !empty($departments) ? implode(', ', array_unique($departments)) : null,
            'programName'    => !empty($programs) ? implode(', ', array_unique($programs)) : null,
        ];
    }

    private function getAppUrl(): string
    {
        // Host başlığı zehirlenmesine karşı önce yapılandırılmış URL kullanılır (ayarlar > genel > app_url);
        // tanımlı değilse isteğin host başlığına düşülür.
        $configured = trim((string) getSettingValue('app_url', 'general', ''));
        if ($configured !== '') {
            return rtrim($configured, '/');
        }

        $protocol = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? "https" : "http";
        $domain = $_SERVER['HTTP_HOST'] ?? 'localhost';
        return $protocol . "://" . $domain;
    }
}
