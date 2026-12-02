<?php

namespace App\Services\Schedule;

use App\Services\BaseService;
use App\Enums\ExamType;
use App\Models\Lesson;
use App\Models\LessonAssignment;
use App\Models\Schedule;
use App\Models\ScheduleItem;
use App\Enums\OwnerType;
use App\Enums\ScheduleItemStatus;
use DateTime;
use function App\Helpers\getSettingValue;
use App\Helpers\TimeHelper;
use App\Exceptions\ScheduleConflictException;
use App\Repositories\ScheduleRepository;

/**
 * Ders ve Sınav birleştirme işlemlerinde program (schedule) senkronizasyonunu yönetir.
 */
class ScheduleSyncService extends BaseService
{
    protected string $logChannel = 'schedule';
    private ScheduleService $scheduleService;
    private ScheduleRepository $scheduleRepo;
    private TimelineService $timelineService;

    public function __construct()
    {
        parent::__construct();
        $this->scheduleService = new ScheduleService();
        $this->scheduleRepo = new ScheduleRepository();
        $this->timelineService = new TimelineService();
    }

    /**
     * Parent dersin sınav schedule item'larını child için kopyalar.
     * Sadece ders ve program owner'larına kopyalama yapar.
     * Gözetmen/derslik atamaları kopyalanmaz — ExamService::saveExamScheduleItems
     * zaten exam child'ların owner'larını da kaydeder.
     *
     * Sınav birleştirmeleri sınav türüne ve döneme özel olduğundan yalnızca verilen
     * sınav türlerinin, verilen dönem/akademik yıldaki programları kopyalanır.
     *
     * @param Lesson $parentLesson
     * @param Lesson $childLesson
     * @param ExamType[] $examTypes Kopyalanacak sınav türleri
     * @param string $semester
     * @param string $academicYear
     * @throws Exception
     */
    public function syncExamChildFromParent(Lesson $parentLesson, Lesson $childLesson, array $examTypes, string $semester, string $academicYear): void
    {
        if (empty($examTypes)) {
            return;
        }

        // Parent'ın ilgili sınav türlerindeki schedule'larını bul
        $parentExamSchedules = (new Schedule())->get()->where([
            'owner_type' => OwnerType::LESSON->value,
            'owner_id' => $parentLesson->id,
            'type' => ['in' => array_map(fn(ExamType $t) => $t->value, $examTypes)],
            'semester' => $semester,
            'academic_year' => $academicYear,
        ])->with(['items'])->all();

        if (empty($parentExamSchedules)) {
            return;
        }

        $affectedScheduleIds = [];

        foreach ($parentExamSchedules as $parentSchedule) {
            if (empty($parentSchedule->items)) {
                continue;
            }

            // Aynı birleşik sınavın dersleri: bu derslerden birinin aynı saatteki kaydı ortak sınavdır
            $examScopeIds = array_map('intval', array_keys(
                $parentLesson->getExamScope($parentSchedule->type, $parentSchedule->semester, $parentSchedule->academic_year)
            ));
            $examScopeIds[] = (int) $parentLesson->id;
            $examScopeIds[] = (int) $childLesson->id;

            // Child ders ve program owner'ları
            $owners = [
                ['type' => 'lesson', 'id' => $childLesson->id, 'semester_no' => null],
                ['type' => 'program', 'id' => $childLesson->program_id, 'semester_no' => $childLesson->semester_no],
            ];

            foreach ($parentSchedule->items as $item) {
                // Sadece program/ders item'larını kopyala (gözetmen/derslik atamaları hariç)
                $detail = $item->detail;
                if (isset($detail['reference_type']) && $detail['reference_type'] === 'exam_assignment') {
                    continue;
                }

                foreach ($owners as $owner) {
                    if (!$owner['id']) {
                        continue;
                    }

                    $scheduleFilters = [
                        'owner_type' => $owner['type'],
                        'owner_id' => $owner['id'],
                        'semester' => $parentSchedule->semester,
                        'academic_year' => $parentSchedule->academic_year,
                        'type' => $parentSchedule->type,
                        'semester_no' => $owner['type'] === 'program' ? $owner['semester_no'] : null,
                    ];

                    $childSchedule = clone $this->scheduleRepo->findOrCreate($scheduleFilters);

                    // Aynı slotta zaten kayıt varsa (ör. child üst dersle aynı program/yarıyılda; program başına tek
                    // sınav kaydı tutulur — bkz. ExamScheduleService::saveExamScheduleItems) yeni kayıt oluşturulmaz.
                    $existingSlotItem = (new ScheduleItem())->get()->where([
                        'schedule_id' => $childSchedule->id,
                        'day_index' => $item->day_index,
                        'week_index' => $item->week_index,
                        'start_time' => $item->start_time,
                        'end_time' => $item->end_time,
                    ])->first();
                    if ($existingSlotItem) {
                        $existingLessonIds = array_map(
                            fn($slotData) => (int) ($slotData['lesson_id'] ?? 0),
                            $existingSlotItem->data ?? []
                        );
                        if (array_intersect($existingLessonIds, $examScopeIds)) {
                            continue;
                        }
                        // Aynı saatte birleşik sınavla ilgisi olmayan bir dersin sınavı var: gerçek çakışma.
                        // Sessizce atlanırsa child'ın sınavı program takviminde görünmez.
                        $conflictLesson = (new Lesson())->where(['id' => $existingLessonIds[0] ?? 0])->with(['program'])->first();
                        throw new \Exception(
                            $childLesson->getFullName(addCode: true, addProgram: true)
                            . " için sınav aynı saatte ({$item->start_time}) "
                            . ($conflictLesson?->getFullName(addCode: true, addProgram: true) ?? 'başka bir dersin')
                            . " sınavıyla çakışıyor. Birleştirmeden önce bu sınavı taşıyın."
                        );
                    }
                    $affectedScheduleIds[] = (int) $childSchedule->id;

                    $newItem = new ScheduleItem();
                    $newItem->schedule_id = $childSchedule->id;
                    $newItem->day_index = $item->day_index;
                    $newItem->week_index = $item->week_index;
                    $newItem->start_time = $item->start_time;
                    $newItem->end_time = $item->end_time;
                    $newItem->status = $item->status;
                    $newItem->data = [
                        [
                            'lesson_id' => $childLesson->id,
                            'lecturer_id' => null,
                            'classroom_id' => null,
                        ]
                    ];
                    $newItem->detail = $item->detail;
                    $newItem->create();
                }
            }
        }

        if (!empty($affectedScheduleIds)) {
            $this->scheduleRepo->touch($affectedScheduleIds);
        }

        $this->logger->info('Sınav programı child\'a kopyalandı', $this->logContext([
            'parent_id' => $parentLesson->id,
            'child_id' => $childLesson->id,
            'affected_schedules' => count(array_unique($affectedScheduleIds))
        ]));
    }

