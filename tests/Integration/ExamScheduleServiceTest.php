<?php

namespace Tests\Integration;

use Tests\BaseTestCase;
use App\Services\Schedule\ExamScheduleService;
use App\Services\Schedule\ExamRules\ExamWarningService;
use App\Services\Schedule\GuestScheduleVisibility;
use App\DTOs\ScheduleItemDTO;
use App\Models\ScheduleItem;
use App\Enums\OwnerType;
use App\Enums\ClassroomType;
use App\Enums\ExamType;
use App\Repositories\ScheduleRepository;

class ExamScheduleServiceTest extends BaseTestCase
{
    private ExamScheduleService $service;
    private ExamWarningService $warnings;
    private int $unitId;
    private int $deptId;
    private int $progId;
    private int $buildingId;
    private int $classroomId;
    private int $lecturerId;
    private int $lessonId;
    private int $programScheduleId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new ExamScheduleService();
        $this->warnings = new ExamWarningService();

        $this->unitId = $this->insert('units', ['name' => 'Exam Unit ' . rand(1000, 9999), 'type' => 'myo', 'active' => 1]);
        $this->deptId = $this->insert('departments', ['name' => 'Exam Dept ' . rand(1000, 9999), 'unit_id' => $this->unitId, 'active' => 1]);
        $this->progId = $this->insert('programs', ['name' => 'Exam Prog ' . rand(1000, 9999), 'department_id' => $this->deptId, 'active' => 1]);
        $this->buildingId = $this->insert('buildings', ['name' => 'Exam Bldg ' . rand(1000, 9999), 'unit_id' => $this->unitId]);
        $this->classroomId = $this->insert('classrooms', [
            'name' => 'Exam Class ' . rand(100, 999),
            'type' => ClassroomType::CLASSROOM->value,
            'class_size' => 50,
            'building_id' => $this->buildingId
        ]);
        $this->lecturerId = $this->insert('users', [
            'name' => 'Exam',
            'last_name' => 'Lecturer',
            'mail' => 'exam_lec_' . rand(1000, 9999) . '@test.com',
            'role' => 'lecturer',
            'department_id' => $this->deptId,
            'unit_id' => $this->unitId
        ]);
        $this->lessonId = $this->insert('lessons', [
            'name' => 'Matematik 1',
            'code' => 'MAT' . rand(100, 999),
            'hours' => 3,
            'department_id' => $this->deptId,
            'program_id' => $this->progId,
            'building_id' => $this->buildingId,
            'classroom_type' => ClassroomType::CLASSROOM->value,
            'semester_no' => 1,
            'type' => 1
        ]);

