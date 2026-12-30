<?php

namespace App\Services\Assistant\Tools;

use App\Core\Gate;
use App\Enums\ExamType;
use App\Enums\OwnerType;
use App\Enums\PermissionType;
use App\Exceptions\ValidationException;
use App\Helpers\TimeHelper;
use App\Models\Schedule;
use App\Models\User;
use App\Repositories\UserRepository;
use App\Services\Schedule\AvailabilityService;
use App\Services\Schedule\ObserverRanking;
use App\Services\Schedule\TimelineManager;
use function App\Helpers\getSettingValue;

/**
 * Ders ve sınav programındaki kayıtlar ile boş zaman sorguları.
 */
class ScheduleTools extends AssistantToolSet
{
    /** Boş hoca sorgusunda döndürülen en uygun aday sayısı */
    private const MAX_CANDIDATES = 15;

    /** @var array<int, bool> */
    private array $visibleSchedules = [];

    public function tools(): array
    {
        $filters = [
            'lecturer_id' => $this->idParam('Dersi veren hoca'),
            'program_id' => $this->idParam('Program'),
            'department_id' => $this->idParam('Dersin bölümü'),
            'lesson_id' => $this->idParam('Ders'),
            'classroom_id' => $this->idParam('Derslik'),
        ] + $this->semesterNoParam();
        $observer = ['observer_id' => $this->idParam('Gözetmen')];

        return [
            'sinavlari_listele' => $this->tool('Kayıtlı sınavları gün, saat, ders, hoca, salon ve gözetmenleriyle listeler. lecturer_id dersi veren hocayı, '
                . 'observer_id gözetmeni süzer; ikisi ayrı şeylerdir. Boş liste, bu filtrelerle kayıtlı sınav olmadığı anlamına gelir.',
                $this->examTypeParam() + $this->weekParam() + $this->dayParam() + $filters + $observer + $this->termParams(), ['exam_type'], $this->listExams(...)),
            'ders_programini_listele' => $this->tool('Haftalık ders programına yerleştirilmiş dersleri gün, saat, hoca ve derslikleriyle listeler. Sınavları ve yerleştirilmemiş dersleri içermez.',
                $this->dayParam() + $filters + $this->termParams(), [], $this->listLessons(...)),
            'kayit_sayilarini_ozetle' => $this->tool('Ders veya sınav programındaki kayıtları gruplayıp sayar. "Kaç sınav var", "en yoğun gün hangisi" gibi sayı sorularında listeyi kendin sayma, bunu kullan. '
                . 'Aynı anda aynı salondaki birleşik dersler tek kayıt sayılır.', [
                'group_by' => ['type' => 'string', 'enum' => ['day', 'hour', 'program', 'lecturer', 'classroom'], 'description' => 'Neye göre sayılacağı'],
            ] + $this->scheduleTypeParam() + $this->weekParam() + $this->dayParam() + $filters + $this->termParams(), ['schedule_type', 'group_by'], $this->countItems(...)),
            'bos_olanlari_bul' => $this->tool('Verilen gün ve saat aralığında boş olan derslikleri veya hocaları listeler. '
                . 'Gözetmen önerirken veya bir hocanın yerine başkasını ararken de bunu kullan. Hocalar en uygundan başlayarak sıralı gelir. '
                . 'Kullanıcı bir bölümü veya hocayı istemediğinde listeden kendin eleme; ilgili süzgeçle yeniden sorgula.', [
                'kind' => ['type' => 'string', 'enum' => ['classroom', 'lecturer']],
                'start' => ['type' => 'string', 'description' => 'Başlangıç saati, SS:DD'],
                'end' => ['type' => 'string', 'description' => 'Bitiş saati, SS:DD'],
                'replaced_lecturer_id' => $this->idParam('Yerine başkası aranan hoca; yalnızca onun birimindeki hocalar getirilir'),
                'department_ids' => $this->idsParam('Yalnızca bu bölümlerin hocaları'),
                'exclude_department_ids' => $this->idsParam('Bu bölümlerin hocaları getirilmez'),
                'exclude_lecturer_ids' => $this->idsParam('Bu hocalar getirilmez'),
            ] + $this->scheduleTypeParam() + $this->weekParam() + $this->dayParam() + $this->termParams(), ['kind', 'schedule_type', 'day', 'start', 'end'], $this->findFree(...)),
            'ortak_bos_saatleri_bul' => $this->tool('Verilen hocaların, dersliklerin ve sınıfın (program + yarıyıl) hepsinin aynı anda boş olduğu gün ve saatleri bulur. '
                . 'Bir dersi veya sınavı nereye taşıyabileceğini ararken kullan. En az bir hoca, derslik veya sınıf verilmelidir.', [
                'lecturer_ids' => $this->idsParam('Hocalar'),
                'classroom_ids' => $this->idsParam('Derslikler'),
                'program_id' => $this->idParam('Sınıfın programı; semester_no ile birlikte'),
                'min_minutes' => ['type' => 'integer', 'description' => 'En az kaç dakikalık kesintisiz boşluk aranıyor. Ders saati 50 dakikadır; iki ders saati aralarla 110 dakikadır.'],
            ] + $this->semesterNoParam() + $this->scheduleTypeParam() + $this->weekParam() + $this->dayParam() + $this->termParams(), ['schedule_type'], $this->commonFreeTime(...)),
        ];
    }