    /**
     * Parent dersin schedule item'larını child için kopyalar.
     * Belirli slot'lar harici tutulabilir; saat aralıklı item'lar bireysel 1-saatlik item'lara ayrılır.
     *
     * @param Lesson $parentLesson
     * @param Lesson $childLesson
     * @param array  $slotsToSkip Kopyalanmayacak slotlar [item_id => [slot_index, ...]]
     * @throws Exception
     */
    public function syncChildScheduleFromParent(Lesson $parentLesson, Lesson $childLesson, array $slotsToSkip = []): void
    {
        $semester = getSettingValue('semester');
        $academicYear = getSettingValue('academic_year');

        /** @var Schedule $parentSchedule */
        $parentSchedule = (new Schedule())
            ->get()
            ->where([
                'owner_type' => OwnerType::LESSON->value,
                'owner_id' => $parentLesson->id,
                'type' => 'lesson',
                'semester' => $semester,
                'academic_year' => $academicYear,
            ])
            ->with(['items'])
            ->first();

        // Dönem bazlı bulunamazsa genel schedule'ı dene
        if (!$parentSchedule) {
            $parentSchedule = (new Schedule())
                ->get()
                ->where([
                    'owner_type' => OwnerType::LESSON->value,
                    'owner_id' => $parentLesson->id,
                    'type' => 'lesson',
                ])
                ->with(['items'])
                ->first();
        }

        if (!$parentSchedule || empty($parentSchedule->items)) {
            return;
        }

        $duration = (int) getSettingValue('duration', 'lesson', 50);
        $break    = (int) getSettingValue('break', 'lesson', 10);
        $affectedScheduleIds = [];

        foreach ($parentSchedule->items as $item) {
            if (in_array($item->status, [ScheduleItemStatus::UNAVAILABLE->value, ScheduleItemStatus::PREFERRED->value])) {
                continue;
            }

            $skippedSlots = $slotsToSkip[$item->id] ?? [];

            if (empty($skippedSlots)) {
                // Hiç slot silinmiyor — item'ı olduğu gibi kopyala
                $this->copyItemToOwners($parentSchedule, $item, $this->buildChildItemData($item, $parentLesson, $childLesson), $childLesson, $affectedScheduleIds);
                continue;
            }

            // Bazı slotlar silinecek — item'ı bireysel 1-saatlik parçalara ayır, seçilenleri atla
            $start = DateTime::createFromFormat('H:i:s', $item->start_time)
                  ?: DateTime::createFromFormat('H:i', $item->start_time);
            if (!$start) continue;

            $slotStart = clone $start;
            $slotIndex = 0;

            while (true) {
                $slotEnd = clone $slotStart;
                $slotEnd->modify("+{$duration} minutes");

                if (!in_array($slotIndex, $skippedSlots)) {
                    // Bu slot kopyalanacak: yeni baş/bitiş zamanlarıyla tek item oluştur
                    $partialItem = clone $item;
                    $partialItem->id         = null; // yeni kayıt
                    $partialItem->start_time = $slotStart->format('H:i:s');
                    $partialItem->end_time   = $slotEnd->format('H:i:s');
                    $this->copyItemToOwners($parentSchedule, $partialItem, $this->buildChildItemData($item, $parentLesson, $childLesson), $childLesson, $affectedScheduleIds);
                }

                $slotStart = clone $slotEnd;
                $slotStart->modify("+{$break} minutes");
                $slotIndex++;

                $itemEnd = DateTime::createFromFormat('H:i:s', $item->end_time)
                        ?: DateTime::createFromFormat('H:i', $item->end_time);
                if (!$itemEnd || $slotStart >= $itemEnd) break;
            }
        }

        if (!empty($affectedScheduleIds)) {
            $this->scheduleRepo->touch($affectedScheduleIds);
        }
    }

