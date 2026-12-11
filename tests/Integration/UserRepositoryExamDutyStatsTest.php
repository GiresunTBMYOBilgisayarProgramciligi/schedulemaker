<?php

namespace Tests\Integration;

use Tests\BaseTestCase;
use App\Repositories\UserRepository;
use App\Enums\ExamType;
use App\Enums\OwnerType;
use App\Enums\ScheduleItemStatus;

/**
 * UserRepository::getExamDutyStats gözetmenlik görevi sayım testleri.
 * Diğer verilerle karışmasın diye var olmayan bir akademik yıl kullanılır.
 */
class UserRepositoryExamDutyStatsTest extends BaseTestCase
{
    private const YEAR = '2098 - 2099';
    private const SEMESTER = 'Güz';

    private UserRepository $repo;
    private int $userAId;
    private int $userBId;
    /** @var array<string,int> */
    private array $scheduleIds = [];
    /** @var array<string,int> */
    private array $itemCounts = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->repo = new UserRepository();
        $this->userAId = $this->createLecturer('Görev A');
        $this->userBId = $this->createLecturer('Görev B');
    }

    private function createLecturer(string $name): int
    {
        return $this->insert('users', [
            'name' => $name,
            'last_name' => 'Test',
            'mail' => 'duty_' . uniqid() . '@test.com',
            'role' => 'lecturer',
        ]);
    }

    /**
     * Kullanıcının takvimine gözetmenlik (veya başka) kaydı ekler.
     */
    private function addItem(int $userId, string $type, string $referenceType = 'exam_assignment', string $semester = self::SEMESTER): void
    {
        // Sahip + dönem + tür için tek takvim olabilir (uk_schedules_owner_period)
        $key = "$userId|$type|$semester";
        $this->scheduleIds[$key] ??= $this->insert('schedules', [
            'type' => $type,
            'owner_type' => OwnerType::USER->value,
            'owner_id' => $userId,
            'semester' => $semester,
            'academic_year' => self::YEAR,
            'is_published' => 0,
        ]);
        $scheduleId = $this->scheduleIds[$key];
        // Aynı takvimde her kayıt ayrı saate yazılır (schedule_items benzersizlik anahtarı)
        $hour = 9 + ($this->itemCounts[$key] = ($this->itemCounts[$key] ?? 0) + 1);
        $this->insert('schedule_items', [
            'schedule_id' => $scheduleId,
            'day_index' => 0,
            'week_index' => 0,
            'start_time' => sprintf('%02d:00:00', $hour),
            'end_time' => sprintf('%02d:00:00', $hour + 1),
            'status' => ScheduleItemStatus::SINGLE->value,
            'data' => serialize([['lesson_id' => 1]]),
            'detail' => serialize(['reference_type' => $referenceType]),
        ]);
    }

    private function statsById(?array $userIds): array
    {
        return array_column($this->repo->getExamDutyStats(self::SEMESTER, self::YEAR, userIds: $userIds), null, 'id');
    }

    public function testCountsDutiesByExamTypeAndIgnoresOtherRecords(): void
    {
        $this->addItem($this->userAId, ExamType::MIDTERM->value);
        $this->addItem($this->userAId, ExamType::MIDTERM->value);
        $this->addItem($this->userAId, ExamType::FINAL->value);
        // Sayılmaması gerekenler: gözetmenlik olmayan kayıt ve başka yarıyıldaki görev
        $this->addItem($this->userAId, ExamType::MIDTERM->value, 'other');
        $this->addItem($this->userAId, ExamType::MIDTERM->value, 'exam_assignment', 'Bahar');

        $stats = $this->statsById([$this->userAId]);

        $this->assertSame(2, $stats[$this->userAId]['by_type'][ExamType::MIDTERM->value]);
        $this->assertSame(1, $stats[$this->userAId]['by_type'][ExamType::FINAL->value]);
        $this->assertSame(0, $stats[$this->userAId]['by_type'][ExamType::MAKEUP->value]);
        $this->assertSame(3, $stats[$this->userAId]['total']);
    }

    public function testOnlyTypesCountsSelectedExamTypeInTotalAndDuration(): void
    {
        $this->addItem($this->userAId, ExamType::MIDTERM->value);
        $this->addItem($this->userAId, ExamType::MIDTERM->value);
        $this->addItem($this->userAId, ExamType::FINAL->value);

        $stats = array_column($this->repo->getExamDutyStats(
            self::SEMESTER, self::YEAR, userIds: [$this->userAId], onlyTypes: [ExamType::FINAL]
        ), null, 'id');

        $this->assertSame(0, $stats[$this->userAId]['by_type'][ExamType::MIDTERM->value]);
        $this->assertSame(1, $stats[$this->userAId]['by_type'][ExamType::FINAL->value]);
        $this->assertSame(1, $stats[$this->userAId]['total']);
        $this->assertSame(60, $stats[$this->userAId]['total_minutes']);
    }

    public function testUserIdsFilterReturnsOnlyRequestedUsersIncludingZeroDuty(): void
    {
        $this->addItem($this->userAId, ExamType::MIDTERM->value);

        $stats = $this->statsById([$this->userBId]);

        $this->assertSame([$this->userBId], array_keys($stats));
        $this->assertSame(0, $stats[$this->userBId]['total']);
    }

    public function testEmptyUserIdsReturnsEmptyArray(): void
    {
        $this->assertSame([], $this->repo->getExamDutyStats(self::SEMESTER, self::YEAR, userIds: []));
    }

    public function testWithoutUserIdsReturnsAllAcademicsAsBefore(): void
    {
        $this->addItem($this->userAId, ExamType::FINAL->value);

        $stats = $this->statsById(null);

        $this->assertArrayHasKey($this->userAId, $stats);
        $this->assertArrayHasKey($this->userBId, $stats);
        $this->assertSame(1, $stats[$this->userAId]['total']);
        $this->assertSame(0, $stats[$this->userBId]['total']);
    }
}