    private function countItems(array $input): array
    {
        $type = $this->scheduleType($input);
        $examType = ExamType::tryFrom($type);
        [$year, $semester] = $this->term($input);
        $groupBy = $this->option($input, 'group_by', ['day', 'hour', 'program', 'lecturer', 'classroom']);
        $week = $examType !== null ? $this->optionalInt($input, 'week', 1, self::MAX_WEEKS) : null;
        $entries = $this->merge($this->visibleItems($examType, $input, $week), $examType, $semester, $year);

        $counts = [];
        foreach ($entries as $entry) {
            $keys = match ($groupBy) {
                'day' => [implode(' ', array_filter([isset($entry['hafta']) ? $entry['hafta'] . '. hafta' : null, $entry['gun'], $entry['tarih'] ?? null]))],
                'hour' => [$entry['saat']],
                'program' => array_column($entry['dersler'], 'program'),
                'lecturer' => array_column($entry['dersler'], 'hoca'),
                'classroom' => $examType !== null ? array_column($entry['salonlar'] ?? [], 'salon') : array_filter([$entry['derslik'] ?? null]),
            };
            foreach (array_unique($keys) as $key) {
                $counts[$key] = ($counts[$key] ?? 0) + 1;
            }
        }
        if ($groupBy === 'hour') {
            ksort($counts);
        } elseif ($groupBy !== 'day') {
            arsort($counts);
        }

        return ['donem' => "$year $semester", 'toplam_kayit' => count($entries), 'sayilar' => array_slice($counts, 0, self::MAX_ROWS)];
    }

    private function commonFreeTime(array $input): array
    {
        [$year, $semester] = $this->term($input);
        $type = $this->scheduleType($input);
        $weekIndex = $this->weekIndex($input, $type);
        $programId = $this->id($input, 'program_id');
        $semesterNo = $this->optionalInt($input, 'semester_no', 1, 12);
        if (($programId === null) !== ($semesterNo === null)) {
            throw new ValidationException('Sınıf için program_id ve semester_no birlikte verilmelidir');
        }

        $owners = [];
        foreach ($this->idList($input, 'lecturer_ids') as $lecturerId) {
            $this->managedLecturer($lecturerId, $semester, $year);
            $owners[] = [OwnerType::USER->value, $lecturerId, null];
        }
        foreach ($this->idList($input, 'classroom_ids') as $classroomId) {
            $owners[] = [OwnerType::CLASSROOM->value, $classroomId, null];
        }
        if ($programId !== null) {
            $owners[] = [OwnerType::PROGRAM->value, $programId, $semesterNo];
        }
        if ($owners === []) {
            throw new ValidationException('En az bir hoca, derslik veya sınıf (program_id + semester_no) verilmelidir');
        }

        $busy = [];
        foreach ($owners as [$ownerType, $ownerId, $ownerSemesterNo]) {
            foreach ($this->repository->busyIntervals($ownerType, $ownerId, $ownerSemesterNo, $type, $semester, $year, $weekIndex) as $row) {
                $busy[(int) $row['day_index']][] = [substr($row['start_time'], 0, 5), substr($row['end_time'], 0, 5)];
            }
        }

        $minutes = $this->optionalInt($input, 'min_minutes', 10, 600) ?? 0;
        $group = $type === 'lesson' ? 'lesson' : 'exam';
        $days = isset($input['day']) ? [$this->day($input)] : range(0, min(6, (int) getSettingValue('maxDayIndex', $group, 4)));
        if ($weekIndex === 0 && $type !== 'lesson' && $this->examStartDate(ExamType::from($type), $semester, $year)) {
            // Dönem hafta ortasında başlıyorsa önceki günlere sınav konamaz
            $days = array_filter($days, fn(int $day) => $day >= ExamType::from($type)->closedDays());
        }
        $timeline = new TimelineManager();
        $slots = $timeline->getTimeSlots($type);
        $result = [];
        foreach ($days as $day) {
            $ranges = [];
            $open = false;
            foreach ($slots as $slot) {
                $isFree = array_filter($busy[$day] ?? [], fn(array $b) => $b[0] < $slot['end'] && $b[1] > $slot['start']) === [];
                if ($isFree && $open) {
                    $ranges[count($ranges) - 1][1] = $slot['end'];
                } elseif ($isFree) {
                    $ranges[] = [$slot['start'], $slot['end']];
                }
                $open = $isFree;
            }
            $ranges = array_filter($ranges, fn(array $r) => $timeline->getDurationInMinutes($r[0], $r[1]) >= $minutes);
            $result[TimeHelper::dayName($day)] = array_values(array_map(fn(array $r) => "$r[0]-$r[1]", $ranges));
        }

        return ['donem' => "$year $semester", 'hafta' => $weekIndex + 1, 'bos_araliklar' => $result,
            'not' => 'Hocanın uygun değil olarak işaretlediği saatler dolu sayılır. Boş liste o gün ortak boşluk olmadığı anlamına gelir.'];
    }