    /**
     * Tek bir schedule item'ı child ders için gerekli owner'lara kopyalar.
     */
    private function copyItemToOwners(
        Schedule $parentSchedule,
        ScheduleItem $item,
        array $itemData,
        Lesson $childLesson,
        array &$affectedScheduleIds = []
    ): void
    {
        // Birleştirilen child ders yalnızca kendi ders programına ve ait olduğu bölümün sınıf programına eklenir.
        // Üst ders zaten hoca ve derslik programlarında yer aldığı için, hoca ve dersliğe tekrar eklenmez.
        // Bu sayede hoca programında mükerrer ders kartları ve sahte 'grup ders' çakışmaları engellenir.
        $owners = [
            ['type' => 'lesson', 'id' => $childLesson->id, 'semester_no' => null],
            ['type' => 'program', 'id' => $childLesson->program_id, 'semester_no' => $childLesson->semester_no],
        ];

        $breakMinutes = (int) getSettingValue('break', 'lesson', 10);

        foreach ($owners as $owner) {
            if (!$owner['id']) {
                continue;
            }

            $scheduleFilters = [
                'owner_type'    => $owner['type'],
                'owner_id'      => $owner['id'],
                'semester'      => $parentSchedule->semester,
                'academic_year' => $parentSchedule->academic_year,
                'type'          => $parentSchedule->type,
                'semester_no'   => $owner['type'] === 'program' ? $owner['semester_no'] : null,
            ];

            $childSchedule = clone $this->scheduleRepo->findOrCreate($scheduleFilters);
            $affectedScheduleIds[] = (int) $childSchedule->id;

            $existingItems = (new ScheduleItem())->get()->where([
                'schedule_id' => $childSchedule->id,
                'day_index'   => $item->day_index,
                'week_index'  => $item->week_index,
            ])->all();

            $matchedItem = null;
            $itemStart = substr($item->start_time, 0, 5);
            $itemEnd   = substr($item->end_time, 0, 5);

            foreach ($existingItems as $exItem) {
                if (in_array($exItem->status, [ScheduleItemStatus::UNAVAILABLE->value, ScheduleItemStatus::PREFERRED->value])) {
                    continue;
                }
                $exStart = substr($exItem->start_time, 0, 5);
                $exEnd   = substr($exItem->end_time, 0, 5);

                if (TimeHelper::isOverlapping($itemStart, $itemEnd, $exStart, $exEnd)) {
                    $exData = is_array($exItem->data) ? $exItem->data : (unserialize($exItem->data) ?: []);
                    $exLessonIds = array_filter(array_column($exData, 'lesson_id'));

                    if (!empty($exLessonIds) && !in_array($childLesson->id, $exLessonIds)) {
                        throw new ScheduleConflictException(
                            "Ders programında çakışma tespit edildi: {$childSchedule->getScheduleScreenName()} programında " .
                            Schedule::getdayName("day{$item->day_index}") . " {$exStart}–{$exEnd} saatlerinde başka bir ders bulunmaktadır.",
                            $exItem,
                            $childSchedule
                        );
                    }

                    if ($itemStart >= $exStart && $itemEnd <= $exEnd) {
                        $matchedItem = $exItem;
                        break;
                    }
                }
            }

            if ($matchedItem) {
                // Zaten bu dilimde child derse ait kayıt mevcut
                continue;
            }

            $newItem = new ScheduleItem();
            $newItem->schedule_id = $childSchedule->id;
            $newItem->day_index   = $item->day_index;
            $newItem->week_index  = $item->week_index;
            $newItem->start_time  = $item->start_time;
            $newItem->end_time    = $item->end_time;
            $newItem->status      = $item->status;
            $newItem->data        = $itemData;
            $newItem->detail      = $item->detail;
            $newItem->create();
            $this->timelineService->mergeAdjacentItems($newItem, $breakMinutes);
        }
    }

