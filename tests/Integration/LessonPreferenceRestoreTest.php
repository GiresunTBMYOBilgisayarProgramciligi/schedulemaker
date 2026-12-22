<?php

namespace Tests\Integration;

use App\DTOs\ScheduleItemDTO;
use App\Models\ScheduleItem;
use App\Services\Schedule\LessonScheduleService;
use Tests\BaseTestCase;

/**
 * Hocanın tercih ettiği saate konan ders tercihin yerini alır; ders silinince boşalan saatin tercihi geri gelmeli.
 */
class LessonPreferenceRestoreTest extends BaseTestCase
{
    private const PERIOD = ['type' => 'lesson', 'semester' => 'Güz', 'academic_year' => '2025 - 2026'];

    private LessonScheduleService $service;
    private int $deptId;
    private int $programId;
    private int $lecturerId;
    private int $programScheduleId;
    private int $lecturerScheduleId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new LessonScheduleService();
        $this->deptId = $this->insert('departments', ['name' => 'Tercih Bölüm ' . uniqid()]);
        $this->programId = $this->insert('programs', ['name' => 'Tercih Program ' . uniqid(), 'department_id' => $this->deptId]);
        $this->lecturerId = $this->insert('users', ['mail' => uniqid() . '@test.com', 'name' => 'Tercih', 'last_name' => 'Hoca']);
        $this->programScheduleId = $this->insert('schedules', self::PERIOD + ['owner_type' => 'program', 'owner_id' => $this->programId, 'semester_no' => 1]);
        $this->lecturerScheduleId = $this->insert('schedules', self::PERIOD + ['owner_type' => 'user', 'owner_id' => $this->lecturerId]);
    }

    private function prefer(string $start, string $end): void
    {
        $this->insert('schedule_items', [
            'schedule_id' => $this->lecturerScheduleId, 'day_index' => 1, 'week_index' => 0,
            'start_time' => $start, 'end_time' => $end, 'status' => 'preferred',
        ]);
    }

    private function lesson(int $groupNo = 0): int
    {
        return $this->insert('lessons', [
            'code' => 'T' . substr(uniqid(), -8), 'name' => 'Tercih Dersi', 'program_id' => $this->programId,
            'department_id' => $this->deptId, 'hours' => 4, 'semester_no' => 1, 'group_no' => $groupNo,
        ]);
    }

    private function dto(int $lessonId, string $start, string $end, string $status = 'single', ?int $id = null, int $day = 1): ScheduleItemDTO
    {
        return ScheduleItemDTO::fromArray([
            'id' => $id, 'schedule_id' => $this->programScheduleId, 'day_index' => $day, 'week_index' => 0,
            'start_time' => $start, 'end_time' => $end, 'status' => $status,
            'data' => [['lesson_id' => $lessonId, 'lecturer_id' => $this->lecturerId, 'classroom_id' => null]],
        ]);
    }

    /** Program takviminde verilen dersin, verilen saatte başlayan öğesinin id'si */
    private function programItemId(int $lessonId, string $start): int
    {
        foreach ((new ScheduleItem())->get()->where(['schedule_id' => $this->programScheduleId, 'day_index' => 1])->all() as $item) {
            if ($item->getShortStartTime() === $start && in_array($lessonId, array_map(fn($d) => (int) $d['lesson_id'], $item->data), true)) {
                return (int) $item->id;
            }
        }
        $this->fail("Program öğesi bulunamadı: $start");
    }

    /** @return string[] Hocanın takvimi: "başlangıç-bitiş durum" */
    private function lecturerSlots(): array
    {
        $stmt = $this->getDb()->prepare(
            "SELECT CONCAT(LEFT(start_time, 5), '-', LEFT(end_time, 5), ' ', status) FROM schedule_items
              WHERE schedule_id = ? AND day_index = 1 ORDER BY start_time, end_time"
        );
        $stmt->execute([$this->lecturerScheduleId]);
        return $stmt->fetchAll(\PDO::FETCH_COLUMN);
    }

    public function testDeletingLessonRestoresPreference(): void
    {
        $this->prefer('09:00', '12:00');
        $lesson = $this->lesson();
        $this->service->saveScheduleItems([$this->dto($lesson, '09:00', '09:50')]);
        $this->assertSame(['09:00-09:50 single', '09:50-12:00 preferred'], $this->lecturerSlots());

        $this->service->deleteScheduleItems([$this->dto($lesson, '09:00', '09:50', 'single', $this->programItemId($lesson, '09:00'))]);

        $this->assertSame(['09:00-09:50 preferred', '09:50-12:00 preferred'], $this->lecturerSlots());
        $stmt = $this->getDb()->prepare("SELECT COUNT(*) FROM schedule_items WHERE schedule_id = ?");
        $stmt->execute([$this->programScheduleId]);
        $this->assertSame(0, (int) $stmt->fetchColumn(), 'Tercih yalnızca hocanın takvimine geri yüklenmeli');
    }

    /** Kısmi silmede yalnızca boşalan saat geri gelir; kalan parça sonradan silinince onun payı da gelir. */
    public function testPartialDeletionRestoresOnlyFreedPartThenTheRest(): void
    {
        $this->prefer('09:00', '10:50');
        $lesson = $this->lesson();
        $this->service->saveScheduleItems([$this->dto($lesson, '09:00', '10:50')]);
        $this->assertSame(['09:00-10:50 single'], $this->lecturerSlots());

        $this->service->deleteScheduleItems([$this->dto($lesson, '10:00', '10:50', 'single', $this->programItemId($lesson, '09:00'))]);
        $this->assertSame(['09:00-09:50 single', '10:00-10:50 preferred'], $this->lecturerSlots());

        $this->service->deleteScheduleItems([$this->dto($lesson, '09:00', '09:50', 'single', $this->programItemId($lesson, '09:00'))]);
        $this->assertSame(['09:00-09:50 preferred', '10:00-10:50 preferred'], $this->lecturerSlots());
    }

    /** Aynı saatte gruptaki başka ders kalıyorsa tercih ancak o da silinince geri gelir. */
    public function testPreferenceReturnsOnlyAfterLastGroupLessonIsRemoved(): void
    {
        $this->prefer('09:00', '10:50');
        [$first, $second] = [$this->lesson(1), $this->lesson(2)];
        // Hocanın takviminde aynı saatte iki grup dersi (kısmen örtüşen)
        $detail = [];
        foreach ([[$first, '09:00', '09:50'], [$second, '09:00', '10:50']] as [$lesson, $start, $end]) {
            $this->getDb()->prepare("DELETE FROM schedule_items WHERE schedule_id = ? AND status = 'preferred'")->execute([$this->lecturerScheduleId]);
            $detail = ['displaced_preferred' => [['start' => $start, 'end' => $end]]];
            $this->service->mergeGroupItems($this->lecturerScheduleId, 1, 0, $start, $end, $this->dto($lesson, $start, $end)->data, $detail);
        }
        $delete = function (int $lessonId): void {
            foreach ((new ScheduleItem())->get()->where(['schedule_id' => $this->lecturerScheduleId, 'day_index' => 1])->all() as $item) {
                if ($item->status !== 'group' || !in_array($lessonId, array_column($item->data, 'lesson_id'))) {
                    continue;
                }
                $method = new \ReflectionMethod($this->service, 'processItemDeletion');
                $method->invoke($this->service, $item, [['start' => $item->getShortStartTime(), 'end' => $item->getShortEndTime()]], [$lessonId]);
            }
        };

        $delete($first);
        $this->assertNotContains('preferred', array_map(fn($s) => explode(' ', $s)[1], $this->lecturerSlots()));

        $delete($second);
        $this->assertSame(['09:00-09:50 preferred', '10:00-10:50 preferred'], $this->lecturerSlots());
    }
}
