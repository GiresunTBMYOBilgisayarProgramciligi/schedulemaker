<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use App\Helpers\ScheduleLogHelper;
use App\DTOs\ScheduleItemDTO;
use App\Enums\ExamType;
use App\Models\Schedule;
use function App\Helpers\getSettingValue;

class ScheduleLogHelperTest extends TestCase
{
    public function testGetChangeDetailForLesson(): void
    {
        $dto = new ScheduleItemDTO(
            scheduleId: 1,
            dayIndex: 0, // Pazartesi
            weekIndex: 0,
            startTime: '09:00',
            endTime: '11:00',
            status: 'single',
            data: [],
            detail: null
        );

        $detail = ScheduleLogHelper::getChangeDetail('eklendi', $dto, null, false);
        $this->assertStringContainsString('Pazartesi 09:00 - 11:00 saatine eklendi', $detail);
        $this->assertStringContainsString('dersi', $detail);
    }

    public function testGetChangeDetailForMovedLesson(): void
    {
        $oldDto = new ScheduleItemDTO(
            scheduleId: 1,
            dayIndex: 0, // Pazartesi
            weekIndex: 0,
            startTime: '09:00',
            endTime: '11:00',
            status: 'single',
            data: [],
            detail: null
        );

        $newDto = new ScheduleItemDTO(
            scheduleId: 1,
            dayIndex: 2, // Çarşamba
            weekIndex: 0,
            startTime: '13:00',
            endTime: '15:00',
            status: 'single',
            data: [],
            detail: null
        );

        $detail = ScheduleLogHelper::getChangeDetail('taşındı', $newDto, $oldDto, false);
        $this->assertStringContainsString('Pazartesi 09:00 - 11:00 saatinden Çarşamba 13:00 - 15:00 saatine taşındı', $detail);
    }

    /** Sınavda hangi sınav türü olduğu ve hangi haftada olduğu metinden anlaşılmalı. */
    public function testGetChangeDetailForExamIncludesTypeAndWeek(): void
    {
        $dto = fn(int $week, int $day) => new ScheduleItemDTO(
            scheduleId: 1, dayIndex: $day, weekIndex: $week, startTime: '10:00', endTime: '10:30', status: 'single', data: [], detail: null
        );
        $schedule = new Schedule();
        $schedule->type = 'final-exam';
        $schedule->semester = 'Güz';
        $schedule->academic_year = '2098 - 2099';

        $detail = ScheduleLogHelper::getChangeDetail('taşındı', $dto(1, 1), $dto(0, 0), true, $schedule);

        $this->assertStringContainsString('Final Sınavı 1. hafta Pazartesi 10:00 - 10:30 saatinden 2. hafta Salı 10:00 - 10:30 saatine taşındı', $detail);
    }

    public function testGetChangeDetailForExamIncludesDateInActiveTerm(): void
    {
        $schedule = new Schedule();
        $schedule->type = 'makeup-exam';
        $schedule->semester = getSettingValue('semester');
        $schedule->academic_year = getSettingValue('academic_year');
        $date = ExamType::MAKEUP->dateOf(0, 1)?->format('d.m.Y') ?? '1. hafta';
        $dto = new ScheduleItemDTO(
            scheduleId: 1, dayIndex: 1, weekIndex: 0, startTime: '10:00', endTime: '10:30', status: 'single', data: [], detail: null
        );

        $this->assertStringContainsString(
            "Bütünleme Sınavı $date Salı 10:00 - 10:30 saatinden silindi",
            ScheduleLogHelper::getChangeDetail('silindi', $dto, null, true, $schedule)
        );
    }

    public function testExtractLecturerIds(): void
    {
        $dto = new ScheduleItemDTO(
            scheduleId: 1,
            dayIndex: 0,
            weekIndex: 0,
            startTime: '09:00',
            endTime: '11:00',
            status: 'single',
            data: [
                ['lesson_id' => 5, 'lecturer_id' => 12],
                ['lesson_id' => 6, 'lecturer_id' => 15],
            ],
            detail: [
                'assignments' => [
                    ['observer_id' => 18]
                ]
            ]
        );

        $ids = ScheduleLogHelper::extractLecturerIds($dto);
        $this->assertEquals([12, 15, 18], $ids);
    }
}