    /**
     * Bir schedule item için child'a ait data dizisini oluşturur.
     * Group item'larda parent'ın lesson_id'sine ait slot bulunur, diğerlerinde ilk slot kullanılır.
     *
     * @param ScheduleItem $item
     * @param Lesson       $parentLesson
     * @param Lesson       $childLesson
     * @return array
     */
    private function buildChildItemData(ScheduleItem $item, Lesson $parentLesson, Lesson $childLesson): array
    {
        $classroomId = null;
        $lecturerId = null;
        $rawDatas = is_array($item->data) ? $item->data : (unserialize($item->data) ?: []);

        foreach ($rawDatas as $d) {
            if (($d['lesson_id'] ?? null) == $parentLesson->id) {
                $classroomId = $d['classroom_id'] ?? null;
                $lecturerId = $d['lecturer_id'] ?? null;
                break;
            }
        }
        if ($classroomId === null && !empty($rawDatas)) {
            $classroomId = $rawDatas[0]['classroom_id'] ?? null;
        }
        if ($lecturerId === null && !empty($rawDatas)) {
            $lecturerId = $rawDatas[0]['lecturer_id'] ?? null;
        }

        if (!$lecturerId) {
            $lecturerId = $parentLesson->lecturer?->id ?? $childLesson->lecturer?->id ?? null;
        }

        if (!$lecturerId) {
            $semester = getSettingValue('semester');
            $academicYear = getSettingValue('academic_year');

            /** @var LessonAssignment|null $assignment */
            $assignment = (new LessonAssignment())->get()->where([
                'lesson_id' => $parentLesson->id,
                'semester' => $semester,
                'academic_year' => $academicYear
            ])->first() ?? (new LessonAssignment())->get()->where([
                'lesson_id' => $childLesson->id,
                'semester' => $semester,
                'academic_year' => $academicYear
            ])->first();

            $lecturerId = $assignment?->lecturer_id;
        }

        return [[
            'lesson_id' => $childLesson->id,
            'lecturer_id' => $lecturerId ? (int)$lecturerId : null,
            'classroom_id' => $classroomId ? (int)$classroomId : null,
        ]];
    }
}
