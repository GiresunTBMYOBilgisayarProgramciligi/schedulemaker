<?php

namespace Tests\Integration;

use App\Controllers\ScheduleController;
use App\Enums\ExamType;
use App\Enums\OwnerType;
use App\Enums\ScheduleItemStatus;
use App\Exceptions\AuthorizationException;
use Tests\BaseTestCase;

/**
 * Hoca programında gözetmenlik görevi düzenlenmek istendiğinde, görevin bağlı olduğu asıl sınav kaydı
 * (dersin program takvimindeki öğesi) döner; yetki asıl kaydın programına göre kontrol edilir.
 */
class ExamPrimaryItemTest extends BaseTestCase
{
    private const SEMESTER = 'Güz';
    private const YEAR = '2097 - 2098';

    private int $programItemId;
    private int $assignmentItemId;
    private int $programScheduleId;

    protected function setUp(): void
    {
        parent::setUp();
        $unitId = $this->insert('units', ['name' => 'Primary Unit ' . rand(1000, 9999), 'type' => 'myo', 'active' => 1]);
        $deptId = $this->insert('departments', ['name' => 'Primary Dept ' . rand(1000, 9999), 'unit_id' => $unitId, 'active' => 1]);
        $programId = $this->insert('programs', ['name' => 'Primary Prog ' . rand(1000, 9999), 'department_id' => $deptId, 'active' => 1]);
        $observerId = $this->insert('users', ['name' => 'Gözetmen', 'last_name' => 'HOCA', 'mail' => 'obs_' . uniqid() . '@test.com', 'role' => 'lecturer']);

        $this->programScheduleId = $this->insertSchedule(OwnerType::PROGRAM->value, $programId);
        $userScheduleId = $this->insertSchedule(OwnerType::USER->value, $observerId);

        $assignments = [['classroom_id' => 1, 'classroom_name' => 'D1', 'observers' => [['id' => $observerId, 'name' => 'Gözetmen HOCA']]]];
        $this->programItemId = $this->insertItem($this->programScheduleId, ['assignments' => $assignments], null);
        $this->assignmentItemId = $this->insertItem(
            $userScheduleId,
            ['program_item_id' => $this->programItemId, 'reference_type' => 'exam_assignment'],
            $observerId
        );
    }

    private function insertSchedule(string $ownerType, int $ownerId): int
    {
        return $this->insert('schedules', [
            'type' => ExamType::FINAL->value, 'owner_type' => $ownerType, 'owner_id' => $ownerId,
            'semester' => self::SEMESTER, 'academic_year' => self::YEAR, 'is_published' => 0,
        ]);
    }

    private function insertItem(int $scheduleId, array $detail, ?int $lecturerId): int
    {
        return $this->insert('schedule_items', [
            'schedule_id' => $scheduleId, 'day_index' => 1, 'week_index' => 1,
            'start_time' => '10:00:00', 'end_time' => '11:00:00',
            'status' => ScheduleItemStatus::SINGLE->value,
            'data' => serialize([['lesson_id' => 1, 'lecturer_id' => $lecturerId, 'classroom_id' => $lecturerId ? 1 : null]]),
            'detail' => serialize($detail),
        ]);
    }

    private function loginAs(string $role): void
    {
        $userId = $this->insert('users', ['name' => 'Oturum', 'last_name' => 'TEST', 'mail' => 'sess_' . uniqid() . '@test.com', 'role' => $role]);
        $this->resetAuth();
        $_SESSION[$_ENV['SESSION_KEY'] ?? 'user_id'] = $userId;
    }

    public function testAssignmentItemResolvesToPrimaryProgramItem(): void
    {
        $this->loginAs('admin');

        $result = (new ScheduleController())->getExamPrimaryItem(['id' => $this->assignmentItemId]);

        $this->assertSame('success', $result['status']);
        $this->assertSame($this->programItemId, $result['item']['id']);
        $this->assertSame($this->programScheduleId, $result['item']['schedule_id']);
        $this->assertSame(1, $result['item']['week_index']);
        // Kayıt silinecek öğe olarak geri gönderilir; doğrulamanın beklediği HH:MM biçiminde dönmeli
        $this->assertSame('10:00', $result['item']['start_time']);
        $this->assertSame('11:00', $result['item']['end_time']);
        (new \App\Validators\ScheduleItemValidator())->validate($result['item']);
        $this->assertSame('D1', $result['item']['detail']['assignments'][0]['classroom_name']);
        $this->assertNull($result['item']['data'][0]['lecturer_id']);
    }

    public function testPrimaryItemReturnsItself(): void
    {
        $this->loginAs('admin');

        $result = (new ScheduleController())->getExamPrimaryItem(['id' => $this->programItemId]);

        $this->assertSame($this->programItemId, $result['item']['id']);
    }

    public function testUserWithoutPermissionOnProgramIsRejected(): void
    {
        $this->loginAs('lecturer');

        $this->expectException(AuthorizationException::class);
        (new ScheduleController())->getExamPrimaryItem(['id' => $this->assignmentItemId]);
    }
}