    private function listExams(array $input): array
    {
        return $this->listItems($this->examType($input), $input, $this->optionalInt($input, 'week', 1, self::MAX_WEEKS));
    }

    private function listLessons(array $input): array
    {
        return $this->listItems(null, $input, null);
    }

    private function listItems(?ExamType $examType, array $input, ?int $week): array
    {
        [$year, $semester] = $this->term($input);
        $entries = $this->merge($this->visibleItems($examType, $input, $week), $examType, $semester, $year);

        return [
            'donem' => "$year $semester",
            'program_turu' => $examType?->label() ?? 'Ders programı',
            ] + $this->limited($entries);
    }

    /**
     * Süzgeçlere uyan, kullanıcının görebildiği ders/sınav kayıtları.
     */
    private function visibleItems(?ExamType $examType, array $input, ?int $week): array
    {
        [$year, $semester] = $this->term($input);
        $type = $examType->value ?? 'lesson';
        $rows = $this->repository->lessonItems($type, $semester, $year, [
            'week_index' => $week === null ? null : $week - 1,
            'day_index' => isset($input['day']) ? $this->day($input) : null,
            'program_id' => $this->id($input, 'program_id'),
            'department_id' => $this->id($input, 'department_id'),
            'semester_no' => $this->optionalInt($input, 'semester_no', 1, 12),
            'lesson_id' => $this->id($input, 'lesson_id'),
        ]);
        $rows = array_filter($rows, $this->canSee(...));

        $lecturers = $this->repository->lecturersByLesson($semester, $year);
        $rows = array_map(fn(array $row) => $this->withPeople($row, $lecturers, $examType !== null), $rows);

        $lecturerId = $this->id($input, 'lecturer_id');
        $classroomId = $this->id($input, 'classroom_id');
        $observerId = $examType !== null ? $this->id($input, 'observer_id') : null;
        return array_filter($rows, fn(array $row) =>
            ($lecturerId === null || in_array($lecturerId, $row['lecturer_ids'], true))
            && ($classroomId === null || isset($row['rooms'][$classroomId]))
            && ($observerId === null || in_array($observerId, array_merge([], ...array_values($row['rooms'])), true)));
    }

    /**
     * Satıra dersin hocalarını ve salonlarını (sınavda gözetmenleriyle) kimlik olarak ekler.
     */
    private function withPeople(array $row, array $lecturers, bool $isExam): array
    {
        $row['lecturer_ids'] = [];
        $row['rooms'] = [];
        if ($isExam) {
            // Sınav kaydındaki hoca alanı boştur; dersin hocası dönem atamasından gelir
            if (isset($lecturers[(int) $row['lesson_id']])) {
                $row['lecturer_ids'][] = $lecturers[(int) $row['lesson_id']]['id'];
            }
            foreach ($row['detail']['assignments'] ?? [] as $assignment) {
                $observers = array_map('intval', array_column($assignment['observers'] ?? [], 'id'));
                if ($observers === [] && !empty($assignment['observer_id'])) {
                    $observers = [(int) $assignment['observer_id']];
                }
                $row['rooms'][(int) ($assignment['classroom_id'] ?? 0)] = $observers;
            }
        } else {
            foreach ($row['data'] as $slot) {
                if (!empty($slot['lecturer_id'])) {
                    $row['lecturer_ids'][] = (int) $slot['lecturer_id'];
                }
                if (!empty($slot['classroom_id'])) {
                    $row['rooms'][(int) $slot['classroom_id']] = [];
                }
            }
        }

        return $row;
    }

