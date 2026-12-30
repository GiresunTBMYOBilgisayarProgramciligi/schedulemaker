<?php

namespace Tests\Integration;

use App\DTOs\ScheduleItemDTO;
use App\Enums\ExamType;
use App\Helpers\TimeHelper;
use App\Models\Schedule;
use App\Repositories\ScheduleItemRepository;
use App\Services\Schedule\ExamScheduleService;
use Tests\BaseTestCase;
use function App\Helpers\getSettingValue;

/**
 * Sınav dönemi hafta ortasında başlayınca gün adı ile tarih uyuşmalı, dönemden önceki günlere sınav konmamalı.
 */
class ExamCalendarStartTest extends BaseTestCase
{
    private function setStart(string $date, int $maxDayIndex = 5): void
    {
        $this->getDb()->exec("DELETE FROM settings WHERE `group` = 'exam' AND `key` IN ('makeup_start_date', 'maxDayIndex')");
        $stmt = $this->getDb()->prepare("INSERT INTO settings (`key`, `value`, `type`, `group`) VALUES (?, ?, ?, 'exam')");
        $stmt->execute(['makeup_start_date', $date, 'string']);
        $stmt->execute(['maxDayIndex', (string) $maxDayIndex, 'integer']);
    }

    public function testTuesdayStartKeepsWeekdayNamesAndClosesMonday(): void
    {
        $this->setStart('2027-01-19');

        $this->assertSame('2027-01-18', ExamType::MAKEUP->firstMonday()->format('Y-m-d'));
        $this->assertSame(1, ExamType::MAKEUP->closedDays());
        $this->assertSame('19.01.2027 Salı 10:00', TimeHelper::examSlotLabel('makeup-exam', ['week_index' => 0, 'day_index' => 1, 'start_time' => '10:00:00']));
    }

    public function testMondayStartClosesNothing(): void
    {
        $this->setStart('2027-01-18');

        $this->assertSame('2027-01-18', ExamType::MAKEUP->firstMonday()->format('Y-m-d'));
        $this->assertSame(0, ExamType::MAKEUP->closedDays());
    }

    public function testStartOnDayWithoutColumnMovesToNextMonday(): void
    {
        $this->setStart('2027-01-24');

        $this->assertSame('2027-01-25', ExamType::MAKEUP->firstMonday()->format('Y-m-d'));
        $this->assertSame(0, ExamType::MAKEUP->closedDays());
    }

    public function testExamCannotBeSavedBeforePeriodStarts(): void
    {
        $this->setStart('2027-01-19');
        [$scheduleId, $lessonId] = $this->insertProgramWithLesson(getSettingValue('semester'), getSettingValue('academic_year'));
        $dto = fn(int $day) => ScheduleItemDTO::fromArray([
            'schedule_id' => $scheduleId, 'day_index' => $day, 'week_index' => 0, 'start_time' => '10:00:00', 'end_time' => '10:30:00',
            'status' => 'single', 'data' => [['lesson_id' => $lessonId]],
        ]);

        $this->assertNotEmpty((new ExamScheduleService())->saveExamScheduleItems([$dto(1)]));
        $this->expectExceptionMessage('Sınav dönemi bu tarihte başlamadı');
        (new ExamScheduleService())->saveExamScheduleItems([$dto(0)]);
    }

    public function testClosedDaysApplyOnlyToActiveTerm(): void
    {
        $this->setStart('2027-01-19');
        [$scheduleId] = $this->insertProgramWithLesson('Güz', '2098 - 2099');

        $this->assertSame(0, (new Schedule())->find($scheduleId)->closedExamDays());
    }

    /** Aynı saatte ardışık günlerde sınav varken de benzersizlik kısıtına takılmadan kaymalı; diğer türler etkilenmemeli. */
    public function testShiftMovesOnlyGivenExamTypeAndTerm(): void
    {
        [$scheduleId, $lessonId] = $this->insertProgramWithLesson('Güz', '2098 - 2099');
        [$finalId, $finalLessonId] = $this->insertProgramWithLesson('Güz', '2098 - 2099', 'final-exam');
        foreach ([[$scheduleId, $lessonId, 0], [$scheduleId, $lessonId, 1], [$scheduleId, $lessonId, 2], [$finalId, $finalLessonId, 0]] as [$id, $lesson, $day]) {
            $this->insert('schedule_items', [
                'schedule_id' => $id, 'day_index' => $day, 'week_index' => 0, 'start_time' => '10:00:00', 'end_time' => '10:30:00',
                'status' => 'single', 'data' => serialize([['lesson_id' => $lesson]]),
            ]);
        }
        $repo = new ScheduleItemRepository();
        $days = fn(ExamType $type) => array_column($repo->findExamDayOverview($type, 'Güz', '2098 - 2099'), 'day_index');

        $this->assertSame(3, $repo->shiftExamDays(ExamType::MAKEUP, 'Güz', '2098 - 2099', 1));
        $this->assertSame([1, 2, 3], $days(ExamType::MAKEUP));
        $this->assertSame([0], $days(ExamType::FINAL));
    }

    /** @return int[] [program sınav takvimi id, ders id] */
    private function insertProgramWithLesson(string $semester, string $academicYear, string $type = 'makeup-exam'): array
    {
        $unit = $this->insert('units', ['name' => 'Takvim Birim ' . uniqid(), 'type' => 'myo', 'active' => 1]);
        $department = $this->insert('departments', ['name' => 'Takvim Bölüm ' . uniqid(), 'unit_id' => $unit, 'active' => 1]);
        $program = $this->insert('programs', ['name' => 'Takvim Program ' . uniqid(), 'department_id' => $department, 'active' => 1]);
        $building = $this->insert('buildings', ['name' => 'Takvim Bina ' . uniqid(), 'unit_id' => $unit]);
        $lesson = $this->insert('lessons', [
            'name' => 'Takvim Dersi', 'code' => 'TKV' . rand(1000, 9999), 'hours' => 2, 'department_id' => $department, 'program_id' => $program,
            'building_id' => $building, 'classroom_type' => 1, 'semester_no' => 1, 'type' => 1,
        ]);

        return [$this->insert('schedules', [
            'type' => $type, 'owner_type' => 'program', 'owner_id' => $program, 'semester_no' => 1,
            'semester' => $semester, 'academic_year' => $academicYear, 'is_published' => 0,
        ]), $lesson];
    }
}
