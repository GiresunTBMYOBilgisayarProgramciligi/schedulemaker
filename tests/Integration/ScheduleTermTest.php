<?php

namespace Tests\Integration;

use App\Controllers\LessonController;
use App\Controllers\ScheduleController;
use App\Middlewares\AuthMiddleware;
use App\Models\User;
use Tests\BaseTestCase;

/**
 * Program işlemleri, sistem ayarındaki etkin dönemi değil işlem yapılan programın dönemini kullanmalı.
 */
class ScheduleTermTest extends BaseTestCase
{
    /** Hiçbir ortamda etkin olmayan bir dönem */
    private const TERM = ['semester' => 'Güz', 'academic_year' => '2019 - 2020'];
    private const OTHER_TERM = ['semester' => 'Bahar', 'academic_year' => '2018 - 2019'];

    private int $parent;
    private int $child;
    private int $lecturer;
    private int $parentProgram;

    protected function setUp(): void
    {
        parent::setUp();
        $name = uniqid('T');
        $unit = $this->insert('units', ['name' => $name, 'type' => 'myo', 'active' => 1]);
        $dept = $this->insert('departments', ['name' => $name, 'unit_id' => $unit, 'active' => 1]);
        $this->lecturer = $this->insert('users', ['name' => 'H', 'last_name' => 'H', 'mail' => "$name@test.com", 'role' => 'lecturer', 'unit_id' => $unit, 'department_id' => $dept]);
        $lessons = [];
        foreach (['A', 'B'] as $i => $suffix) {
            $program = $this->insert('programs', ['name' => $name . $suffix, 'department_id' => $dept, 'active' => 1]);
            $i === 0 && $this->parentProgram = $program;
            $lessons[] = $this->insert('lessons', ['name' => "Ders $suffix", 'code' => $name . $suffix, 'hours' => 2, 'size' => 10, 'group_no' => 0,
                'department_id' => $dept, 'program_id' => $program, 'semester_no' => 1, 'type' => 1, 'classroom_type' => 1]);
        }
        [$this->parent, $this->child] = $lessons;

        $admin = $this->insert('users', ['name' => 'A', 'last_name' => 'A', 'mail' => "a$name@test.com", 'role' => 'admin']);
        $ref = new \ReflectionClass(AuthMiddleware::class);
        $ref->getProperty('currentUser')->setValue(null, (new User())->find($admin));
        $ref->getProperty('isResolved')->setValue(null, true);
    }

    private function parentScheduleIn(array $term): void
    {
        $this->insert('lesson_assignments', ['lesson_id' => $this->parent, 'lecturer_id' => $this->lecturer] + $term);
        $schedule = $this->insert('schedules', ['type' => 'lesson', 'owner_type' => 'lesson', 'owner_id' => $this->parent, 'semester_no' => 0] + $term);
        $this->insert('schedule_items', ['schedule_id' => $schedule, 'day_index' => 1, 'week_index' => 0, 'start_time' => '09:00', 'end_time' => '09:50',
            'status' => 'single', 'data' => serialize([['lesson_id' => $this->parent, 'lecturer_id' => null, 'classroom_id' => null]])]);
    }

    /** @return array<int, array{academic_year: string, data: string}> */
    private function childItems(): array
    {
        $stmt = $this->getDb()->prepare("SELECT s.academic_year, i.data FROM schedule_items i JOIN schedules s ON s.id = i.schedule_id
            WHERE s.owner_type = 'lesson' AND s.owner_id = ?");
        $stmt->execute([$this->child]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    public function testCombineCopiesScheduleOfRequestedTerm(): void
    {
        $this->parentScheduleIn(self::OTHER_TERM);
        $this->parentScheduleIn(self::TERM);

        (new LessonController())->combine(['parent_lesson_id' => $this->parent, 'child_lesson_id' => $this->child] + self::TERM);

        $items = $this->childItems();
        $this->assertSame([self::TERM['academic_year']], array_column($items, 'academic_year'));
        $this->assertSame($this->lecturer, unserialize($items[0]['data'])[0]['lecturer_id'], 'Hoca, o dönemin atamasından gelmeli');
    }

    public function testCombineDoesNotFallBackToAnotherTerm(): void
    {
        $this->parentScheduleIn(self::OTHER_TERM);
        $request = ['parent_lesson_id' => $this->parent, 'child_lesson_id' => $this->child] + self::TERM;

        $this->assertSame(['needs_confirmation' => false], (new LessonController())->previewCombine($request), 'Önizleme başka dönemi göstermemeli');
        (new LessonController())->combine($request);
        $this->assertSame([], $this->childItems());
    }

    public function testSavedAndDeletedItemFollowsCombinationOfItsTerm(): void
    {
        $this->insert('lesson_combinations', ['parent_lesson_id' => $this->parent, 'child_lesson_id' => $this->child, 'type' => 'lesson'] + self::TERM);
        $schedule = $this->insert('schedules', ['type' => 'lesson', 'owner_type' => 'program', 'owner_id' => $this->parentProgram, 'semester_no' => 1] + self::TERM);
        $item = fn(?int $id) => ['items' => json_encode([['id' => $id, 'schedule_id' => $schedule, 'day_index' => 1, 'week_index' => 0,
            'start_time' => '09:00', 'end_time' => '09:50', 'status' => 'single',
            'data' => [['lesson_id' => $this->parent, 'lecturer_id' => $this->lecturer, 'classroom_id' => null]]]])];

        (new ScheduleController())->saveScheduleItems($item(null));
        $this->assertCount(1, $this->childItems(), 'Bağlı dersin programına da eklenmeli');

        $stmt = $this->getDb()->prepare('SELECT id FROM schedule_items WHERE schedule_id = ?');
        $stmt->execute([$schedule]);
        (new ScheduleController())->deleteScheduleItems($item((int) $stmt->fetchColumn()));
        $this->assertCount(0, $this->childItems(), 'Silinince bağlı dersin programından da kalkmalı');
    }
}