    /**
     * Aynı anda aynı salonda olan dersler (gruplar, birleştirilmiş dersler) tek kayıtta toplanır ve kimlikler ada çevrilir.
     */
    private function merge(array $rows, ?ExamType $examType, string $semester, string $year): array
    {
        $rows = array_values($rows);
        $people = array_merge([], ...array_column($rows, 'lecturer_ids'));
        foreach ($rows as $row) {
            array_push($people, ...array_merge([], ...array_values($row['rooms'])));
        }
        $userNames = $this->repository->userNames($people);
        $roomNames = $this->repository->classroomNames(array_merge([], ...array_map(fn(array $row) => array_keys($row['rooms']), $rows)));

        $startDate = $examType !== null ? $this->examStartDate($examType, $semester, $year) : null;

        $entries = [];
        foreach ($rows as $row) {
            $roomIds = array_keys($row['rooms']);
            sort($roomIds);
            $key = implode('|', [
                $row['week_index'], $row['day_index'], $row['start_time'], $row['end_time'],
                $roomIds ? implode(',', $roomIds) : 'ders' . $row['lesson_id'],
                $examType === null ? implode(',', $row['lecturer_ids']) : '',
            ]);
            if (!isset($entries[$key])) {
                $dayIndex = (int) $row['day_index'];
                $weekIndex = (int) $row['week_index'];
                $entries[$key] = ($examType !== null ? array_filter([
                    'hafta' => $weekIndex + 1,
                    'tarih' => $startDate !== null ? $this->examDate($startDate, $weekIndex, $dayIndex) : null,
                ]) : []) + [
                    'gun' => TimeHelper::dayName($dayIndex),
                    'saat' => substr($row['start_time'], 0, 5) . '-' . substr($row['end_time'], 0, 5),
                    'dersler' => [],
                ];
                if ($examType !== null) {
                    foreach ($row['rooms'] as $roomId => $observers) {
                        $entries[$key]['salonlar'][] = [
                            'salon' => $roomNames[$roomId] ?? 'Belirtilmemiş',
                            'gozetmenler' => array_values(array_filter(array_map(fn(int $id) => $userNames[$id] ?? null, $observers))),
                        ];
                    }
                } elseif ($roomIds) {
                    $entries[$key]['derslik'] = implode(', ', array_filter(array_map(fn(int $id) => $roomNames[$id] ?? null, $roomIds)));
                }
            }
            $entries[$key]['dersler'][(int) $row['lesson_id']] = array_filter([
                'kod' => $row['code'],
                'ad' => $row['name'],
                'grup' => $this->groupLetter((int) $row['group_no']),
                'program' => $row['program'],
                'yariyil' => (int) $row['semester_no'],
                'hoca' => implode(', ', array_filter(array_map(fn(int $id) => $userNames[$id] ?? null, array_unique($row['lecturer_ids'])))),
            ]);
        }

        return array_map(fn(array $entry) => ['dersler' => array_values($entry['dersler'])] + $entry, array_values($entries));
    }

    private function findFree(array $input): array
    {
        [$year, $semester] = $this->term($input);
        $kind = $this->option($input, 'kind', ['classroom', 'lecturer']);
        $type = $this->scheduleType($input);
        $day = $this->day($input);
        $start = $this->time($input, 'start');
        $end = $this->time($input, 'end');
        if ($start >= $end) {
            throw new ValidationException('Bitiş saati başlangıçtan sonra olmalıdır');
        }
        $weekIndex = $this->weekIndex($input, $type);
        $slot = [$type, $semester, $year, $weekIndex, $day, $start, $end];

        return [
            'hafta' => $weekIndex + 1,
            'gun' => TimeHelper::dayName($day),
            'saat' => "$start-$end",
        ] + ($kind === 'classroom' ? ['bos_olanlar' => $this->repository->freeClassrooms(...$slot)] : $this->freeLecturers($input, $slot));
    }