        $this->programScheduleId = $this->insert('schedules', [
            'type' => 'final-exam',
            'owner_type' => OwnerType::PROGRAM->value,
            'owner_id' => $this->progId,
            'semester_no' => 1,
            'semester' => 'Güz',
            'academic_year' => '2025 - 2026',
            'is_published' => 0
        ]);
    }

    public function testSaveExamScheduleItems(): void
    {
        $dto = ScheduleItemDTO::fromArray([
            'schedule_id' => $this->programScheduleId,
            'day_index' => 2,
            'week_index' => 0,
            'start_time' => '10:00:00',
            'end_time' => '11:30:00',
            'status' => 'single',
            'data' => [
                [
                    'lesson_id' => $this->lessonId,
                    'assignments' => [
                        [
                            'classroom_id' => $this->classroomId,
                            'lecturer_id' => $this->lecturerId
                        ]
                    ]
                ]
            ]
        ]);

        $created = $this->service->saveExamScheduleItems([$dto]);

        $this->assertNotEmpty($created);

        // Program takviminde item oluşmuş olmalı
        $items = (new ScheduleItem())->get()->where([
            'schedule_id' => $this->programScheduleId,
            'day_index' => 2
        ])->all();

        $this->assertNotEmpty($items);
    }

    public function testSaveExamScheduleItemsWithMultipleObservers(): void
    {
        $secondLecturerId = $this->insert('users', [
            'name' => 'Second',
            'last_name' => 'Observer',
            'mail' => 'second_obs_' . rand(1000, 9999) . '@test.com',
            'role' => 'lecturer',
            'department_id' => $this->deptId,
            'unit_id' => $this->unitId
        ]);

        $dto = ScheduleItemDTO::fromArray([
            'schedule_id' => $this->programScheduleId,
            'day_index' => 3,
            'week_index' => 0,
            'start_time' => '13:00:00',
            'end_time' => '14:30:00',
            'status' => 'single',
            'data' => [
                [
                    'lesson_id' => $this->lessonId,
                ]
            ],
            'detail' => [
                'assignments' => [
                    [
                        'classroom_id' => $this->classroomId,
                        'classroom_name' => 'Amfi 1',
                        'classroom_exam_size' => 80,
                        'observers' => [
                            ['id' => $this->lecturerId, 'name' => 'Exam Lecturer'],
                            ['id' => $secondLecturerId, 'name' => 'Second Observer']
                        ]
                    ]
                ]
            ]
        ]);

        $created = $this->service->saveExamScheduleItems([$dto]);
        $this->assertNotEmpty($created);

        // 1. Program takviminde 1 adet item oluşmuş olmalı
        $programItems = (new ScheduleItem())->get()->where([
            'schedule_id' => $this->programScheduleId,
            'day_index' => 3
        ])->all();
        $this->assertCount(1, $programItems);
        $primaryItem = $programItems[0];

        // 2. Her iki gözetmenin kendi takvimlerinde item oluşmuş olmalı
        $firstObsSchedule = (new ScheduleRepository())->findByOwnerAndPeriod(
            OwnerType::USER->value,
            $this->lecturerId,
            '2025 - 2026',
            'Güz',
            'final-exam',
            null
        );
        $this->assertNotNull($firstObsSchedule);
        $firstObsItems = (new ScheduleItem())->get()->where([
            'schedule_id' => $firstObsSchedule->id,
            'day_index' => 3
        ])->all();
        $this->assertCount(1, $firstObsItems);

        $secondObsSchedule = (new ScheduleRepository())->findByOwnerAndPeriod(
            OwnerType::USER->value,
            $secondLecturerId,
            '2025 - 2026',
            'Güz',
            'final-exam',
            null
        );
        $this->assertNotNull($secondObsSchedule);
        $secondObsItems = (new ScheduleItem())->get()->where([
            'schedule_id' => $secondObsSchedule->id,
            'day_index' => 3
        ])->all();
        $this->assertCount(1, $secondObsItems);

        // 3. Derslik takviminde YALNIZCA 1 adet item oluşmuş olmalı (unique kısıt ihlali olmamalı)
        $classroomSchedule = (new ScheduleRepository())->findByOwnerAndPeriod(
            OwnerType::CLASSROOM->value,
            $this->classroomId,
            '2025 - 2026',
            'Güz',
            'final-exam',
            null
        );
        $this->assertNotNull($classroomSchedule);
        $classroomItems = (new ScheduleItem())->get()->where([
            'schedule_id' => $classroomSchedule->id,
            'day_index' => 3
        ])->all();
        $this->assertCount(1, $classroomItems);

        // 4. Sibling items kontrolü (Program, Ders, Derslik, Gözetmen 1, Gözetmen 2 bulunmalı)
        $siblings = $this->service->findExamSiblingItems($primaryItem);
        // Debug siblings
        // echo "Primary ID: {$primaryItem->id}\n";
        // echo "Siblings count: " . count($siblings) . "\n";
        // foreach ($siblings as $s) { echo "Sibling ID: {$s->id}, ScheduleID: {$s->schedule_id}\n"; }
        
        $deleteResult = $this->service->deleteScheduleItems([
            ScheduleItemDTO::fromArray([
                'id' => $primaryItem->id,
                'schedule_id' => $this->programScheduleId,
                'day_index' => 3,
                'week_index' => 0,
                'start_time' => '13:00:00',
                'end_time' => '14:30:00',
                'data' => [
                    ['lesson_id' => $this->lessonId]
                ]
            ])
        ]);
        $this->assertTrue($deleteResult->success);

        $remainingFirstObs = (new ScheduleItem())->get()->where([
            'schedule_id' => $firstObsSchedule->id,
            'day_index' => 3
        ])->all();
        $this->assertEmpty($remainingFirstObs);

        $remainingSecondObs = (new ScheduleItem())->get()->where([
            'schedule_id' => $secondObsSchedule->id,
            'day_index' => 3
        ])->all();
        $this->assertEmpty($remainingSecondObs);
    }

    /** Sınavı kaydeder; gözetmenin takviminde oluşan atama öğesini ve program öğesini döner. */
    private function saveExamWithObserver(int $targetScheduleId, int $day): array
    {
        $dto = ScheduleItemDTO::fromArray([
            'schedule_id' => $targetScheduleId,
            'day_index' => $day, 'week_index' => 0,
            'start_time' => '09:00:00', 'end_time' => '10:00:00', 'status' => 'single',
            'data' => [['lesson_id' => $this->lessonId]],
            'detail' => ['assignments' => [[
                'classroom_id' => $this->classroomId,
                'observers' => [['id' => $this->lecturerId, 'name' => 'Exam Lecturer']],
            ]]],
        ]);
        $this->service->saveExamScheduleItems([$dto]);

        $programItem = (new ScheduleItem())->get()->where(['schedule_id' => $this->programScheduleId, 'day_index' => $day])->first();
        $observerSchedule = (new ScheduleRepository())->findByOwnerAndPeriod(OwnerType::USER->value, $this->lecturerId, '2025 - 2026', 'Güz', 'final-exam');
        $assignment = (new ScheduleItem())->get()->where(['schedule_id' => $observerSchedule->id, 'day_index' => $day])->first();
        $this->assertNotNull($programItem);
        $this->assertNotNull($assignment);
        return [$programItem, $assignment];
    }

    /**
     * Sınav program takvimi dışında (hoca/derslik takviminden) eklendiğinde de gözetmenlik kaydı
     * asıl sınav kaydına bağlanmalı; aksi halde görev hoca sayfasında düzenlenemiyordu.
     */
    public function testExamSavedFromLecturerScheduleLinksAssignmentToProgramItem(): void
    {
        $lecturerScheduleId = $this->insert('schedules', [
            'type' => 'final-exam', 'owner_type' => OwnerType::USER->value, 'owner_id' => $this->lecturerId,
            'semester' => 'Güz', 'academic_year' => '2025 - 2026', 'is_published' => 0,
        ]);

        [$programItem, $assignment] = $this->saveExamWithObserver($lecturerScheduleId, 4);

        $this->assertSame((int) $programItem->id, (int) $assignment->detail['program_item_id']);
        $this->assertSame((int) $programItem->id, (int) $this->service->findPrimaryExamItem($assignment)->id);
    }

    /** Gözetmenin final takvimindeki öğeler: "başlangıç-bitiş durum" */
    private function observerSlots(int $scheduleId, int $day): array
    {
        $stmt = $this->getDb()->prepare(
            "SELECT CONCAT(LEFT(start_time, 5), '-', LEFT(end_time, 5), ' ', status) FROM schedule_items
              WHERE schedule_id = ? AND day_index = ? ORDER BY start_time, end_time"
        );
        $stmt->execute([$scheduleId, $day]);
        return $stmt->fetchAll(\PDO::FETCH_COLUMN);
    }

    private function insertObserverPreference(int $day, string $start, string $end): int
    {
        $scheduleId = $this->insert('schedules', [
            'type' => 'final-exam', 'owner_type' => OwnerType::USER->value, 'owner_id' => $this->lecturerId,
            'semester' => 'Güz', 'academic_year' => '2025 - 2026', 'is_published' => 0,
        ]);
        $this->insert('schedule_items', [
            'schedule_id' => $scheduleId, 'day_index' => $day, 'week_index' => 0,
            'start_time' => $start, 'end_time' => $end, 'status' => 'preferred',
        ]);
        return $scheduleId;
    }

    /**
     * Gözetmenin tercih ettiği saat sınavla birebir aynıysa sınav kaydedilebilmeli (önceden "Duplicate entry"
     * hatasıyla reddediliyordu); görev tercihin yerini alır, sınav silinince tercih geri gelir.
     */
    public function testObserverPreferenceOnExactExamSlotIsReplacedAndRestored(): void
    {
        $scheduleId = $this->insertObserverPreference(4, '09:00:00', '10:00:00');

        [$programItem] = $this->saveExamWithObserver($this->programScheduleId, 4);
        $this->assertSame(['09:00-10:00 single'], $this->observerSlots($scheduleId, 4));

        $result = $this->service->deleteScheduleItems([ScheduleItemDTO::fromArray($programItem->getArray())]);
        $this->assertTrue($result->success);
        $this->assertSame(['09:00-10:00 preferred'], $this->observerSlots($scheduleId, 4));
    }

    /** Sınav düzenlenince (sil + kaydet) tercih kaybolmamalı ve çift kayıt oluşmamalı. */
    public function testObserverPreferenceSurvivesExamEdit(): void
    {
        $scheduleId = $this->insertObserverPreference(4, '09:00:00', '10:00:00');
        [$programItem] = $this->saveExamWithObserver($this->programScheduleId, 4);

        // Aynı saatte yeniden kaydet, ardından başka saate taşı
        $dto = fn(string $start, string $end) => ScheduleItemDTO::fromArray([
            'schedule_id' => $this->programScheduleId, 'day_index' => 4, 'week_index' => 0,
            'start_time' => $start, 'end_time' => $end, 'status' => 'single',
            'data' => [['lesson_id' => $this->lessonId]],
            'detail' => ['assignments' => [[
                'classroom_id' => $this->classroomId,
                'observers' => [['id' => $this->lecturerId, 'name' => 'Exam Lecturer']],
            ]]],
        ]);
        $this->service->moveExamScheduleItems([$dto('09:00', '10:00')], [ScheduleItemDTO::fromArray($programItem->getArray())]);
        $this->assertSame(['09:00-10:00 single'], $this->observerSlots($scheduleId, 4));

        $programItem = (new ScheduleItem())->get()->where(['schedule_id' => $this->programScheduleId, 'day_index' => 4])->first();
        $this->service->moveExamScheduleItems([$dto('13:00', '14:00')], [ScheduleItemDTO::fromArray($programItem->getArray())]);
        $this->assertSame(['09:00-10:00 preferred', '13:00-14:00 single'], $this->observerSlots($scheduleId, 4));
    }

    /** Sınavla yalnızca kısmen örtüşen tercih olduğu gibi kalır; silmede de çoğalmaz. */
    public function testObserverPreferencePartiallyOverlappingExamIsKept(): void
    {
        $scheduleId = $this->insertObserverPreference(4, '09:00:00', '12:00:00');

        [$programItem] = $this->saveExamWithObserver($this->programScheduleId, 4);
        $this->assertSame(['09:00-10:00 single', '09:00-12:00 preferred'], $this->observerSlots($scheduleId, 4));

        $this->service->deleteScheduleItems([ScheduleItemDTO::fromArray($programItem->getArray())]);
        $this->assertSame(['09:00-12:00 preferred'], $this->observerSlots($scheduleId, 4));
    }

    /** Referansı boş ya da silinmiş kayda işaret eden eski atama kayıtları zaman dilimi ve dersten bulunur. */
    public function testFindPrimaryExamItemFallsBackForMissingOrStaleReference(): void
    {
        [$programItem, $assignment] = $this->saveExamWithObserver($this->programScheduleId, 5);

        foreach ([null, 999999999] as $ref) {
            $detail = $assignment->detail;
            $detail['program_item_id'] = $ref;
            $this->getDb()->prepare("UPDATE schedule_items SET detail = ? WHERE id = ?")->execute([serialize($detail), $assignment->id]);
            $reloaded = (new ScheduleItem())->find($assignment->id);

            $this->assertSame((int) $programItem->id, (int) $this->service->findPrimaryExamItem($reloaded)->id);
        }
    }

    private function makeExamDto(int $lessonId, int $day, string $start, string $end, ?int $id = null, ?int $scheduleId = null): ScheduleItemDTO
    {
        return ScheduleItemDTO::fromArray([
            'schedule_id' => $scheduleId ?? $this->programScheduleId,
            'day_index' => $day,
            'week_index' => 0,
            'start_time' => $start,
            'end_time' => $end,
            'status' => 'single',
            'data' => [['lesson_id' => $lessonId]],
            'id' => $id,
        ]);
    }

    private function insertExtraLesson(string $name, int $semesterNo = 1): int
    {
        return $this->insert('lessons', [
            'name' => $name,
            'code' => 'EXT' . rand(1000, 9999),
            'hours' => 3,
            'department_id' => $this->deptId,
            'program_id' => $this->progId,
            'building_id' => $this->buildingId,
            'classroom_type' => ClassroomType::CLASSROOM->value,
            'semester_no' => $semesterNo,
            'type' => 1
        ]);
    }

    private function insertProgramSchedule(int $semesterNo): int
    {
        return $this->insert('schedules', [
            'type' => 'final-exam',
            'owner_type' => OwnerType::PROGRAM->value,
            'owner_id' => $this->progId,
            'semester_no' => $semesterNo,
            'semester' => 'Güz',
            'academic_year' => '2025 - 2026',
            'is_published' => 0
        ]);
    }

    public function testAdjacentClassOverlapWarnsWhenFirstAndSecondClassOverlap(): void
    {
        $secondClassLesson = $this->insertExtraLesson('Fizik 2', 3);
        $secondClassSchedule = $this->insertProgramSchedule(3);

        $this->service->saveExamScheduleItems([$this->makeExamDto($this->lessonId, 1, '09:00:00', '10:00:00')]);

        // 1. sınıf (yarıyıl 1) ile 2. sınıf (yarıyıl 3) aynı saatte: uyarı
        $warnings = $this->warnings->check([$this->makeExamDto($secondClassLesson, 1, '09:00:00', '10:00:00', null, $secondClassSchedule)]);
        $this->assertCount(1, $warnings);
        $this->assertStringContainsString('1. sınıf', $warnings[0]);
        $this->assertStringContainsString('2. sınıf', $warnings[0]);

        // Süreler kısmen kesişiyorsa da uyarı
        $this->assertCount(1, $this->warnings->check([$this->makeExamDto($secondClassLesson, 1, '09:30:00', '10:30:00', null, $secondClassSchedule)]));

        // Peş peşe (kesişmeyen) saatte uyarı yok
        $this->assertSame([], $this->warnings->check([$this->makeExamDto($secondClassLesson, 1, '10:00:00', '11:00:00', null, $secondClassSchedule)]));

        // Başka günde uyarı yok
        $this->assertSame([], $this->warnings->check([$this->makeExamDto($secondClassLesson, 2, '09:00:00', '10:00:00', null, $secondClassSchedule)]));
    }

    public function testAdjacentClassOverlapWarnsForNonConsecutiveClasses(): void
    {
        $thirdClassLesson = $this->insertExtraLesson('Fizik 3', 5);
        $thirdClassSchedule = $this->insertProgramSchedule(5);

        $this->service->saveExamScheduleItems([$this->makeExamDto($this->lessonId, 1, '09:00:00', '10:00:00')]);

        // 1. sınıf ile 3. sınıf da çakışma uyarısı verir
        $warnings = $this->warnings->check([$this->makeExamDto($thirdClassLesson, 1, '09:00:00', '10:00:00', null, $thirdClassSchedule)]);
        $this->assertCount(1, $warnings);
        $this->assertStringContainsString('1. sınıf', $warnings[0]);
        $this->assertStringContainsString('3. sınıf', $warnings[0]);
    }

    public function testAdjacentClassOverlapIgnoresSameClassAndOtherPrograms(): void
    {
        $sameClassLesson = $this->insertExtraLesson('Kimya');
        $this->service->saveExamScheduleItems([$this->makeExamDto($this->lessonId, 1, '09:00:00', '10:00:00')]);

        // Aynı sınıf çakışması bu kuralın konusu değil
        $this->assertSame([], $this->warnings->check([$this->makeExamDto($sameClassLesson, 1, '09:00:00', '10:00:00')]));

        // Farklı programın 2. sınıfı ilgilendirmez
        $otherProgId = $this->insert('programs', ['name' => 'Other Prog ' . rand(1000, 9999), 'department_id' => $this->deptId, 'active' => 1]);
        $otherLesson = $this->insert('lessons', [
            'name' => 'Diger',
            'code' => 'OTH' . rand(1000, 9999),
            'hours' => 3,
            'department_id' => $this->deptId,
            'program_id' => $otherProgId,
            'building_id' => $this->buildingId,
            'classroom_type' => ClassroomType::CLASSROOM->value,
            'semester_no' => 3,
            'type' => 1
        ]);
        $otherSchedule = $this->insert('schedules', [
            'type' => 'final-exam',
            'owner_type' => OwnerType::PROGRAM->value,
            'owner_id' => $otherProgId,
            'semester_no' => 3,
            'semester' => 'Güz',
            'academic_year' => '2025 - 2026',
            'is_published' => 0
        ]);
        $this->assertSame([], $this->warnings->check([$this->makeExamDto($otherLesson, 1, '09:00:00', '10:00:00', null, $otherSchedule)]));
    }

    public function testAdjacentClassOverlapIgnoresDeletedItemOnMove(): void
    {
        $secondClassLesson = $this->insertExtraLesson('Fizik 2', 3);
        $secondClassSchedule = $this->insertProgramSchedule(3);
        // Yalnızca sınıf çakışması kuralı denensin: finalde aynı gün ikinci sınav günlük sınıra da takılır
        $this->useExamType(ExamType::MIDTERM);

        $this->service->saveExamScheduleItems([$this->makeExamDto($this->lessonId, 1, '09:00:00', '10:00:00')]);
        $this->service->saveExamScheduleItems([$this->makeExamDto($secondClassLesson, 1, '11:00:00', '12:00:00', null, $secondClassSchedule)]);

        $existing = (new ScheduleItem())->get()->where([
            'schedule_id' => $secondClassSchedule,
            'day_index' => 1,
            'start_time' => '11:00:00',
        ])->first();

        // 2. sınıf sınavı 09:00'a taşınırsa uyarı verir
        $this->assertCount(1, $this->warnings->check(
            [$this->makeExamDto($secondClassLesson, 1, '09:00:00', '10:00:00', null, $secondClassSchedule)],
            [$this->makeExamDto($secondClassLesson, 1, '11:00:00', '12:00:00', (int) $existing->id, $secondClassSchedule)]
        ));

        // Mevcut 1. sınıf sınavı 09:00'dan 11:00'a (2. sınıfın kendi saatine) taşınmıyorsa; 2. sınıfın kendi
        // eski kaydı silinecekse sayıma katılmaz: 11:00'daki 2. sınıf kaydı silinip 14:00'a taşınınca uyarı yok
        $this->assertSame([], $this->warnings->check(
            [$this->makeExamDto($secondClassLesson, 1, '14:00:00', '15:00:00', null, $secondClassSchedule)],
            [$this->makeExamDto($secondClassLesson, 1, '11:00:00', '12:00:00', (int) $existing->id, $secondClassSchedule)]
        ));
    }

    public function testAdjacentClassOverlapIgnoresCombinedExam(): void
    {
        $secondClassLesson = $this->insertExtraLesson('Fizik 2', 3);
        $this->insertProgramSchedule(3);
        // 2. sınıf dersi, 1. sınıf dersiyle sınav birleştirmesi yapılmış (ortak sınav)
        $this->insert('lesson_combinations', [
            'parent_lesson_id' => $this->lessonId,
            'child_lesson_id' => $secondClassLesson,
            'type' => 'final-exam',
            'semester' => 'Güz',
            'academic_year' => '2025 - 2026',
        ]);

        // Ortak sınav kendi içinde çakışma sayılmaz
        $this->assertSame([], $this->warnings->check([$this->makeExamDto($this->lessonId, 1, '09:00:00', '10:00:00')]));

        // Birleşik sınav kaydedildikten sonra, kayıtlı ortak sınav yeni bir sınav eklenirken çakışma sayılmaz
        $this->service->saveExamScheduleItems([$this->makeExamDto($this->lessonId, 1, '09:00:00', '10:00:00')]);
        $thirdLesson = $this->insertExtraLesson('Kimya');
        $this->assertSame([], $this->warnings->check([$this->makeExamDto($thirdLesson, 2, '09:00:00', '10:00:00')]));
    }

    /**
     * #140: Birleşik sınavdan tek bir dersin bağı kaldırıldığında yalnızca o dersin kayıtları silinmeli;
     * üst ders, diğer bağlı dersler ve derslik kayıtları korunmalı. Aynı program/yarıyılda kalan ders varsa
     * program kaydı ona devredilmeli. Başka sınav türündeki bağlantı etkilenmemeli.
     */
    public function testDetachingOneExamChildKeepsRestOfCombinedExam(): void
    {
        $otherProg = fn() => $this->insert('programs', ['name' => 'Exam Prog ' . rand(1000, 9999), 'department_id' => $this->deptId, 'active' => 1]);
        $lessonIn = fn(int $progId, string $name) => $this->insert('lessons', [
            'name' => $name, 'code' => 'TRD' . rand(1000, 9999), 'hours' => 2, 'department_id' => $this->deptId,
            'program_id' => $progId, 'building_id' => $this->buildingId,
            'classroom_type' => ClassroomType::CLASSROOM->value, 'semester_no' => 1, 'type' => 1,
        ]);
        $bankProg = $otherProg();
        $accProg = $otherProg();
        $bankChild = $lessonIn($bankProg, 'Türk Dili (Bankacılık)');
        $accChild = $lessonIn($accProg, 'Türk Dili (Muhasebe)');
        $sameProgChild = $this->insertExtraLesson('Türk Dili (Aynı Program)');
        foreach ([$bankChild, $accChild, $sameProgChild] as $child) {
            foreach (['final-exam', 'midterm-exam'] as $type) {
                $this->insert('lesson_combinations', [
                    'parent_lesson_id' => $this->lessonId, 'child_lesson_id' => $child, 'type' => $type,
                    'semester' => 'Güz', 'academic_year' => '2025 - 2026',
                ]);
            }
        }

        $dto = $this->makeExamDto($this->lessonId, 2, '10:00:00', '11:00:00');
        $dto = ScheduleItemDTO::fromArray(array_merge($dto->toArray(), [
            'detail' => ['assignments' => [['classroom_id' => $this->classroomId, 'observers' => [['id' => $this->lecturerId, 'name' => 'Exam Lecturer']]]]],
        ]));
        $this->service->saveExamScheduleItems([$dto]);

        $itemsOf = function (string $ownerType, int $ownerId, ?int $semesterNo = null): array {
            $filters = ['owner_type' => $ownerType, 'owner_id' => $ownerId, 'type' => 'final-exam', 'semester' => 'Güz', 'academic_year' => '2025 - 2026'];
            if ($semesterNo !== null) {
                $filters['semester_no'] = $semesterNo;
            }
            $schedule = (new \App\Models\Schedule())->get()->where($filters)->first();
            return $schedule ? (new ScheduleItem())->get()->where(['schedule_id' => $schedule->id])->all() : [];
        };
        $this->assertCount(1, $itemsOf(OwnerType::LESSON->value, $bankChild));
        $this->assertCount(1, $itemsOf(OwnerType::PROGRAM->value, $bankProg, 1));
        $classroomCount = count($itemsOf(OwnerType::CLASSROOM->value, $this->classroomId));
        $this->assertGreaterThan(0, $classroomCount);

        $lessonService = new \App\Services\LessonService();
        $deleteDto = fn(int $id) => new \App\DTOs\DeleteCombineLessonDTO($id, 'exam', 'Güz', '2025 - 2026', \App\Enums\ExamType::FINAL);

        // Bankacılık dersinin final bağı kaldırılır: yalnızca onun kayıtları gider
        $lessonService->deleteExamParentLesson($deleteDto($bankChild));
        $this->assertSame([], $itemsOf(OwnerType::LESSON->value, $bankChild));
        $this->assertSame([], $itemsOf(OwnerType::PROGRAM->value, $bankProg, 1));
        $this->assertCount(1, $itemsOf(OwnerType::LESSON->value, $this->lessonId), 'Üst dersin sınavı korunmalı');
        $this->assertCount(1, $itemsOf(OwnerType::LESSON->value, $accChild), 'Diğer bağlı dersin sınavı korunmalı');
        $this->assertCount(1, $itemsOf(OwnerType::PROGRAM->value, $accProg, 1));
        $this->assertCount($classroomCount, $itemsOf(OwnerType::CLASSROOM->value, $this->classroomId), 'Derslik kaydı korunmalı');

        // Aynı program/yarıyıldaki dersin bağı kaldırılırsa program kaydı kalan derse devredilir
        $lessonService->deleteExamParentLesson($deleteDto($sameProgChild));
        $this->assertSame([], $itemsOf(OwnerType::LESSON->value, $sameProgChild));
        $programItems = $itemsOf(OwnerType::PROGRAM->value, $this->progId, 1);
        $this->assertCount(1, $programItems);
        $this->assertSame($this->lessonId, (int) $programItems[0]->data[0]['lesson_id']);

        // Ara sınav bağlantıları etkilenmez
        $midtermLinks = (new \App\Models\LessonCombination())->get()->where([
            'parent_lesson_id' => $this->lessonId, 'type' => 'midterm-exam', 'semester' => 'Güz', 'academic_year' => '2025 - 2026',
        ])->all();
        $this->assertCount(3, $midtermLinks);
    }

    private function finalItemsOf(string $ownerType, int $ownerId, ?int $semesterNo = null): array
    {
        $filters = ['owner_type' => $ownerType, 'owner_id' => $ownerId, 'type' => 'final-exam', 'semester' => 'Güz', 'academic_year' => '2025 - 2026'];
        if ($semesterNo !== null) {
            $filters['semester_no'] = $semesterNo;
        }
        $schedule = (new \App\Models\Schedule())->get()->where($filters)->first();
        return $schedule ? (new ScheduleItem())->get()->where(['schedule_id' => $schedule->id])->all() : [];
    }

    private function examParentOf(int $childId, string $type = 'final-exam'): ?int
    {
        $link = (new \App\Models\LessonCombination())->get()->where([
            'child_lesson_id' => $childId, 'type' => $type, 'semester' => 'Güz', 'academic_year' => '2025 - 2026',
        ])->first();
        return $link ? (int) $link->parent_lesson_id : null;
    }

    /**
     * Üst dersin üst dersi olamaz: başka derse bağlı bir derse bağlanan ders kök derse bağlanır ve uyarı döner.
     * Bağlanan dersin alt dersleri de köke taşınır ve kök dersin sınavı hepsine kopyalanır.
     */
    public function testCombineExamRedirectsToRootAndMovesGrandChildren(): void
    {
        $middle = $this->insertExtraLesson('Orta Ders');
        $newChild = $this->insertExtraLesson('Yeni Ders');
        $grandChild = $this->insertExtraLesson('Torun Ders');
        $this->insert('lesson_combinations', ['parent_lesson_id' => $this->lessonId, 'child_lesson_id' => $middle, 'type' => 'final-exam', 'semester' => 'Güz', 'academic_year' => '2025 - 2026']);
        $this->insert('lesson_combinations', ['parent_lesson_id' => $newChild, 'child_lesson_id' => $grandChild, 'type' => 'final-exam', 'semester' => 'Güz', 'academic_year' => '2025 - 2026']);

        $this->service->saveExamScheduleItems([$this->makeExamDto($this->lessonId, 2, '10:00:00', '11:00:00')]);

        $warnings = (new \App\Services\LessonService())->combineExamLesson(new \App\DTOs\CombineExamLessonDTO(
            $middle, $newChild, \App\Enums\ExamType::FINAL, 'Güz', '2025 - 2026'
        ));

        $this->assertSame($this->lessonId, $this->examParentOf($newChild), 'Kök derse bağlanmalı');
        $this->assertSame($this->lessonId, $this->examParentOf($grandChild), 'Alt ders de köke taşınmalı');
        $this->assertCount(2, $warnings);
        $this->assertStringContainsString('Orta Ders', $warnings[0]);
        $this->assertStringContainsString('Torun Ders', $warnings[1]);
        $this->assertCount(1, $this->finalItemsOf(OwnerType::LESSON->value, $newChild));
        $this->assertCount(1, $this->finalItemsOf(OwnerType::LESSON->value, $grandChild), 'Taşınan alt derse kök dersin sınavı kopyalanmalı');
        $this->assertNull($this->examParentOf($newChild, 'midterm-exam'), 'Diğer sınav türü etkilenmemeli');
    }

    /**
     * Alt ders bu türde başka bir köke bağlıysa hata mesajı mevcut kökü ve çözümü (kökü bağlamak) söylemeli;
     * aynı köke zaten bağlıysa "zaten birleştirilmiş" denmeli. Bağlar değişmemeli.
     */
    public function testCombineExamWithAlreadyLinkedChildExplainsCurrentRoot(): void
    {
        $otherRoot = $this->insertExtraLesson('Diğer Kök');
        $child = $this->insertExtraLesson('Bağlı Ders');
        $sibling = $this->insertExtraLesson('Kardeş Ders');
        $this->insert('lesson_combinations', ['parent_lesson_id' => $otherRoot, 'child_lesson_id' => $child, 'type' => 'final-exam', 'semester' => 'Güz', 'academic_year' => '2025 - 2026']);
        $this->insert('lesson_combinations', ['parent_lesson_id' => $this->lessonId, 'child_lesson_id' => $sibling, 'type' => 'final-exam', 'semester' => 'Güz', 'academic_year' => '2025 - 2026']);
        $combine = fn(int $parent, int $c) => (new \App\Services\LessonService())->combineExamLesson(
            new \App\DTOs\CombineExamLessonDTO($parent, $c, \App\Enums\ExamType::FINAL, 'Güz', '2025 - 2026')
        );

        try {
            $combine($this->lessonId, $child);
            $this->fail('Başka köke bağlı ders bağlanamamalı');
        } catch (\Exception $e) {
            $this->assertStringContainsString('Diğer Kök', $e->getMessage());
            $this->assertStringContainsString('dersini bağlayın', $e->getMessage());
        }
        $this->assertSame($otherRoot, $this->examParentOf($child));

        // Aynı köke bağlı başka bir derse (kök yönlendirmesiyle aynı sınav) bağlanmak istenirse: zaten birleştirilmiş
        $secondSibling = $this->insertExtraLesson('İkinci Kardeş');
        $this->insert('lesson_combinations', ['parent_lesson_id' => $this->lessonId, 'child_lesson_id' => $secondSibling, 'type' => 'final-exam', 'semester' => 'Güz', 'academic_year' => '2025 - 2026']);
        try {
            $combine($secondSibling, $sibling);
            $this->fail('Aynı köke bağlı ders yeniden bağlanamamalı');
        } catch (\Exception $e) {
            $this->assertStringContainsString('zaten', $e->getMessage());
            $this->assertStringContainsString('birleştirilmiş', $e->getMessage());
        }
        $this->assertSame($this->lessonId, $this->examParentOf($sibling));
    }

    /**
     * Bağlanan dersin program takviminde aynı saatte birleşik sınavla ilgisi olmayan bir dersin sınavı varsa
     * kayıt sessizce atlanmamalı; birleştirme açıklayıcı hatayla reddedilmeli.
     */
    public function testCombineExamRejectsWhenChildProgramHasOtherExamAtSameTime(): void
    {
        $otherScheduleId = $this->insertProgramSchedule(2);
        $child = $this->insertExtraLesson('Bağlanacak Ders', 2);
        $other = $this->insertExtraLesson('Aynı Saatte Sınavı Olan Ders', 2);
        $this->service->saveExamScheduleItems([$this->makeExamDto($this->lessonId, 2, '10:00:00', '11:00:00')]);
        $this->service->saveExamScheduleItems([$this->makeExamDto($other, 2, '10:00:00', '11:00:00', null, $otherScheduleId)]);

        try {
            (new \App\Services\LessonService())->combineExamLesson(new \App\DTOs\CombineExamLessonDTO(
                $this->lessonId, $child, \App\Enums\ExamType::FINAL, 'Güz', '2025 - 2026'
            ));
            $this->fail('Çakışan sınav varken birleştirme reddedilmeli');
        } catch (\Exception $e) {
            // İşlem Database::transaction içinde olduğundan canlıda bağ ve kayıtlar geri alınır
            // (testte dış transaction test sınıfına ait olduğu için geri alma burada doğrulanamaz).
            $this->assertStringContainsString('Aynı Saatte Sınavı Olan Ders', $e->getMessage());
            $this->assertStringContainsString('çakışıyor', $e->getMessage());
        }
    }

    /**
     * Ders bağı kaldırılınca sınav bağı ve birleşik sınav programı korunmalı.
     */
    public function testDeletingLessonLinkKeepsCombinedExam(): void
    {
        $child = $this->insertExtraLesson('Bağlı Ders');
        foreach (['lesson', 'final-exam'] as $type) {
            $this->insert('lesson_combinations', ['parent_lesson_id' => $this->lessonId, 'child_lesson_id' => $child, 'type' => $type, 'semester' => 'Güz', 'academic_year' => '2025 - 2026']);
        }
        $this->service->saveExamScheduleItems([$this->makeExamDto($this->lessonId, 2, '10:00:00', '11:00:00')]);
        $this->assertCount(1, $this->finalItemsOf(OwnerType::LESSON->value, $child));

        (new \App\Services\LessonService())->deleteParentLesson(new \App\DTOs\DeleteCombineLessonDTO($child, 'lesson', 'Güz', '2025 - 2026'));

        $this->assertSame($this->lessonId, $this->examParentOf($child));
        $this->assertCount(1, $this->finalItemsOf(OwnerType::LESSON->value, $child), 'Alt dersin sınavı korunmalı');
        $this->assertCount(1, $this->finalItemsOf(OwnerType::LESSON->value, $this->lessonId), 'Üst dersin sınavı korunmalı');
    }

    /**
     * Birleşik sınavın alt dersi silinince üst dersin sınavı korunmalı.
     */
    public function testDeletingExamChildLessonKeepsParentExam(): void
    {
        $child = $this->insertExtraLesson('Silinecek Ders');
        $this->insert('lesson_combinations', ['parent_lesson_id' => $this->lessonId, 'child_lesson_id' => $child, 'type' => 'final-exam', 'semester' => 'Güz', 'academic_year' => '2025 - 2026']);
        $this->service->saveExamScheduleItems([$this->makeExamDto($this->lessonId, 2, '10:00:00', '11:00:00')]);

        (new \App\Services\LessonService())->deleteLesson((new \App\Models\Lesson())->find($child));

        $this->assertCount(1, $this->finalItemsOf(OwnerType::LESSON->value, $this->lessonId));
        $this->assertCount(1, $this->finalItemsOf(OwnerType::PROGRAM->value, $this->progId, 1));
    }

    /**
     * Birleşik sınavın bir alt dersi silinince üst ders ve diğer alt derslerin sınavı korunmalı;
     * kök (üst) ders silinince ise alt derslerin sınavı da silinmeli (#140).
     */
    public function testDeletingExamChildKeepsOthersButDeletingRootRemovesChildExams(): void
    {
        $otherProg = $this->insert('programs', ['name' => 'Exam Prog ' . rand(1000, 9999), 'department_id' => $this->deptId, 'active' => 1]);
        $childIn = fn(int $progId, string $name) => $this->insert('lessons', [
            'name' => $name, 'code' => 'CHD' . rand(1000, 9999), 'hours' => 2, 'department_id' => $this->deptId,
            'program_id' => $progId, 'building_id' => $this->buildingId,
            'classroom_type' => ClassroomType::CLASSROOM->value, 'semester_no' => 1, 'type' => 1,
        ]);
        $deletedChild = $childIn($otherProg, 'Silinecek Alt Ders');
        $keptChild = $childIn($otherProg, 'Kalan Alt Ders');
        foreach ([$deletedChild, $keptChild] as $child) {
            $this->insert('lesson_combinations', ['parent_lesson_id' => $this->lessonId, 'child_lesson_id' => $child, 'type' => 'final-exam', 'semester' => 'Güz', 'academic_year' => '2025 - 2026']);
        }
        $this->service->saveExamScheduleItems([$this->makeExamDto($this->lessonId, 2, '10:00:00', '11:00:00')]);
        $this->assertCount(1, $this->finalItemsOf(OwnerType::LESSON->value, $keptChild));

        $lessonService = new \App\Services\LessonService();
        $lessonService->deleteLesson((new \App\Models\Lesson())->find($deletedChild));

        $this->assertCount(1, $this->finalItemsOf(OwnerType::LESSON->value, $this->lessonId), 'Üst dersin sınavı korunmalı');
        $this->assertCount(1, $this->finalItemsOf(OwnerType::LESSON->value, $keptChild), 'Diğer alt dersin sınavı korunmalı');
        $this->assertCount(1, $this->finalItemsOf(OwnerType::PROGRAM->value, $otherProg, 1), 'Ortak program kaydı kalan derse devredilmeli');

        // Kök ders silinince alt derslerin sınavı da silinir
        $lessonService->deleteLesson((new \App\Models\Lesson())->find($this->lessonId));

        $this->assertSame([], $this->finalItemsOf(OwnerType::LESSON->value, $keptChild), 'Kök silinince alt dersin sınavı silinmeli');
        $this->assertSame([], $this->finalItemsOf(OwnerType::PROGRAM->value, $otherProg, 1));
    }

    private function combineFinalAndMakeup(int $child): array
    {
        return (new \App\Services\LessonService())->combineExamLessons(\App\DTOs\CombineExamLessonDTO::fromArray([
            'parent_lesson_id' => $this->lessonId, 'child_lesson_id' => $child, 'exam_type' => 'final-exam',
            'semester' => 'Güz', 'academic_year' => '2025 - 2026', 'also_makeup' => true,
        ]));
    }

    private function insertMakeupSchedule(): int
    {
        return $this->insert('schedules', [
            'type' => 'makeup-exam', 'owner_type' => OwnerType::PROGRAM->value, 'owner_id' => $this->progId, 'semester_no' => 1,
            'semester' => 'Güz', 'academic_year' => '2025 - 2026', 'is_published' => 0,
        ]);
    }

    private function makeupSlots(int $lessonId): array
    {
        return array_column(\App\Models\Lesson::examSlotsOf(
            (new \App\Models\Lesson())->find($lessonId)->getExamItems('makeup-exam', 'Güz', '2025 - 2026', [$lessonId])
        ), 'start_time');
    }

    /** Final birleştirilirken bütünleme de bağlanır; iki dersin de programı varsa üst dersinki kalır. */
    public function testCombineFinalAlsoCombinesMakeupAndKeepsParentExam(): void
    {
        $child = $this->insertExtraLesson('Bağlanan Ders');
        $makeup = $this->insertMakeupSchedule();
        $this->service->saveExamScheduleItems([$this->makeExamDto($this->lessonId, 2, '10:00:00', '11:00:00', null, $makeup)]);
        $this->service->saveExamScheduleItems([$this->makeExamDto($child, 3, '13:00:00', '14:00:00', null, $makeup)]);

        $result = $this->combineFinalAndMakeup($child);

        $this->assertSame([ExamType::FINAL, ExamType::MAKEUP], $result['combined']);
        $this->assertSame($this->lessonId, $this->examParentOf($child));
        $this->assertSame($this->lessonId, $this->examParentOf($child, 'makeup-exam'));
        $this->assertNull($this->examParentOf($child, 'midterm-exam'));
        $this->assertSame(['10:00'], $this->makeupSlots($child));
        $this->assertSame(['10:00'], $this->makeupSlots($this->lessonId));
        $this->assertCount(1, $result['warnings']);
        $this->assertStringContainsString('13:00 sınavı kaldırıldı', $result['warnings'][0]);
    }

    /** Toplu taşıma komutu yalnızca bütünlemede aynı üst derse bağlı olmayan final bağlarını bulmalı. */
    public function testFindFinalLinksWithoutSameMakeupLink(): void
    {
        $link = fn(int $parent, int $child, string $type) => $this->insert('lesson_combinations', [
            'parent_lesson_id' => $parent, 'child_lesson_id' => $child, 'type' => $type, 'semester' => 'Güz', 'academic_year' => '2098 - 2099',
        ]);
        [$missing, $same, $different, $other] = array_map(fn(string $n) => $this->insertExtraLesson($n), ['Eksik', 'Aynı', 'Farklı', 'Başka Üst']);
        foreach ([$missing, $same, $different] as $child) {
            $link($this->lessonId, $child, 'final-exam');
        }
        $link($this->lessonId, $same, 'makeup-exam');
        $link($other, $different, 'makeup-exam');

        $this->assertSame(
            [$missing => null, $different => $other],
            array_column((new \App\Repositories\LessonCombinationRepository())->findFinalLinksWithoutSameMakeupLink('Güz', '2098 - 2099'), 'makeup_parent_id', 'child_lesson_id')
        );
    }

    /** Aynı programdaki birleşik sınavın program kaydı yeniden kaydedilince de üst ders adına kalır. */
    public function testJointExamProgramItemBelongsToParentLesson(): void
    {
        $this->combineFinalAndMakeup($this->insertExtraLesson('Bağlanan Ders'));
        $this->service->saveExamScheduleItems([$this->makeExamDto($this->lessonId, 2, '10:00:00', '11:00:00')]);

        $items = $this->finalItemsOf(OwnerType::PROGRAM->value, $this->progId, 1);
        $this->assertCount(1, $items);
        $this->assertSame($this->lessonId, (int) $items[0]->data[0]['lesson_id']);
    }

    public function testCombineFinalWithoutMakeupOptionLeavesMakeupSeparate(): void
    {
        $child = $this->insertExtraLesson('Bağlanan Ders');
        $result = (new \App\Services\LessonService())->combineExamLessons(new \App\DTOs\CombineExamLessonDTO(
            $this->lessonId, $child, ExamType::FINAL, 'Güz', '2025 - 2026'
        ));
        $this->assertSame([ExamType::FINAL], $result['combined']);
        $this->assertNull($this->examParentOf($child, 'makeup-exam'));
    }

    /** Üst dersin sınavı yoksa bağlanan dersinki yine kaldırılır; kullanıcı hangi sınavın kalktığını öğrenir. */
    public function testCombineWarnsWhenOnlyChildHadExam(): void
    {
        $child = $this->insertExtraLesson('Bağlanan Ders');
        $this->service->saveExamScheduleItems([$this->makeExamDto($child, 3, '13:00:00', '14:00:00', null, $this->insertMakeupSchedule())]);

        $result = $this->combineFinalAndMakeup($child);

        $this->assertSame([], $this->makeupSlots($child));
        $this->assertStringContainsString('yeniden yerleştirin', implode(' ', $result['warnings']));
    }

    /** Bütünlemedeki engel final birleştirmesini bozmaz, uyarı olur. */
    public function testMakeupFailureKeepsFinalCombination(): void
    {
        $child = $this->insertExtraLesson('Bağlanan Ders');
        $other = $this->insertExtraLesson('Başka Üst Ders');
        $this->insert('lesson_combinations', ['parent_lesson_id' => $other, 'child_lesson_id' => $child, 'type' => 'makeup-exam', 'semester' => 'Güz', 'academic_year' => '2025 - 2026']);

        $result = $this->combineFinalAndMakeup($child);

        $this->assertSame([ExamType::FINAL], $result['combined']);
        $this->assertSame($this->lessonId, $this->examParentOf($child));
        $this->assertSame($other, $this->examParentOf($child, 'makeup-exam'));
        $this->assertStringContainsString('Başka Üst Ders', $result['warnings'][0]);
    }

    /** Bağlanan dersin kilitli sınavı silinemez; iki sınav birden kalmasın diye birleştirme reddedilir. */
    public function testCombineRejectsLockedChildExam(): void
    {
        $child = $this->insertExtraLesson('Kilitli Ders');
        $dto = $this->makeExamDto($child, 3, '13:00:00', '14:00:00');
        $this->service->saveExamScheduleItems([ScheduleItemDTO::fromArray(array_merge($dto->toArray(), ['detail' => ['is_locked' => true]]))]);

        $this->expectExceptionMessage('Kilitli');
        (new \App\Services\LessonService())->combineExamLesson(new \App\DTOs\CombineExamLessonDTO(
            $this->lessonId, $child, ExamType::FINAL, 'Güz', '2025 - 2026'
        ));
    }

    /** Yarım kalan sınavın kalanı başka saate konunca uyarılır; yerinde düzenleme ve taşıma uyarı vermez. */
    public function testSplitExamWarnsOnlyForDifferentTime(): void
    {
        $this->getDb()->exec("UPDATE lessons SET size = 80 WHERE id = {$this->lessonId}");
        $this->saveFinalWithClassroom($this->lessonId);
        $rules = new ExamWarningService([new \App\Services\Schedule\ExamRules\SplitExamRule()]);
        $other = $this->makeExamDto($this->lessonId, 1, '09:00:00', '10:00:00');

        $lesson = (new \App\Models\Lesson())->find($this->lessonId);
        $this->assertFalse($lesson->IsScheduleComplete('final-exam', 'Güz', '2025 - 2026'));
        $this->assertSame([['week_index' => 0, 'day_index' => 3, 'start_time' => '13:00']], $lesson->exam_slots);

        $warnings = $rules->check([$other]);
        $this->assertCount(1, $warnings);
        $this->assertStringContainsString('13:00', $warnings[0]);

        $itemId = (int) $this->finalItemsOf(OwnerType::PROGRAM->value, $this->progId, 1)[0]->id;
        $existing = $this->makeExamDto($this->lessonId, 3, '13:00:00', '14:00:00', $itemId);
        $this->assertSame([], $rules->check([$existing], [$existing]), 'Yerinde düzenleme');
        $this->assertSame([], $rules->check([$other], [$existing]), 'Tek oturumun taşınması');
    }

    /** @return int[] [grup A id, grup B id] */
    private function insertGroupPair(string $name, int $progId = 0): array
    {
        $code = 'GRP' . rand(10000, 99999);
        $ids = [];
        foreach ([1, 2] as $groupNo) {
            $ids[] = $this->insert('lessons', [
                'name' => $name, 'code' => $code, 'group_no' => $groupNo, 'hours' => 2, 'size' => 20,
                'department_id' => $this->deptId, 'program_id' => $progId ?: $this->progId, 'building_id' => $this->buildingId,
                'classroom_type' => ClassroomType::CLASSROOM->value, 'semester_no' => 1, 'type' => 1,
            ]);
        }
        return $ids;
    }

    private function saveFinalWithClassroom(int $lessonId): void
    {
        $dto = $this->makeExamDto($lessonId, 3, '13:00:00', '14:00:00');
        $this->service->saveExamScheduleItems([ScheduleItemDTO::fromArray(array_merge($dto->toArray(), [
            'detail' => ['assignments' => [['classroom_id' => $this->classroomId, 'observers' => [['id' => $this->lecturerId, 'name' => 'Exam Lecturer']]]]],
        ]))]);
    }

    /** Derslik/gözetmen dahil tüm final kayıtlarının data'sı geçerli (silinmemiş) dersleri göstermeli. */
    private function assertNoDanglingFinalItems(int $deletedLessonId): void
    {
        foreach ([OwnerType::CLASSROOM->value => $this->classroomId, OwnerType::USER->value => $this->lecturerId] as $ownerType => $ownerId) {
            foreach ($this->finalItemsOf($ownerType, $ownerId) as $item) {
                $this->assertNotSame($deletedLessonId, (int) $item->data[0]['lesson_id'], "$ownerType kaydı silinen dersi göstermemeli");
            }
        }
    }

    /** Gruplu dersin 2. grubu silinince 1. grubun sınavı korunmalı. */
    public function testDeletingSecondGroupKeepsFirstGroupExam(): void
    {
        [$groupA, $groupB] = $this->insertGroupPair('Gruplu Ders');
        $this->saveFinalWithClassroom($groupA);
        $this->assertCount(1, $this->finalItemsOf(OwnerType::LESSON->value, $groupB));

        (new \App\Services\LessonService())->deleteLesson((new \App\Models\Lesson())->find($groupB));

        $this->assertCount(1, $this->finalItemsOf(OwnerType::LESSON->value, $groupA));
        $programItems = $this->finalItemsOf(OwnerType::PROGRAM->value, $this->progId, 1);
        $this->assertCount(1, $programItems);
        $this->assertSame($groupA, (int) $programItems[0]->data[0]['lesson_id']);
        $this->assertNotEmpty($this->finalItemsOf(OwnerType::CLASSROOM->value, $this->classroomId), 'Derslik kaydı korunmalı');
        $this->assertNoDanglingFinalItems($groupB);
    }

    /** Birleşik sınava bağlı gruplu dersin 1. grubu silinince bağlantı 2. gruba geçmeli, sınav korunmalı. */
    public function testDeletingLinkedFirstGroupMovesLinkToNextGroup(): void
    {
        $otherProg = $this->insert('programs', ['name' => 'Exam Prog ' . rand(1000, 9999), 'department_id' => $this->deptId, 'active' => 1]);
        [$groupA, $groupB] = $this->insertGroupPair('Bağlı Gruplu Ders', $otherProg);
        $this->insert('lesson_combinations', ['parent_lesson_id' => $this->lessonId, 'child_lesson_id' => $groupA, 'type' => 'final-exam', 'semester' => 'Güz', 'academic_year' => '2025 - 2026']);
        $this->saveFinalWithClassroom($this->lessonId);
        $this->assertCount(1, $this->finalItemsOf(OwnerType::LESSON->value, $groupB));

        (new \App\Services\LessonService())->deleteLesson((new \App\Models\Lesson())->find($groupA));

        $this->assertSame($this->lessonId, $this->examParentOf($groupB), 'Bağlantı 2. gruba devredilmeli');
        $this->assertCount(1, $this->finalItemsOf(OwnerType::LESSON->value, $groupB));
        $this->assertCount(1, $this->finalItemsOf(OwnerType::LESSON->value, $this->lessonId));
        $otherProgItems = $this->finalItemsOf(OwnerType::PROGRAM->value, $otherProg, 1);
        $this->assertCount(1, $otherProgItems);
        $this->assertSame($groupB, (int) $otherProgItems[0]->data[0]['lesson_id']);
        $this->assertNoDanglingFinalItems($groupA);
    }

    /** Birleşik sınavın kökü gruplu ise 1. grup silinince kökler 2. gruba geçmeli; bağlı ders ve derslik korunmalı. */
    public function testDeletingRootFirstGroupMovesChildrenToNextGroup(): void
    {
        [$groupA, $groupB] = $this->insertGroupPair('Kök Gruplu Ders');
        $child = $this->insertExtraLesson('Bağlı Ders');
        $this->insert('lesson_combinations', ['parent_lesson_id' => $groupA, 'child_lesson_id' => $child, 'type' => 'final-exam', 'semester' => 'Güz', 'academic_year' => '2025 - 2026']);
        $this->saveFinalWithClassroom($groupA);

        (new \App\Services\LessonService())->deleteLesson((new \App\Models\Lesson())->find($groupA));

        $this->assertSame($groupB, $this->examParentOf($child), 'Alt ders 2. gruba bağlanmalı');
        $this->assertCount(1, $this->finalItemsOf(OwnerType::LESSON->value, $groupB));
        $this->assertCount(1, $this->finalItemsOf(OwnerType::LESSON->value, $child));
        $this->assertNotEmpty($this->finalItemsOf(OwnerType::CLASSROOM->value, $this->classroomId));
        $this->assertNoDanglingFinalItems($groupA);
    }

    /** #2: Birleşik sınavın alt dersi başka derse aktarılarak (merge) silinirken birleşik sınav korunmalı. */
    public function testMergingExamChildIntoConflictingKeepsCombinedExam(): void
    {
        $source = $this->insertExtraLesson('Kaynak Ders');
        $conflicting = $this->insertExtraLesson('Çakışan Ders');
        $this->insert('lesson_combinations', ['parent_lesson_id' => $this->lessonId, 'child_lesson_id' => $source, 'type' => 'final-exam', 'semester' => 'Güz', 'academic_year' => '2025 - 2026']);
        $this->saveFinalWithClassroom($this->lessonId);

        $merge = new \ReflectionMethod(\App\Services\LessonService::class, 'mergeSourceIntoConflicting');
        $merge->invoke(new \App\Services\LessonService(), (new \App\Models\Lesson())->find($source), (new \App\Models\Lesson())->find($conflicting));

        $this->assertCount(1, $this->finalItemsOf(OwnerType::LESSON->value, $this->lessonId), 'Üst dersin sınavı korunmalı');
        $this->assertCount(1, $this->finalItemsOf(OwnerType::PROGRAM->value, $this->progId, 1));
        $this->assertNotEmpty($this->finalItemsOf(OwnerType::CLASSROOM->value, $this->classroomId), 'Derslik kaydı korunmalı');
        $this->assertNoDanglingFinalItems($source);
    }

    /** #3: Ders birleştirmede sınav bağları ilk gruplar arasında ve kök derse kurulmalı. */
    public function testCombineLessonUsesFirstGroupsForExamLinks(): void
    {
        $otherProg = $this->insert('programs', ['name' => 'Exam Prog ' . rand(1000, 9999), 'department_id' => $this->deptId, 'active' => 1]);
        [$parentA, $parentB] = $this->insertGroupPair('Üst Gruplu', $otherProg);
        [$childA, $childB] = $this->insertGroupPair('Alt Gruplu');
        // Üst dersin 1. grubu finalde Matematik 1'e bağlı
        $this->insert('lesson_combinations', ['parent_lesson_id' => $this->lessonId, 'child_lesson_id' => $parentA, 'type' => 'final-exam', 'semester' => 'Güz', 'academic_year' => '2025 - 2026']);

        $warnings = (new \App\Services\LessonService())->combineLesson(new \App\DTOs\CombineLessonDTO(
            parentId: $parentB, childId: $childB, itemsToRemove: [], semester: 'Güz', academicYear: '2025 - 2026'
        ));

        $lessonLink = (new \App\Models\LessonCombination())->get()->where(['child_lesson_id' => $childB, 'type' => 'lesson'])->first();
        $this->assertSame($parentB, (int) $lessonLink->parent_lesson_id, 'Ders bağı seçilen gruplar arasında');
        $this->assertSame($this->lessonId, $this->examParentOf($childA), 'Final bağı ilk gruptan kök derse');
        $this->assertSame($parentA, $this->examParentOf($childA, 'midterm-exam'), 'Vize bağı ilk gruptan üst dersin ilk grubuna');
        $this->assertNull($this->examParentOf($childB), '2. gruba sınav bağı kurulmamalı');
        $this->assertCount(1, $warnings, 'Yalnızca final için köke yönlendirme uyarısı');
    }

    /** Aynı dersin iki grubu ders olarak birleştirilince sınav bağı kurulmamalı (sınavları zaten ortak). */
    public function testCombiningTwoGroupsOfSameLessonCreatesNoExamLink(): void
    {
        [$groupA, $groupB] = $this->insertGroupPair('Aynı Ders');
        (new \App\Services\LessonService())->combineLesson(new \App\DTOs\CombineLessonDTO(
            parentId: $groupA, childId: $groupB, itemsToRemove: [], semester: 'Güz', academicYear: '2025 - 2026'
        ));
        $examLinks = (new \App\Models\LessonCombination())->get()->where(['child_lesson_id' => ['in' => [$groupA, $groupB]], '!type' => 'lesson'])->all();
        $this->assertSame([], $examLinks);
    }

    /** #4: Kök (bağlı olmayan) ders için sınav bağı kaldırma isteği reddedilmeli, sınav bozulmamalı. */
    public function testDeletingExamLinkOfRootIsRejected(): void
    {
        $child = $this->insertExtraLesson('Bağlı Ders');
        $this->insert('lesson_combinations', ['parent_lesson_id' => $this->lessonId, 'child_lesson_id' => $child, 'type' => 'final-exam', 'semester' => 'Güz', 'academic_year' => '2025 - 2026']);
        $this->saveFinalWithClassroom($this->lessonId);

        try {
            (new \App\Services\LessonService())->deleteExamParentLesson(new \App\DTOs\DeleteCombineLessonDTO($this->lessonId, 'exam', 'Güz', '2025 - 2026', \App\Enums\ExamType::FINAL));
            $this->fail('Kök ders için bağ kaldırma reddedilmeliydi');
        } catch (\Exception $e) {
            $this->assertStringContainsString('bağlı değil', $e->getMessage());
        }
        $this->assertCount(1, $this->finalItemsOf(OwnerType::LESSON->value, $this->lessonId));
        $this->assertCount(1, $this->finalItemsOf(OwnerType::LESSON->value, $child));
        $this->assertSame($this->lessonId, $this->examParentOf($child));
    }

    /** #6: 2. grubun sayfasında 1. grubun sınav bağları gösterilmeli; kaldırma 1. grup id'si ile yapılır. */
    public function testExamCombinationsOfSecondGroupComeFromFirstGroup(): void
    {
        [$groupA, $groupB] = $this->insertGroupPair('Gruplu Ders');
        $this->insert('lesson_combinations', ['parent_lesson_id' => $this->lessonId, 'child_lesson_id' => $groupA, 'type' => 'final-exam', 'semester' => 'Güz', 'academic_year' => '2025 - 2026']);

        $combinations = (new \App\Repositories\LessonRepository())->getExamCombinationsByType($groupB, 'Güz', '2025 - 2026');

        $this->assertSame($groupA, $combinations['lessonId']);
        $this->assertArrayHasKey($this->lessonId, $combinations['parents']);
        $this->assertSame([\App\Enums\ExamType::FINAL], $combinations['parents'][$this->lessonId]['examTypes']);

        // 2. grubun id'si ile gönderilen kaldırma isteği 1. grubun bağını kaldırır
        (new \App\Services\LessonService())->deleteExamParentLesson(new \App\DTOs\DeleteCombineLessonDTO($groupB, 'exam', 'Güz', '2025 - 2026', \App\Enums\ExamType::FINAL));
        $this->assertNull($this->examParentOf($groupA));
    }

    /**
     * Sınav birleştirme modalındaki "Bağlı" işareti için: her aday dersin türe göre bağlı olduğu ders döner;
     * gruplu dersin 2. grubu ilk grubun bağını gösterir, bağı olmayan ders listede yer almaz.
     */
    public function testExamParentNamesByTypeIncludeGroupSiblings(): void
    {
        [$groupA, $groupB] = $this->insertGroupPair('Gruplu Ders');
        $unlinked = $this->insertExtraLesson('Bağsız Ders');
        $this->insert('lesson_combinations', ['parent_lesson_id' => $this->lessonId, 'child_lesson_id' => $groupA, 'type' => 'final-exam', 'semester' => 'Güz', 'academic_year' => '2025 - 2026']);

        $names = (new \App\Repositories\LessonRepository())->getExamParentNames([$groupA, $groupB, $unlinked], 'Güz', '2025 - 2026');

        $this->assertSame(['final-exam'], array_keys($names[$groupA]));
        $this->assertSame($names[$groupA], $names[$groupB], '2. grup ilk grubun bağını göstermeli');
        $this->assertArrayNotHasKey($unlinked, $names);
        $this->assertSame([], (new \App\Repositories\LessonRepository())->getExamParentNames([$groupA], 'Bahar', '2025 - 2026'), 'Başka dönemin bağı gelmemeli');
    }

    /** Test programının sınav takvimlerini verilen sınav türüne çevirir (setUp final sınavı oluşturur). */
    private function useExamType(ExamType $type): void
    {
        $this->getDb()->prepare("UPDATE schedules SET type = ? WHERE owner_type = 'program' AND owner_id = ?")
            ->execute([$type->value, $this->progId]);
    }

    /** Final sınavında aynı gün ikinci sınav uyarı üretir; vize ve bütünlemede üretmez. */
    public function testDailyExamLimitWarnsOnSecondFinalExamOfSameDay(): void
    {
        $lesson2 = $this->insertExtraLesson('Fizik');

        foreach ([ExamType::FINAL, ExamType::MIDTERM, ExamType::MAKEUP] as $i => $type) {
            $this->useExamType($type);
            // Her tür kendi gününde denenir
            $this->service->saveExamScheduleItems([$this->makeExamDto($this->lessonId, $i, '09:00:00', '10:00:00')]);
            $groups = $this->warnings->checkGrouped([$this->makeExamDto($lesson2, $i, '11:00:00', '12:00:00')]);

            if ($type !== ExamType::FINAL) {
                $this->assertSame([], $groups, $type->label());
                continue;
            }
            $this->assertCount(1, $groups);
            $this->assertStringContainsString('Final Sınavı döneminde bir günde en fazla 1 sınav', $groups[0]['messages'][0]);
            $this->assertStringContainsString('Final Sınavı için 1', $groups[0]['description']);
            // Aynı saatteki (birleşik/grup) sınav ve başka gün uyarı üretmez
            $this->assertSame([], $this->warnings->check([$this->makeExamDto($lesson2, $i, '09:00:00', '10:00:00')]));
            $this->assertSame([], $this->warnings->check([$this->makeExamDto($lesson2, $i + 1, '11:00:00', '12:00:00')]));
        }
    }

    public function testDailyExamLimitWarnsOnThirdExamOfSameDay(): void
    {
        $this->useExamType(ExamType::MIDTERM);
        $lesson2 = $this->insertExtraLesson('Fizik');
        $lesson3 = $this->insertExtraLesson('Kimya');

        $this->service->saveExamScheduleItems([$this->makeExamDto($this->lessonId, 1, '09:00:00', '10:00:00')]);
        $this->service->saveExamScheduleItems([$this->makeExamDto($lesson2, 1, '11:00:00', '12:00:00')]);

        // İkinci sınav sınırı aşmaz
        $this->assertSame([], $this->warnings->check([$this->makeExamDto($lesson2, 1, '11:00:00', '12:00:00')]));

        // Üçüncü sınav uyarı üretir
        $warnings = $this->warnings->check([$this->makeExamDto($lesson3, 1, '14:00:00', '15:00:00')]);
        $this->assertCount(1, $warnings);
        $this->assertStringContainsString('en fazla 2 sınav', $warnings[0]);

        // Başka güne eklemek uyarı üretmez
        $this->assertSame([], $this->warnings->check([$this->makeExamDto($lesson3, 2, '14:00:00', '15:00:00')]));
    }

    public function testWarningsAreGroupedByRuleWithTitleAndDescription(): void
    {
        $lesson2 = $this->insertExtraLesson('Fizik');
        $lesson3 = $this->insertExtraLesson('Kimya');
        $secondClassLesson = $this->insertExtraLesson('Fizik 2', 3);
        $secondClassSchedule = $this->insertProgramSchedule(3);
        $this->useExamType(ExamType::MIDTERM);

        $this->service->saveExamScheduleItems([$this->makeExamDto($this->lessonId, 1, '09:00:00', '10:00:00')]);
        $this->service->saveExamScheduleItems([$this->makeExamDto($lesson2, 1, '11:00:00', '12:00:00')]);

        // Üçüncü sınav yalnızca günlük sınır kuralını ihlal eder
        $groups = $this->warnings->checkGrouped([$this->makeExamDto($lesson3, 1, '14:00:00', '15:00:00')]);
        $this->assertCount(1, $groups);
        $this->assertSame('Günlük sınav sınırı aşılıyor', $groups[0]['title']);
        $this->assertNotSame('', $groups[0]['description']);
        $this->assertCount(1, $groups[0]['messages']);

        // 2. sınıf sınavı 1. sınıfla aynı saatte: yalnızca sınıf çakışması kuralı uyarır, ihlal etmeyen kurallar listeye girmez
        $overlapDto = $this->makeExamDto($secondClassLesson, 1, '09:00:00', '10:00:00', null, $secondClassSchedule);
        $groups = $this->warnings->checkGrouped([$overlapDto]);
        $this->assertCount(1, $groups);
        $this->assertSame('Farklı sınıf düzeylerinin sınavları çakışıyor', $groups[0]['title']);

        // Düz liste, gruplanmış mesajların birleşimidir
        $this->assertSame($groups[0]['messages'], $this->warnings->check([$overlapDto]));
        $this->assertSame([], $this->warnings->checkGrouped([$this->makeExamDto($lesson3, 2, '14:00:00', '15:00:00')]));
    }

    public function testDailyExamLimitCountsSameSlotOnce(): void
    {
        $this->useExamType(ExamType::MIDTERM);
        $lesson2 = $this->insertExtraLesson('Fizik');
        $lesson3 = $this->insertExtraLesson('Kimya');

        $this->service->saveExamScheduleItems([$this->makeExamDto($this->lessonId, 1, '09:00:00', '10:00:00')]);
        $this->service->saveExamScheduleItems([$this->makeExamDto($lesson2, 1, '11:00:00', '12:00:00')]);

        // Mevcut bir sınavla aynı saat dilimi (birleşik sınav/grup) yeni sınav sayılmaz
        $this->assertSame([], $this->warnings->check([$this->makeExamDto($lesson3, 1, '09:00:00', '10:00:00')]));
    }

    public function testDailyExamLimitIgnoresDeletedItemOnMove(): void
    {
        $this->useExamType(ExamType::MIDTERM);
        $lesson2 = $this->insertExtraLesson('Fizik');
        $this->service->saveExamScheduleItems([$this->makeExamDto($this->lessonId, 1, '09:00:00', '10:00:00')]);
        $this->service->saveExamScheduleItems([$this->makeExamDto($lesson2, 1, '11:00:00', '12:00:00')]);

        $existing = (new ScheduleItem())->get()->where([
            'schedule_id' => $this->programScheduleId,
            'day_index' => 1,
            'start_time' => '11:00:00',
        ])->first();

        // Aynı gün içinde sınavı başka saate taşımak sınırı aşmaz
        $warnings = $this->warnings->check(
            [$this->makeExamDto($lesson2, 1, '14:00:00', '15:00:00')],
            [$this->makeExamDto($lesson2, 1, '11:00:00', '12:00:00', (int) $existing->id)]
        );
        $this->assertSame([], $warnings);
    }

    /**
     * Gözetmenli bir sınav kaydeder; program, derslik ve iki gözetmenin user programlarına yansır.
     *
     * @return int İkinci gözetmenin ID'si
     */
    private function saveExamWithObservers(): int
    {
        $secondObserverId = $this->insert('users', [
            'name' => 'Gizli',
            'last_name' => 'Gozetmen',
            'mail' => 'hidden_obs_' . rand(1000, 9999) . '@test.com',
            'role' => 'lecturer',
            'department_id' => $this->deptId,
            'unit_id' => $this->unitId
        ]);

        $this->service->saveExamScheduleItems([ScheduleItemDTO::fromArray([
            'schedule_id' => $this->programScheduleId,
            'day_index' => 1,
            'week_index' => 0,
            'start_time' => '09:00:00',
            'end_time' => '10:00:00',
            'status' => 'single',
            'data' => [['lesson_id' => $this->lessonId]],
            'detail' => [
                'assignments' => [[
                    'classroom_id' => $this->classroomId,
                    'classroom_name' => 'Amfi Gizli',
                    'observers' => [
                        ['id' => $this->lecturerId, 'name' => 'Exam Lecturer'],
                        ['id' => $secondObserverId, 'name' => 'Gizli Gozetmen'],
                    ]
                ]]
            ]
        ])]);

        return $secondObserverId;
    }

    private function examFilter(string $ownerType, int $ownerId, ?int $semesterNo): array
    {
        // Dışa aktarım filtresiyle aynı: semester_no yalnızca program için eklenir
        $filter = [
            'owner_type' => $ownerType,
            'owner_id' => $ownerId,
            'semester' => 'Güz',
            'academic_year' => '2025 - 2026',
            'type' => 'final-exam',
        ];
        if ($semesterNo !== null) {
            $filter['semester_no'] = $semesterNo;
        }
        return $filter;
    }

    private function actAsAdmin(): void
    {
        $admin = new \App\Models\User();
        $admin->id = 1;
        $admin->role = 'admin';
        $ref = new \ReflectionClass(\App\Middlewares\AuthMiddleware::class);
        $ref->getProperty('currentUser')->setValue(null, $admin);
        $ref->getProperty('isResolved')->setValue(null, true);
    }

    public function testGuestExamScheduleHidesObserversButKeepsClassroom(): void
    {
        $secondObserverId = $this->saveExamWithObservers();
        // Dersin hocası gözetmenlerden farklı; misafir kartında gözetmen yerine o görünmeli
        $lessonLecturerId = $this->insert('users', [
            'name' => 'Ders',
            'last_name' => 'Hocasi',
            'mail' => 'lesson_lec_' . rand(1000, 9999) . '@test.com',
            'role' => 'lecturer',
            'department_id' => $this->deptId,
            'unit_id' => $this->unitId
        ]);
        $this->insert('lesson_assignments', [
            'lesson_id' => $this->lessonId,
            'lecturer_id' => $lessonLecturerId,
            'semester' => 'Güz',
            'academic_year' => '2025 - 2026'
        ]);
        $this->resetAuth();

        // Program: salon kalır, gözetmen isimleri silinir
        $program = $this->service->findScheduleWithItems($this->examFilter(OwnerType::PROGRAM->value, $this->progId, 1));
        $assignment = $program->items[0]->detail['assignments'][0];
        $this->assertSame('Amfi Gizli', $assignment['classroom_name']);
        $this->assertArrayNotHasKey('observers', $assignment);

        // Derslik: gözetmeni tutan lecturer_id ve gözetmen listesi temizlenir
        $classroom = $this->service->findScheduleWithItems($this->examFilter(OwnerType::CLASSROOM->value, $this->classroomId, null));
        $this->assertCount(1, $classroom->items);
        $this->assertNull($classroom->items[0]->data[0]['lecturer_id']);
        $this->assertArrayNotHasKey('observers', $classroom->items[0]->detail);

        // Hoca: kendi gözetmenlik görevi görünür (hoca programı yayınlanmadıkça misafir programı zaten göremez),
        // aynı sınavdaki diğer gözetmen bilgisi yer almaz
        $observer = $this->service->findScheduleWithItems($this->examFilter(OwnerType::USER->value, $secondObserverId, null));
        $this->assertCount(1, $observer->items);
        $this->assertSame('exam_assignment', $observer->items[0]->detail['reference_type']);
        $this->assertArrayNotHasKey('observers', $observer->items[0]->detail);

        // Ekran: misafir kartında gözetmen adı ve "Gözetmen atanmadı" yer almaz, salon görünür
        $html = \App\Helpers\ScheduleViewHelper::prepareScheduleCard(
            \App\DTOs\ScheduleFilterDTO::fromArray($this->examFilter(OwnerType::PROGRAM->value, $this->progId, 1)),
            true
        );
        $this->assertStringContainsString('Amfi Gizli', $html);
        $this->assertStringContainsString('Ders Hocasi', $html);
        $this->assertStringNotContainsString('Gizli Gozetmen', $html);
        $this->assertStringNotContainsString('Exam Lecturer', $html);
        $this->assertStringNotContainsString('Gözetmen atanmadı', $html);
    }

    public function testLoggedInExamScheduleKeepsObservers(): void
    {
        $secondObserverId = $this->saveExamWithObservers();
        $this->actAsAdmin();

        $program = $this->service->findScheduleWithItems($this->examFilter(OwnerType::PROGRAM->value, $this->progId, 1));
        $this->assertCount(2, $program->items[0]->detail['assignments'][0]['observers']);

        $classroom = $this->service->findScheduleWithItems($this->examFilter(OwnerType::CLASSROOM->value, $this->classroomId, null));
        $this->assertSame($this->lecturerId, (int)$classroom->items[0]->data[0]['lecturer_id']);

        $observer = $this->service->findScheduleWithItems($this->examFilter(OwnerType::USER->value, $secondObserverId, null));
        $this->assertCount(1, $observer->items);

        $html = \App\Helpers\ScheduleViewHelper::prepareScheduleCard(
            \App\DTOs\ScheduleFilterDTO::fromArray($this->examFilter(OwnerType::PROGRAM->value, $this->progId, 1)),
            true
        );
        $this->assertStringContainsString('Gizli Gozetmen', $html);
    }

    public function testGuestLecturerExamShowsOwnLessonOnlyAfterProgramPublished(): void
    {
        $this->saveExamWithObservers();
        $lessonLecturerId = $this->insert('users', [
            'name' => 'Yayin',
            'last_name' => 'Hocasi',
            'mail' => 'pub_lec_' . rand(1000, 9999) . '@test.com',
            'role' => 'lecturer',
            'department_id' => $this->deptId,
            'unit_id' => $this->unitId
        ]);
        $this->insert('lesson_assignments', [
            'lesson_id' => $this->lessonId,
            'lecturer_id' => $lessonLecturerId,
            'semester' => 'Güz',
            'academic_year' => '2025 - 2026'
        ]);
        $this->resetAuth();
        $filter = $this->examFilter(OwnerType::USER->value, $lessonLecturerId, null);

        // Ders programları yayınlanmaz; program programı yayınlanmadıkça misafir dersin sınavını görmez
        $this->assertSame([], $this->service->findScheduleWithItems($filter)->items);

        $this->getDb()->exec("UPDATE schedules SET is_published = 1 WHERE id = {$this->programScheduleId}");
        $items = $this->service->findScheduleWithItems($filter)->items;
        $this->assertCount(1, $items);
        $this->assertSame($this->lessonId, (int)$items[0]->data[0]['lesson_id']);
    }

    public function testGuestExamExportOptionOverrides(): void
    {
        $this->resetAuth();
        $this->assertSame(['show_observer' => false, 'show_program' => false], GuestScheduleVisibility::exportOptionOverrides('midterm-exam'));
        $this->assertSame([], GuestScheduleVisibility::exportOptionOverrides('lesson'));

        $this->actAsAdmin();
        $this->assertSame([], GuestScheduleVisibility::exportOptionOverrides('midterm-exam'));
    }
}
