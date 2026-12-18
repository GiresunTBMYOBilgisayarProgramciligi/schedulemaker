<?php

namespace Tests\Integration;

use App\DTOs\LessonDTO;
use App\Models\Lesson;
use App\Services\LessonService;
use Tests\BaseTestCase;

/**
 * Ders silindiğinde, o dersi içeren hiçbir program öğesi (gruplu program kaydı dahil) silinmiş derse işaret etmemelidir.
 */
class LessonDeleteLeavesNoOrphanItemsTest extends BaseTestCase
{
    private LessonService $lessonService;
    private int $deptId;
    private int $progId;
    private int $buildingId;
    private int $unitId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lessonService = new LessonService();
        $this->unitId = $this->insert('units', ['name' => 'Orphan Unit ' . rand(1000, 9999), 'type' => 'myo', 'active' => 1]);
        $this->deptId = $this->insert('departments', ['name' => 'Orphan Dept ' . rand(1000, 9999), 'unit_id' => $this->unitId, 'active' => 1]);
        $this->progId = $this->insert('programs', ['name' => 'Orphan Prog ' . rand(1000, 9999), 'department_id' => $this->deptId, 'active' => 1]);
        $this->buildingId = $this->insert('buildings', ['name' => 'Orphan Bina ' . rand(1000, 9999), 'unit_id' => $this->unitId]);
    }

    private function lecturer(): int
    {
        return $this->insert('users', ['name' => 'Hoca', 'last_name' => 'Test', 'mail' => 'orph_' . uniqid() . '@test.com',
            'role' => 'lecturer', 'department_id' => $this->deptId, 'unit_id' => $this->unitId]);
    }

    private function lesson(int $groupNo, int $lecturerId, int $type = 1): int
    {
        return $this->lessonService->saveNew(LessonDTO::fromArray([
            'code' => 'ORP' . rand(100, 999), 'name' => 'Staj', 'group_no' => $groupNo, 'size' => 30, 'hours' => 2,
            'type' => $type, 'semester_no' => 1, 'lecturer_id' => $lecturerId, 'department_id' => $this->deptId,
            'program_id' => $this->progId, 'semester' => 'Güz', 'classroom_type' => 1, 'academic_year' => '2025-2026',
            'building_id' => $this->buildingId,
        ]));
    }

    private function schedule(string $ownerType, int $ownerId, int $semesterNo = 0): int
    {
        return $this->insert('schedules', ['type' => 'lesson', 'owner_type' => $ownerType, 'owner_id' => $ownerId,
            'semester' => 'Güz', 'academic_year' => '2025-2026', 'semester_no' => $semesterNo]);
    }

    private function item(int $scheduleId, string $status, array $data): int
    {
        return $this->insert('schedule_items', ['schedule_id' => $scheduleId, 'day_index' => 0, 'week_index' => 0,
            'start_time' => '08:00:00', 'end_time' => '09:50:00', 'status' => $status, 'data' => serialize($data)]);
    }

    /** Programdaki kayıtlarda geçen ders id'leri */
    private function programLessonIds(): array
    {
        $stmt = $this->getDb()->prepare("SELECT si.data FROM schedule_items si JOIN schedules s ON s.id = si.schedule_id
            WHERE s.owner_type = 'program' AND s.owner_id = ?");
        $stmt->execute([$this->progId]);
        $ids = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_COLUMN) as $data) {
            foreach (unserialize($data) as $d) {
                $ids[] = (int)$d['lesson_id'];
            }
        }
        sort($ids);
        return $ids;
    }

    public function testDeletingGroupedLessonsRemovesThemFromProgramGroupItem(): void
    {
        $lec1 = $this->lecturer();
        $lec2 = $this->lecturer();
        $a = $this->lesson(1, $lec1);
        $b = $this->lesson(2, $lec2);
        $dA = ['lesson_id' => $a, 'lecturer_id' => $lec1, 'classroom_id' => null];
        $dB = ['lesson_id' => $b, 'lecturer_id' => $lec2, 'classroom_id' => null];

        $this->item($this->schedule('program', $this->progId, 1), 'group', [$dA, $dB]);
        $this->item($this->schedule('lesson', $a), 'group', [$dA]);
        $this->item($this->schedule('lesson', $b), 'group', [$dB]);
        $this->item($this->schedule('user', $lec1), 'group', [$dA]);
        $this->item($this->schedule('user', $lec2), 'group', [$dB]);

        $this->lessonService->deleteLesson((new Lesson())->find($a));
        $this->assertSame([$b], $this->programLessonIds(), 'Silinen ders gruplu program kaydından çıkarılmalı, diğer grup kalmalı');

        $this->lessonService->deleteLesson((new Lesson())->find($b));
        $this->assertSame([], $this->programLessonIds(), 'İki ders de silinince program kaydı kalmamalı');
    }

    public function testDeletingLessonMovedToAnotherProgramCleansOldProgramItem(): void
    {
        $lec = $this->lecturer();
        $a = $this->lesson(1, $lec);
        $dA = ['lesson_id' => $a, 'lecturer_id' => $lec, 'classroom_id' => null];
        $this->item($this->schedule('program', $this->progId, 1), 'single', [$dA]);
        $this->item($this->schedule('lesson', $a), 'single', [$dA]);
        $this->item($this->schedule('user', $lec), 'single', [$dA]);

        // Ders, programı kurulduktan sonra başka programa taşınır (eski kayıtlar programda kalır)
        $otherProg = $this->insert('programs', ['name' => 'Yeni Prog ' . rand(1000, 9999), 'department_id' => $this->deptId, 'active' => 1]);
        $this->getDb()->prepare("UPDATE lessons SET program_id = ? WHERE id = ?")->execute([$otherProg, $a]);

        $this->lessonService->deleteLesson((new Lesson())->find($a));
        $this->assertSame([], $this->programLessonIds(), 'Eski programdaki kayıt da silinmeli');
    }

    public function testDeletingInternshipLessonRemovesItsProgramItem(): void
    {
        $lec = $this->lecturer();
        $a = $this->lesson(1, $lec, \App\Enums\LessonType::INTERNSHIP->value);
        $dA = ['lesson_id' => $a, 'lecturer_id' => $lec, 'classroom_id' => null];
        $this->item($this->schedule('program', $this->progId, 1), 'single', [$dA]);
        $this->item($this->schedule('lesson', $a), 'single', [$dA]);
        $this->item($this->schedule('user', $lec), 'single', [$dA]);

        $this->lessonService->deleteLesson((new Lesson())->find($a));
        $this->assertSame([], $this->programLessonIds(), 'Staj dersinin program takvimindeki kaydı silinmeli');
    }
}