    /**
     * Boş hocaları uygunluğa göre sıralar. Eleme ve sıralama burada yapılır; uzun listeden seçimi modele bırakmak
     * yanlış bölümden veya rastgele isim önerilmesine yol açar.
     */
    private function freeLecturers(array $input, array $slot): array
    {
        $type = $slot[0];
        $filters = [];
        foreach (['department_ids', 'exclude_department_ids', 'exclude_lecturer_ids'] as $key) {
            $filters[$key] = $this->idList($input, $key);
        }
        $unitIds = $this->managedUnitIds();
        if (($replacedId = $this->id($input, 'replaced_lecturer_id')) !== null) {
            $filters['exclude_lecturer_ids'][] = $replacedId;
            $unitId = (int) (new UserRepository())->find($replacedId)?->unit_id;
            // Birimi olmayan veya kullanıcının yönetmediği birimdeki hocada süzgeç uygulanmaz
            $unitIds = array_values(array_intersect($unitIds, [$unitId])) ?: $unitIds;
        }

        $isExam = $type !== 'lesson';
        $lecturers = $isExam
            ? $this->rankedObservers($unitIds, $filters, $slot)
            : $this->repository->freeLecturers($unitIds, $filters, ...$slot);
        $total = count($lecturers);

        return [
            'toplam_bos_hoca' => $total,
            'siralama' => $isExam
                ? 'En uygundan başlar: saati tercih edenler, o gün dersi veya sınavı olanlar ve gözetmenlik görevi az olanlar öne alınır'
                : 'Ada göre',
            'bos_olanlar' => array_slice($lecturers, 0, self::MAX_CANDIDATES),
        ] + ($total > self::MAX_CANDIDATES ? ['uyari' => 'Yalnızca ilk ' . self::MAX_CANDIDATES . ' hoca gösteriliyor.'] : []);
    }

    /**
     * Sınav düzenleme ekranındaki gözetmen listesiyle aynı adaylar ve aynı sıralama (ObserverRanking).
     */
    private function rankedObservers(array $unitIds, array $filters, array $slot): array
    {
        if ($unitIds === []) {
            return [];
        }
        [$type, $semester, $year, $weekIndex, $day, $start, $end] = $slot;
        $observers = (new AvailabilityService())->availableObservers([
            'type' => $type, 'semester' => $semester, 'academic_year' => $year, 'week_index' => $weekIndex, 'day_index' => $day,
            'items' => [['start_time' => $start, 'end_time' => $end]],
        ], $unitIds);
        $observers = array_filter($observers, fn(User $user) =>
            ($filters['department_ids'] === [] || in_array((int) $user->department_id, $filters['department_ids'], true))
            && !in_array((int) $user->department_id, $filters['exclude_department_ids'], true)
            && !in_array((int) $user->id, $filters['exclude_lecturer_ids'], true));

        // Görev yükü listedeki en az göreve göre puanlandığı için süzülen liste yeniden sıralanır
        return array_map(fn(User $user) => [
            'hoca' => $user->getFullName(),
            'bolum' => $user->department?->name ?? 'Belirtilmemiş',
            'birim' => $user->unit?->name,
            'gozetmenlik_sayisi' => (int) $user->exam_duty_count,
            'not' => $user->day_note,
        ], ObserverRanking::sort(array_values($observers)));
    }

    /**
     * Kaydın takvimini soran kullanıcı görebiliyor mu? (yayınlanmamış programlar için SchedulePolicy::view)
     */
    private function canSee(array $row): bool
    {
        return $this->visibleSchedules[(int) $row['schedule_id']] ??= (function () use ($row) {
            $schedule = new Schedule();
            $schedule->id = (int) $row['schedule_id'];
            $schedule->owner_type = 'lesson';
            $schedule->owner_id = (int) $row['lesson_id'];
            $schedule->is_published = (bool) $row['is_published'];

            return Gate::check(PermissionType::VIEW->value, $schedule);
        })();
    }

    /**
     * Sınav döneminin ilk günü. Dönem tarihleri yalnızca etkin dönem için ayarlarda bulunur; diğer dönemlerde null.
     */
    private function examStartDate(ExamType $type, string $semester, string $year): ?\DateTimeImmutable
    {
        if ($semester !== getSettingValue('semester') || $year !== getSettingValue('academic_year')) {
            return null;
        }

        return $type->firstMonday();
    }

    private function examDate(\DateTimeImmutable $firstMonday, int $weekIndex, int $dayIndex): string
    {
        return $firstMonday->modify('+' . (7 * $weekIndex + $dayIndex) . ' days')->format('d.m.Y');
    }
}
