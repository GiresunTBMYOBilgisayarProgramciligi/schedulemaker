<?php

namespace Tests\Integration;

use App\DTOs\BulkDeleteDTO;
use App\DTOs\LessonDTO;
use App\Models\Program;
use App\Services\LessonService;
use App\Services\ProgramService;
use Tests\BaseTestCase;

/**
 * Dersi olan program varsayılan olarak silinmez; "Bağlı dersleri de sil" seçeneğiyle dersleri ve tüm program
 * kayıtlarıyla birlikte silinir.
 */
class ProgramDeleteWithLessonsTest extends BaseTestCase
{
    private int $progId;
    private int $lessonId;
    private int $lecturerId;

    protected function setUp(): void
    {
        parent::setUp();
        $unitId = $this->insert('units', ['name' => 'PD Unit ' . rand(1000, 9999), 'type' => 'myo', 'active' => 1]);
        $deptId = $this->insert('departments', ['name' => 'PD Dept ' . rand(1000, 9999), 'unit_id' => $unitId, 'active' => 1]);
        $this->progId = $this->insert('programs', ['name' => 'PD Prog ' . rand(1000, 9999), 'department_id' => $deptId, 'active' => 0]);
        $buildingId = $this->insert('buildings', ['name' => 'PD Bina ' . rand(1000, 9999), 'unit_id' => $unitId]);
        $this->lecturerId = $this->insert('users', ['name' => 'Hoca', 'last_name' => 'PD', 'mail' => 'pd_' . uniqid() . '@test.com',
            'role' => 'lecturer', 'department_id' => $deptId, 'unit_id' => $unitId]);

        $adminId = $this->insert('users', ['name' => 'Yönetici', 'last_name' => 'PD', 'mail' => 'pda_' . uniqid() . '@test.com', 'role' => 'admin']);
        $this->resetAuth();
        $_SESSION[$_ENV['SESSION_KEY'] ?? 'user_id'] = $adminId;

        $this->lessonId = (new LessonService())->saveNew(LessonDTO::fromArray([
            'code' => 'PD' . rand(100, 999), 'name' => 'Staj', 'group_no' => 0, 'size' => 30, 'hours' => 2,
            'type' => 4, 'semester_no' => 1, 'lecturer_id' => $this->lecturerId, 'department_id' => $deptId,
            'program_id' => $this->progId, 'semester' => 'Bahar', 'classroom_type' => 1, 'academic_year' => '2025-2026',
            'building_id' => $buildingId,
        ]));
        $data = serialize([['lesson_id' => $this->lessonId, 'lecturer_id' => $this->lecturerId, 'classroom_id' => null]]);
        foreach ([['program', $this->progId, 1], ['lesson', $this->lessonId, 0], ['user', $this->lecturerId, 0]] as [$type, $id, $no]) {
            $scheduleId = $this->insert('schedules', ['type' => 'lesson', 'owner_type' => $type, 'owner_id' => $id,
                'semester' => 'Bahar', 'academic_year' => '2025-2026', 'semester_no' => $no]);
            $this->insert('schedule_items', ['schedule_id' => $scheduleId, 'day_index' => 0, 'week_index' => 0,
                'start_time' => '08:00:00', 'end_time' => '09:50:00', 'status' => 'single', 'data' => $data]);
        }
    }

    private function countRows(string $sql, array $params): int
    {
        $stmt = $this->getDb()->prepare($sql);
        $stmt->execute($params);
        return (int) $stmt->fetchColumn();
    }

    public function testProgramWithLessonsIsNotDeletedByDefault(): void
    {
        $result = (new ProgramService())->bulkDelete(new BulkDeleteDTO(ids: [$this->progId]));

        $this->assertSame([], $result->success);
        $this->assertStringContainsString('1 ders (Staj)', $result->failed[$this->progId]);
        $this->assertNotNull((new Program())->find($this->progId));
    }

    public function testWithLessonsOptionDeletesLessonsAndTheirScheduleItems(): void
    {
        $result = (new ProgramService())->bulkDelete(BulkDeleteDTO::fromArray(['ids' => [$this->progId], 'options' => ['with_lessons' => true]]));

        $this->assertSame([$this->progId], $result->success, json_encode($result->failed, JSON_UNESCAPED_UNICODE));
        $this->assertSame(0, $this->countRows('SELECT COUNT(*) FROM programs WHERE id = ?', [$this->progId]));
        $this->assertSame(0, $this->countRows('SELECT COUNT(*) FROM lessons WHERE id = ?', [$this->lessonId]));
        $this->assertSame(0, $this->countRows("SELECT COUNT(*) FROM schedule_items WHERE data LIKE ?", ['%"lesson_id";i:' . $this->lessonId . ';%']));
    }

    public function testLessonSummaryGroupsRepeatedNames(): void
    {
        $lessons = array_map(fn($n) => (object)['name' => $n], ['Staj', 'Staj', 'İşyeri Eğitimi']);
        $this->assertSame('3 ders (Staj ×2, İşyeri Eğitimi)', ProgramService::summarizeLessonNames($lessons));
    }
}
